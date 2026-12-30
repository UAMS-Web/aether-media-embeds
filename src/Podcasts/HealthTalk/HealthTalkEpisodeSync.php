<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\MediaEmbeds\Podcasts\HealthTalk;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Psr\Log\LoggerInterface;
use Statamic\Entries\Entry;
use Statamic\Facades\Entry as EntryFacade;
use Statamic\Stache\Query\EntryQueryBuilder;

/**
 * Reconciles the UAMS Health Talk `audio` entries with the podcast feed (UAMS-Web/uams-statamic-archive#1803).
 *
 * One run handles the four transitions the ticket names, and revisits a slice of
 * the unchanged episodes:
 *
 * - **New** -- a feed item with no entry is imported, but only once every
 *   speaker on its item page resolves. Otherwise nothing is created, not even
 *   a draft, and each unresolved speaker becomes a mapping row. Because of
 *   that, an unpublished entry can only mean "withdrawn from the feed".
 * - **Changed** -- an entry whose feed metadata differs has its feed-owned
 *   fields rewritten in place. Every other field, including the other credit
 *   roles and any segment rows an editor added, is left alone.
 * - **Departed** -- an entry whose id left the feed is unpublished, never deleted.
 * - **Returned** -- an unpublished entry whose id is back in the feed is re-published.
 * - **Revisited** -- an item page can gain a transcript or change its speakers
 *   with no change to the feed, so each run takes one seventh of the feed and
 *   also fetches the pages of its episodes whose feed metadata matches, and
 *   seven consecutive runs cover them all (UAMS-Web/aether-media-embeds#49).
 *
 * An item page with no transcript or no speakers never erases the stored ones,
 * and a speaker whose link is gone keeps the stored provider slug.
 *
 * Each page fetched with speakers on it is followed, after the same pause, by
 * one request for its JSON form, which gives each speaker the spelling of the
 * player's guest list (UAMS-Web/aether-media-embeds#70): two requests per
 * episode. When that cannot be read the episode syncs without it, keeping any
 * spelling already stored.
 *
 * Nothing changes when an address is unset, the feed cannot be fetched, is not 200, parses to zero
 * items, or would unpublish more entries than the configured threshold. Every
 * publication transition is logged with the episode id, title and direction.
 */
final class HealthTalkEpisodeSync
{
    /**
     * Cache key for the most recent run's report, completed or not.
     */
    public const string LAST_REPORT_CACHE_KEY = 'uams_health_talk.last_report';

    /**
     * Cache key for the most recent completed run's report, the one the backlog is read from.
     */
    public const string LAST_COMPLETED_REPORT_CACHE_KEY = 'uams_health_talk.last_completed_report';

    /**
     * Lock held for a run, so the schedule and the "Run sync now" button never overlap.
     */
    public const string LOCK_KEY = 'uams_health_talk.sync';

    /**
     * Cache key for the slice of episodes the next run revisits.
     */
    public const string REVISIT_SLOT_KEY = 'uams_health_talk.revisit_slot';

    /**
     * How many runs it takes to revisit every episode's item page once.
     */
    private const int REVISIT_RUNS = 7;

    /**
     * Seconds the lock outlives a run that died without releasing it.
     */
    private const int LOCK_SECONDS = 3600;

    /**
     * The destination's feed-owned fields, resolved once per run.
     */
    private ?HealthTalkEntryFields $fields = null;

    /**
     * @param  HealthTalkClient  $client  Fetches the feed and item pages
     * @param  HealthTalkFeedParser  $feedParser  Reads the feed
     * @param  HealthTalkItemPageParser  $pageParser  Reads an item page
     * @param  HealthTalkSpeakerMappings  $mappings  Resolves speakers to `people` entries
     * @param  LoggerInterface  $log  Receives every transition
     * @param  array{collection: string, blueprint: string, site: string, series: string}  $destination  Where episodes live
     * @param  int  $maxUnpublishPerRun  A run that would unpublish more aborts
     * @param  int  $pauseMs  Pause between item-page requests, revisits included
     */
    public function __construct(
        private readonly HealthTalkClient $client,
        private readonly HealthTalkFeedParser $feedParser,
        private readonly HealthTalkItemPageParser $pageParser,
        private readonly HealthTalkSpeakerMappings $mappings,
        private readonly LoggerInterface $log,
        private readonly array $destination,
        private readonly int $maxUnpublishPerRun,
        private readonly int $pauseMs
    ) {}

    /**
     * Run one reconciliation and cache its report for the dashboard widget.
     *
     * A run that finds another already in progress changes nothing and caches
     * nothing, so the running one's report is the one the widget shows.
     */
    public function run(): HealthTalkSyncReport
    {
        $report = new HealthTalkSyncReport(CarbonImmutable::now());
        $lock = Cache::lock(self::LOCK_KEY, self::LOCK_SECONDS);

        // A second run would read the same feed and race the first one's saves
        if (! $lock->get()) {
            $report->aborted = 'Another UAMS Health Talk sync is already running.';
            $this->log->info($report->aborted);

            return $report;
        }

        try {
            $this->reconcile($report);
        } finally {
            $lock->release();
        }

        Cache::forever(self::LAST_REPORT_CACHE_KEY, $report->toArray());

        if ($report->completed()) {
            Cache::forever(self::LAST_COMPLETED_REPORT_CACHE_KEY, $report->toArray());
        }

        return $report;
    }

    /**
     * Apply every transition the feed calls for, or abort before the first one.
     */
    private function reconcile(
        HealthTalkSyncReport $report
    ): void {
        try {
            // An unset item page address would otherwise read as every page failing
            $this->client->assertConfigured();
            $items = $this->feedParser->parse($this->client->feed());
        } catch (HealthTalkSourceException $healthTalkSourceException) {
            $this->abort($report, $healthTalkSourceException->getMessage());

            return;
        }

        $report->feedItems = \count($items);

        try {
            $this->fields = HealthTalkEntryFields::for($this->destination['collection'], $this->destination['blueprint']);
        } catch (HealthTalkSourceException $healthTalkSourceException) {
            $this->abort($report, $healthTalkSourceException->getMessage());

            return;
        }

        if ($items === []) {
            $this->abort($report, 'The UAMS Health Talk feed parsed to zero items.');

            return;
        }

        // Without the set, deferred speakers could not be recorded and would defer unseen forever
        if (! $this->mappings->exists()) {
            $this->abort($report, 'The speaker mapping global set does not exist, so no speaker could be recorded; nothing was changed.');

            return;
        }

        $entries = $this->entriesBySourceId();
        $inFeed = \array_flip(\array_map(static fn (HealthTalkFeedItem $item): string => $item->sourceId, $items));

        $departed = \array_filter(
            $entries,
            static fn (Entry $entry, int|string $sourceId): bool => ! isset($inFeed[$sourceId]) && $entry->published(),
            ARRAY_FILTER_USE_BOTH
        );

        // A drop larger than a clinician's worth of episodes is more likely a broken feed
        if (\count($departed) > $this->maxUnpublishPerRun) {
            $this->abort($report, \sprintf(
                'The run would unpublish %d UAMS Health Talk episodes, over the limit of %d; nothing was changed.',
                \count($departed),
                $this->maxUnpublishPerRun
            ));

            return;
        }

        $slot = $this->revisitSlot($report);
        $due = $this->dueForRevisit(\array_keys($inFeed), $slot);
        $fetched = 0;

        foreach ($items as $item) {
            $entry = $entries[$item->sourceId] ?? null;
            $unchanged = $entry instanceof Entry && $this->feedFieldsMatch($entry, $item);

            if ($unchanged && ! isset($due[$item->sourceId])) {
                $this->reconcileCredits($entry, $item, false, $report);

                continue;
            }

            if ($fetched++ > 0 && $this->pauseMs > 0) {
                Sleep::for($this->pauseMs)->milliseconds();
            }

            try {
                $page = $this->pageParser->parse($this->client->itemPage($item->sourceId));
                $page = $this->withGuestNames($page, $item, $report);
            } catch (HealthTalkSourceException $exception) {
                $report->pageErrors[$item->sourceId] = $exception->getMessage();
                $this->log->warning($unchanged
                    ? 'UAMS Health Talk item page could not be fetched; it is revisited on a later run.'
                    : 'UAMS Health Talk item page could not be fetched; its feed changes wait for the next run.', [
                        'source_item_id' => $item->sourceId,
                        'title' => $item->title,
                        'error' => $exception->getMessage(),
                    ]);

                if ($entry instanceof Entry) {
                    $this->reconcileCredits($entry, $item, false, $report);
                }

                continue;
            }

            if ($entry instanceof Entry) {
                if ($unchanged) {
                    $this->reconcileCredits($entry, $item, $this->revisit($entry, $item, $page, $report), $report);

                    continue;
                }

                $this->update($entry, $item, $page, $report);
                $this->reconcileCredits($entry, $item, true, $report);

                continue;
            }

            $this->create($item, $page, $report);
        }

        foreach ($departed as $sourceId => $entry) {
            $this->unpublish($entry, (string) $sourceId, $report);
        }

        $report->mappingRowsAdded = $this->mappings->recordUnmapped($report->unresolvedSpeakers());

        // Only a run that reached the end moves on, so an aborted one leaves its slice for the next
        Cache::forever(self::REVISIT_SLOT_KEY, ($slot + 1) % self::REVISIT_RUNS);

        $this->log->info('UAMS Health Talk sync finished.', [
            'feed_items' => $report->feedItems,
            'created' => \count($report->created),
            'updated' => \count($report->updated),
            'unpublished' => \count($report->unpublished),
            'republished' => \count($report->republished),
            'deferred' => \count($report->deferred),
            'page_errors' => \count($report->pageErrors),
            'mapping_rows_added' => $report->mappingRowsAdded,
        ]);
    }

    /**
     * The page with its speakers' guest-list names, read from its JSON form.
     *
     * A page with no speakers is not asked about. A JSON form that cannot be
     * fetched or carries no names leaves the page as it was read.
     */
    private function withGuestNames(
        HealthTalkItemPage $page,
        HealthTalkFeedItem $item,
        HealthTalkSyncReport $report
    ): HealthTalkItemPage {
        if ($page->speakers === []) {
            return $page;
        }

        if ($this->pauseMs > 0) {
            Sleep::for($this->pauseMs)->milliseconds();
        }

        $context = ['source_item_id' => $item->sourceId, 'title' => $item->title];

        try {
            $guestNames = $this->pageParser->guestNames($this->client->itemJson($item->sourceId));
        } catch (HealthTalkSourceException $healthTalkSourceException) {
            $this->log->warning('UAMS Health Talk guest-list names could not be fetched.', $context + ['error' => $healthTalkSourceException->getMessage()]);

            return $page;
        }

        if ($guestNames === []) {
            return $page;
        }

        $paired = $page->withGuestNames($guestNames);

        if ($paired instanceof HealthTalkItemPage) {
            return $paired;
        }

        $report->unpairedGuests[] = $item->sourceId;
        $this->log->warning('UAMS Health Talk guest-list names could not be paired with the speakers.', $context);

        return new HealthTalkItemPage($page->speakers, $page->transcriptHtml, true);
    }

    /**
     * Record a whole-run failure: nothing is changed, and the reason is surfaced.
     */
    private function abort(
        HealthTalkSyncReport $report,
        string $reason
    ): void {
        $report->aborted = $reason;
        $this->log->error('UAMS Health Talk sync aborted; no entries were changed.', ['reason' => $reason]);
    }

    /**
     * Existing episodes keyed by their source id.
     *
     * @return array<string, Entry>
     */
    private function entriesBySourceId(): array
    {
        // An entry with no source id is skipped below, so the query needs no filter for it
        $query = $this->destinationQuery();

        $bySourceId = [];

        $entries = $query->get();

        foreach (\is_iterable($entries) ? $entries : [] as $entry) {
            // The Stache query returns entries only; the guard narrows the type for the analyser, so it never fires
            // @pest-mutate-ignore: InstanceOfToTrue, ContinueToBreak
            if (! $entry instanceof Entry) {
                continue;
            }

            $sourceId = $entry->get('source_item_id');

            // PHP stores a digit-string key as the integer it spells, so the cast changes no key
            // @pest-mutate-ignore: RemoveStringCast
            $key = \is_scalar($sourceId) ? (string) $sourceId : '';

            // The first entry for a source id wins
            if ($key !== '' && ! isset($bySourceId[$key])) {
                $bySourceId[$key] = $entry;
            }
        }

        return $bySourceId;
    }

    /**
     * Which slice of episodes this run revisits.
     *
     * The stored number advances by one each completed run, so seven runs cover
     * every slice whatever the schedule. With none stored (a first run, or a
     * cleared cache) the day number seeds it, so a cache cleared every day still
     * leaves a daily schedule moving through the slices.
     */
    private function revisitSlot(
        HealthTalkSyncReport $report
    ): int {
        $stored = Cache::get(self::REVISIT_SLOT_KEY);

        // A Redis store returns a stored number as a string
        if (\is_numeric($stored)) {
            // PHP reads a numeric string as its integer for `%`, so the cast changes no result
            // @pest-mutate-ignore: RemoveIntegerCast
            return (int) $stored % self::REVISIT_RUNS;
        }

        return \intdiv($report->ranAt->getTimestamp(), 86400) % self::REVISIT_RUNS;
    }

    /**
     * The feed ids in a slice, as keys: every seventh one in id order.
     *
     * The feed's ids grow with each episode, so a new one joins at the end and
     * moves no other to a different slice, and no slice holds more than a
     * seventh of the feed, rounded up. The positions are counted over the whole
     * feed, not over the entries, so importing a deferred episode moves nothing
     * either. Only an id leaving the feed moves the later ones, which can delay
     * one of them by one rotation.
     *
     * @param  list<array-key>  $sourceIds  Every id in the feed
     * @return array<array-key, int>
     */
    private function dueForRevisit(
        array $sourceIds,
        int $slot
    ): array {
        // Sorting reindexes the list, so each key below is its position in id order
        \sort($sourceIds, SORT_NATURAL);

        return \array_flip(\array_filter(
            $sourceIds,
            static fn (int $position): bool => $position % self::REVISIT_RUNS === $slot,
            ARRAY_FILTER_USE_KEY
        ));
    }

    /**
     * Apply what a revisited item page now says to an entry the feed left alone:
     * a transcript that differs, and speakers that differ.
     *
     * Nothing is saved here: {@see reconcileCredits()} runs next and saves once.
     *
     * @return bool Whether any field was rewritten
     */
    private function revisit(
        Entry $entry,
        HealthTalkFeedItem $item,
        HealthTalkItemPage $page,
        HealthTalkSyncReport $report
    ): bool {
        $changed = false;

        foreach ($this->pageOwned($entry, $page, $this->fields()->feedOwned($item, $page)) as $key => $value) {
            // Loose, as for show notes: the stored nodes need not list their keys in the converter's order
            if ($entry->get($key) != $value) {
                $entry->set($key, $value);
                $changed = true;
            }
        }

        if ($changed) {
            $report->updated[] = $item->sourceId;
            $this->log->info('UAMS Health Talk episode updated from its item page.', [
                'source_item_id' => $item->sourceId,
                'title' => $item->title,
            ]);
        }

        return $changed;
    }

    /**
     * The values among an episode's fields that come from its item page and that
     * the page actually carries. A page without a transcript or without speakers
     * gives nothing for them, so the stored ones stay, and a speaker the page
     * no longer links keeps the slug the entry stored for that name. So does a
     * guest-list name, when this run could not read them.
     *
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    private function pageOwned(
        Entry $entry,
        HealthTalkItemPage $page,
        array $fields
    ): array {
        $storedSlugs = [];
        $storedGuestNames = [];

        foreach ($this->fields()->storedSpeakers($entry) as $speaker) {
            $storedSlugs[$speaker->name] = $speaker->providerSlug;
            $storedGuestNames[$speaker->name] = $speaker->guestName;
        }

        $guestNames = \array_map(
            static fn (HealthTalkSpeaker $speaker): string => ($page->guestNamesRead ? $speaker->guestName : $storedGuestNames[$speaker->name] ?? null) ?? '',
            $page->speakers
        );

        // An entry that never had a guest-list name is not given an empty list of them
        unset($fields['source_speaker_guest_names']);

        if (\array_filter($guestNames) !== [] || $entry->get('source_speaker_guest_names') !== null) {
            $fields['source_speaker_guest_names'] = $guestNames;
        }

        $fields['source_speaker_slugs'] = \array_map(
            static fn (HealthTalkSpeaker $speaker): string => $speaker->providerSlug ?? $storedSlugs[$speaker->name] ?? '',
            $page->speakers
        );

        $carried = [];

        foreach (HealthTalkEntryFields::PAGE_FIELDS as $key) {
            $value = $fields[$key] ?? null;

            if ($value !== null && $value !== []) {
                $carried[$key] = $value;
            }
        }

        return $carried;
    }

    /**
     * Import a new episode, or defer it when any speaker is unresolved.
     */
    private function create(
        HealthTalkFeedItem $item,
        HealthTalkItemPage $page,
        HealthTalkSyncReport $report
    ): void {
        $credits = $this->resolveSpeakers($page->speakers);

        if ($credits['unresolved'] !== []) {
            $report->deferred[$item->sourceId] = $credits['unresolved'];
            $this->log->info('UAMS Health Talk episode deferred: a speaker is not mapped yet.', [
                'source_item_id' => $item->sourceId,
                'title' => $item->title,
                'unresolved_speakers' => $credits['unresolved'],
            ]);

            return;
        }

        $data = $this->fields()->feedOwned($item, $page) + [
            'series' => $this->destination['series'],
            'source_item_id' => $item->sourceId,
            'segments' => $this->fields()->segments([], $item),
            'podcast_credits' => ['guest' => $credits['people']],
        ];

        $entry = EntryFacade::make();

        // `Entry::make()` returns a Stache entry; the guard narrows the type for the analyser, so it never fires
        // @pest-mutate-ignore: InstanceOfToTrue
        if (! $entry instanceof Entry) {
            throw new HealthTalkSourceException('Entry::make() did not return a Stache entry.');
        }

        $entry->collection($this->destination['collection']);
        $entry->blueprint($this->destination['blueprint']);
        $entry->locale($this->destination['site']);
        $entry->slug($this->uniqueSlug($item));
        $entry->date(($item->publishedAt ?? CarbonImmutable::now())->toMutable());
        $entry->data($data);
        $entry->save();

        $report->created[] = $item->sourceId;
        $this->logTransition('published', $item->sourceId, $item->title, 'new in the feed');
    }

    /**
     * Set an existing entry's feed-owned fields from the feed and its item page.
     *
     * Nothing is saved here and no credit is touched: {@see reconcileCredits()}
     * runs next and saves once.
     */
    private function update(
        Entry $entry,
        HealthTalkFeedItem $item,
        HealthTalkItemPage $page,
        HealthTalkSyncReport $report
    ): void {
        $fields = $this->fields()->feedOwned($item, $page);
        $feedOnly = \array_diff_key($fields, \array_flip(HealthTalkEntryFields::PAGE_FIELDS));

        foreach ($feedOnly + $this->pageOwned($entry, $page, $fields) as $key => $value) {
            $entry->set($key, $value);
        }

        $segments = $entry->get('segments');
        $entry->set('segments', $this->fields()->segments(\is_array($segments) ? $segments : [], $item));

        if ($item->publishedAt instanceof CarbonImmutable) {
            $entry->date($item->publishedAt->toMutable());
        }

        $report->updated[] = $item->sourceId;
        $this->log->info('UAMS Health Talk episode updated from the feed.', [
            'source_item_id' => $item->sourceId,
            'title' => $item->title,
        ]);
    }

    /**
     * Re-resolve an existing entry's guests from its stored speakers, and
     * re-publish it if it was withdrawn, then save whatever changed.
     *
     * Resolution reads the stored speaker names and slugs, not the item page,
     * so a mapping completed or changed since the last run reaches the entry
     * without a fetch. When any speaker is unresolved the entry keeps its
     * previous guests, the speaker becomes a mapping row, and a withdrawn entry
     * stays withdrawn: no path publishes an entry with an unresolved speaker.
     *
     * @param  bool  $changed  Whether the feed-owned fields were just rewritten
     */
    private function reconcileCredits(
        Entry $entry,
        HealthTalkFeedItem $item,
        bool $changed,
        HealthTalkSyncReport $report
    ): void {
        $credits = $this->resolveSpeakers($this->fields()->storedSpeakers($entry));

        if ($credits['unresolved'] !== []) {
            $report->heldCredits[$item->sourceId] = $credits['unresolved'];

            if ($changed) {
                $entry->save();
            }

            return;
        }

        $group = $entry->get('podcast_credits');
        $group = \is_array($group) ? $group : [];

        if (($group['guest'] ?? null) !== $credits['people']) {
            $group['guest'] = $credits['people'];
            $entry->set('podcast_credits', $group);
            $changed = true;

            // Source ids are digit strings without leading zeros, which compare the same loosely and strictly
            // @pest-mutate-ignore: TrueToFalse
            if (! \in_array($item->sourceId, $report->updated, true)) {
                $report->updated[] = $item->sourceId;
            }
        }

        $republish = ! $entry->published();

        if ($republish) {
            $entry->published(true);
            $changed = true;
        }

        if ($changed) {
            $entry->save();
        }

        if ($republish) {
            $report->republished[] = $item->sourceId;
            $this->logTransition('published', $item->sourceId, $item->title, 'returned to the feed');
        }
    }

    /**
     * Withdraw an entry whose id left the feed, keeping it and everything on it.
     *
     * @param  string  $sourceId  The source id the entry is keyed by
     */
    private function unpublish(
        Entry $entry,
        string $sourceId,
        HealthTalkSyncReport $report
    ): void {
        $entry->published(false);
        $entry->save();

        $title = $entry->get('title');

        $report->unpublished[] = $sourceId;
        $this->logTransition('unpublished', $sourceId, \is_string($title) ? $title : '', 'withdrawn from the feed');
    }

    /**
     * Log one publication transition.
     */
    private function logTransition(
        string $direction,
        string $sourceId,
        string $title,
        string $reason
    ): void {
        $this->log->info(\sprintf('UAMS Health Talk episode %s: %s.', $direction, $reason), [
            'source_item_id' => $sourceId,
            'title' => $title,
            'direction' => $direction,
        ]);
    }

    /**
     * Whether an entry already carries the feed's current metadata.
     */
    private function feedFieldsMatch(
        Entry $entry,
        HealthTalkFeedItem $item
    ): bool {
        $date = $entry->date();

        // Entry dates are stored to the minute, so the feed's date is compared to the minute
        $dateMatches = ! $item->publishedAt instanceof CarbonImmutable
            || (
                // The destination collection is dated, so `date()` always returns a date: the stored one, the
                // origin's or the last-modified time; the check narrows the type for the analyser
                // @pest-mutate-ignore: InstanceOfToTrue
                $date instanceof CarbonInterface
                && \intdiv($date->getTimestamp(), 60) === \intdiv($item->publishedAt->getTimestamp(), 60)
            );

        return $entry->get('title') === $item->title
            && $dateMatches
            && $entry->get('show_notes') == $this->fields()->prosemirror('show_notes', $item->showNotesHtml)
            && $entry->get('episode_duration') === $item->duration
            && $entry->get('episode_number') === $item->episodeNumber
            && $this->fields()->storedAudioUrl($entry) === $item->audioUrl;
    }

    /**
     * Resolve a list of speakers.
     *
     * @param  list<HealthTalkSpeaker>  $speakers
     * @return array{people: list<string>, unresolved: list<string>}
     */
    private function resolveSpeakers(
        array $speakers
    ): array {
        $people = [];
        $unresolved = [];

        foreach ($speakers as $speaker) {
            $resolution = $this->mappings->resolve($speaker);

            // `resolve()` returns a person whenever the status is PERSON, so `&&` and `||` agree; the pair narrows the person for the analyser
            // @pest-mutate-ignore: BooleanAndToBooleanOr
            if ($resolution['status'] === HealthTalkSpeakerMappings::PERSON && $resolution['person'] !== null) {
                $people[] = $resolution['person'];
            } elseif ($resolution['status'] !== HealthTalkSpeakerMappings::NO_ENTRY) {
                $unresolved[] = $speaker->name;
            }
        }

        return ['people' => \array_values(\array_unique($people)), 'unresolved' => $unresolved];
    }

    /**
     * A slug from the title, suffixed with the source id when another entry holds it.
     */
    private function uniqueSlug(
        HealthTalkFeedItem $item
    ): string {
        $slug = Str::slug($item->title);
        $slug = $slug === '' ? 'uams-health-talk-'.Str::slug($item->sourceId) : $slug;

        $query = $this->destinationQuery();
        $query->where('slug', $slug);

        return $query->count() > 0 ? $slug.'-'.Str::slug($item->sourceId) : $slug;
    }

    /**
     * A query over the destination collection and site.
     */
    private function destinationQuery(): EntryQueryBuilder
    {
        $query = EntryFacade::query();

        // Entries are stored in the Stache here; the guard narrows the type for the analyser, so it never fires
        // @pest-mutate-ignore: InstanceOfToTrue
        if (! $query instanceof EntryQueryBuilder) {
            throw new HealthTalkSourceException('Entries are not stored in the Stache, which the UAMS Health Talk sync queries.');
        }

        $query->where('collection', $this->destination['collection']);
        $query->where('site', $this->destination['site']);

        return $query;
    }

    /**
     * The feed-owned fields, which every transition after the blueprint check can rely on.
     */
    private function fields(): HealthTalkEntryFields
    {
        // `reconcile()` resolves the fields before any transition, so the guard never fires
        // @pest-mutate-ignore: InstanceOfToTrue
        if (! $this->fields instanceof HealthTalkEntryFields) {
            throw new HealthTalkSourceException('The UAMS Health Talk destination was not resolved before it was used.');
        }

        return $this->fields;
    }
}
