<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Cache\ArrayStore;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event as EventFacade;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use PHPUnit\Framework\Assert;
use Psr\Log\LoggerInterface;
use Statamic\Entries\Collection as StatamicCollection;
use Statamic\Entries\Entry as StatamicEntry;
use Statamic\Events\EntrySaved;
use Statamic\Facades\Blueprint as BlueprintFacade;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Statamic\Facades\GlobalSet;
use Statamic\Facades\Site;
use Statamic\Fields\Blueprint;
use Statamic\Globals\GlobalSet as StatamicGlobalSet;
use Statamic\Globals\Variables;
use Statamic\Stache\Query\EntryQueryBuilder;
use UAMSWeb\Aether\MediaEmbeds\Jobs\SyncHealthTalkEpisodes;
use UAMSWeb\Aether\MediaEmbeds\Podcasts\HealthTalk\HealthTalkEpisodeSync;
use UAMSWeb\Aether\MediaEmbeds\Podcasts\HealthTalk\HealthTalkSpeakerMappings;
use UAMSWeb\Aether\MediaEmbeds\Podcasts\HealthTalk\HealthTalkSyncReport;
use UAMSWeb\Aether\MediaEmbeds\ServiceProvider;
use UAMSWeb\Aether\MediaEmbeds\Tests\Support\Doubles\HealthTalkFakeSource;
use UAMSWeb\Aether\MediaEmbeds\Tests\Support\Doubles\HealthTalkRecordingLogger;
use UAMSWeb\Aether\MediaEmbeds\Tests\Support\IsolatesStache;

uses(IsolatesStache::class);

/**
 * UAMS-Web/uams-statamic-archive#1803: the UAMS Health Talk sync, run end to end against a committed feed
 * fixture and never the network.
 *
 * `tests/Fixtures/HealthTalk/` holds five episodes in the feed's and item pages'
 * own markup, with synthetic names and text (see `HealthTalkParsersTest`), chosen
 * for the cases the ticket names:
 *
 * | id      | episode | speakers                                     | transcript |
 * | ------- | ------- | -------------------------------------------- | ---------- |
 * | `69402` | 120     | Avery Stone, linked `avery-h-stone-jr`       | yes        |
 * | `69184` | 118     | Tanosem Nibefit, linked `tanosem-j-nibefit`  | yes        |
 * | `68170` | 112     | panel: Morgan Reyes (linked) + Casey Holt    | yes        |
 * | `43833` | 37      | Bibor Hefubagu, unlinked                     | none       |
 * | `41530` | none    | Jamie Arden, unlinked (`uams016bpd.mp3`)     | yes        |
 *
 * Each test builds its feed from that fixture, so a variant -- an item added,
 * removed or edited -- is always real feed markup rather than a hand-written one.
 *
 * @command vendor/bin/pest tests/Integration/Podcasts/HealthTalkEpisodeSyncTest.php
 */
const HEALTH_TALK_FIXTURES = __DIR__.'/../../Fixtures/HealthTalk';
const HEALTH_TALK_FEED_URL = 'https://support.vendor.example.test/feed';
const HEALTH_TALK_ALL_IDS = ['69402', '69184', '68170', '43833', '41530'];

beforeEach(function (): void {
    config()->set('uams_health_talk.source.feed_url', HEALTH_TALK_FEED_URL);
    config()->set('uams_health_talk.source.item_url', 'https://support.vendor.example.test/item/%s');
    config()->set('uams_health_talk.source.audio_url_prefix', 'https://support.vendor.example.test/');
    config()->set('uams_health_talk.source.pause_ms', 0);
    config()->set('uams_health_talk.max_unpublish_per_run', 5);

    app()->instance(LoggerInterface::class, new HealthTalkRecordingLogger);

    // The site's two sites: episodes live on `health`, the mappings and people on `default`
    Site::setSites([
        'default' => ['name' => 'Default', 'url' => '/', 'locale' => 'en_US'],
        'health' => ['name' => 'Health', 'url' => '/health/', 'locale' => 'en_US'],
    ]);

    // The trimmed audio blueprint; the speaker mappings blueprint is the add-on's own fallback
    File::ensureDirectoryExists(BlueprintFacade::directory().'/collections/clinical_resources');
    File::copy(HEALTH_TALK_FIXTURES.'/blueprints/audio.yaml', BlueprintFacade::directory().'/collections/clinical_resources/audio.yaml');

    saveHealthTalkCollection('clinical_resources', 'health', dated: true);
    saveHealthTalkCollection('people', 'default', dated: false);

    $set = GlobalSet::make('podcast_speaker_mappings');
    Assert::assertInstanceOf(StatamicGlobalSet::class, $set);
    $set->title('Podcast Speaker Mappings');
    $set->sites(['default' => null]);
    $set->save();

    $variables = $set->makeLocalization('default');
    Assert::assertInstanceOf(Variables::class, $variables);
    $variables->data(['mappings' => []]);
    $variables->save();

    foreach ([
        'person-stone' => 'avery-h-stone-jr',
        'person-nibefit' => 'tanosem-j-nibefit',
        'person-reyes' => 'morgan-h-reyes',
        'person-holt' => 'casey-holt',
    ] as $id => $slug) {
        $person = newHealthTalkEntry();
        $person->collection('people');
        $person->locale('default');
        $person->id($id);
        $person->slug($slug);
        $person->data(['title' => $slug]);
        $person->saveQuietly();
    }

    // Clear any report or lock a previous run left in the cache
    Cache::forget(HealthTalkEpisodeSync::LAST_REPORT_CACHE_KEY);
    Cache::forget(HealthTalkEpisodeSync::LAST_COMPLETED_REPORT_CACHE_KEY);
    Cache::lock(HealthTalkEpisodeSync::LOCK_KEY)->forceRelease();

    fakeHealthTalk('');
    Http::preventStrayRequests();
    Http::fake(function (Request $request) {
        if (HealthTalkFakeSource::$failure instanceof Throwable) {
            throw HealthTalkFakeSource::$failure;
        }

        if ($request->url() === HEALTH_TALK_FEED_URL) {
            return Http::response(HealthTalkFakeSource::$feed, HealthTalkFakeSource::$feedStatus);
        }

        if (preg_match('~/item/(\d+)$~', $request->url(), $matches) === 1) {
            if (in_array($matches[1], HealthTalkFakeSource::$failingPages, true)) {
                return Http::response('error', 500);
            }

            if (isset(HealthTalkFakeSource::$pages[$matches[1]])) {
                return Http::response(HealthTalkFakeSource::$pages[$matches[1]]);
            }

            $path = HEALTH_TALK_FIXTURES.'/item-'.$matches[1].'.html';

            return is_file($path) ? Http::response((string) file_get_contents($path)) : Http::response('', 404);
        }

        return Http::response('', 404);
    });
});

/**
 * The fixture feed, keeping only the named items, each optionally edited.
 *
 * @param  list<string>  $keep
 * @param  (Closure(DOMElement, string): void)|null  $edit  Called with each kept `<item>` and its id
 */
function healthTalkFeed(array $keep = HEALTH_TALK_ALL_IDS, ?Closure $edit = null): string
{
    $document = new DOMDocument;
    $document->preserveWhiteSpace = true;

    $loaded = $document->load(HEALTH_TALK_FIXTURES.'/feed.xml', LIBXML_NONET);
    Assert::assertTrue($loaded);

    foreach (iterator_to_array($document->getElementsByTagName('item')) as $item) {
        $id = trim((string) $item->getElementsByTagName('customid')->item(0)?->textContent);

        if (! in_array($id, $keep, true)) {
            $item->parentNode?->removeChild($item);

            continue;
        }

        if ($edit instanceof Closure) {
            $edit($item, $id);
        }
    }

    $xml = $document->saveXML();
    Assert::assertIsString($xml);

    return $xml;
}

/**
 * Serve a feed body and the fixture item pages; everything else is a 404.
 *
 * @param  list<string>  $failingPages  Item ids whose page returns a 500
 * @param  array<int|string, string>  $pages  Item page bodies that replace the fixture
 */
function fakeHealthTalk(string $feed, int $feedStatus = 200, array $failingPages = [], array $pages = [], ?Throwable $failure = null): void
{
    HealthTalkFakeSource::$feed = $feed;
    HealthTalkFakeSource::$feedStatus = $feedStatus;
    HealthTalkFakeSource::$failingPages = $failingPages;
    HealthTalkFakeSource::$pages = $pages;
    HealthTalkFakeSource::$failure = $failure;
}

/**
 * Item-page requests sent so far.
 */
function healthTalkPageRequests(): int
{
    return Http::recorded(static fn (Request $request): bool => str_contains($request->url(), '/item/'))->count();
}

/**
 * Source ids from a report map, whose numeric keys PHP stores as integers.
 *
 * @param  array<array-key, mixed>  $map
 * @return list<string>
 */
function healthTalkIds(array $map): array
{
    return array_map(strval(...), array_keys($map));
}

function runHealthTalkSync(): HealthTalkSyncReport
{
    return app(HealthTalkEpisodeSync::class)->run();
}

/**
 * A saved collection on one site.
 */
function saveHealthTalkCollection(string $handle, string $site, bool $dated): void
{
    $collection = Collection::make($handle);
    Assert::assertInstanceOf(StatamicCollection::class, $collection);
    $collection->sites([$site]);
    $collection->dated($dated);
    $collection->save();
}

function newHealthTalkEntry(): StatamicEntry
{
    $entry = Entry::make();
    Assert::assertInstanceOf(StatamicEntry::class, $entry);

    return $entry;
}

/**
 * A query over the episodes.
 */
function healthTalkQuery(): EntryQueryBuilder
{
    $query = Entry::query();
    Assert::assertInstanceOf(EntryQueryBuilder::class, $query);
    $query->where('collection', 'clinical_resources');

    return $query;
}

/**
 * The entry for a source id, or null.
 */
function healthTalkEntry(string $sourceId): ?StatamicEntry
{
    $query = healthTalkQuery();
    $query->where('source_item_id', $sourceId);

    $entry = $query->first();

    return $entry instanceof StatamicEntry ? $entry : null;
}

/**
 * The entry for a source id, failing the test when there is none.
 */
function healthTalkRequiredEntry(string $sourceId): StatamicEntry
{
    $entry = healthTalkEntry($sourceId);
    Assert::assertInstanceOf(StatamicEntry::class, $entry, "No entry for source item {$sourceId}.");

    return $entry;
}

function healthTalkEntryCount(): int
{
    return healthTalkCount(healthTalkQuery());
}

function healthTalkUnpublishedCount(): int
{
    $query = healthTalkQuery();
    $query->where('published', false);

    return healthTalkCount($query);
}

function healthTalkCount(EntryQueryBuilder $query): int
{
    $count = $query->count();
    Assert::assertIsInt($count);

    return $count;
}

/**
 * The segment rows on an entry.
 *
 * @return list<array<mixed>>
 */
function healthTalkSegments(StatamicEntry $entry): array
{
    $segments = $entry->get('segments');

    return is_array($segments) ? array_values(array_filter($segments, is_array(...))) : [];
}

/**
 * Replace the text of an item's first child element with this name.
 */
function setHealthTalkItemText(DOMElement $item, string $tag, string $text, ?string $namespace = null): void
{
    $element = $namespace === null
        ? $item->getElementsByTagName($tag)->item(0)
        : $item->getElementsByTagNameNS($namespace, $tag)->item(0);
    Assert::assertInstanceOf(DOMElement::class, $element);
    $element->textContent = $text;
}

/**
 * The logger the sync writes to in these tests.
 */
function healthTalkLogger(): HealthTalkRecordingLogger
{
    $logger = app(LoggerInterface::class);
    Assert::assertInstanceOf(HealthTalkRecordingLogger::class, $logger);

    return $logger;
}

/**
 * The mapping global's values.
 */
function healthTalkMappingVariables(): Variables
{
    $variables = GlobalSet::findByHandle('podcast_speaker_mappings')?->in('default');
    Assert::assertInstanceOf(Variables::class, $variables);

    return $variables;
}

/**
 * Replace the mapping rows.
 *
 * @param  array<string, string|null>  $rows  Speaker to a `people` id, or null for "no entry expected"
 */
function mapHealthTalkSpeakers(array $rows): void
{
    $variables = healthTalkMappingVariables();

    $stored = [];
    foreach ($rows as $speaker => $person) {
        $stored[] = [
            'id' => substr(md5($speaker), 0, 8),
            'type' => 'speaker_mapping',
            'enabled' => true,
            'speaker' => $speaker,
            'disposition' => $person === null ? HealthTalkSpeakerMappings::NO_ENTRY : HealthTalkSpeakerMappings::PERSON,
            'person' => $person === null ? null : [$person],
        ];
    }

    $variables->set('mappings', $stored);
    $variables->save();
}

/**
 * The stored mapping rows.
 *
 * @return list<array<mixed>>
 */
function healthTalkMappingRows(): array
{
    $rows = healthTalkMappingVariables()->get('mappings');

    return is_array($rows) ? array_values(array_filter($rows, is_array(...))) : [];
}

/**
 * The text of a stored ProseMirror value, flattened.
 */
function healthTalkText(mixed $nodes): string
{
    $text = '';

    foreach (is_array($nodes) ? $nodes : [] as $node) {
        if (! is_array($node)) {
            continue;
        }

        $text .= is_string($node['text'] ?? null) ? $node['text'] : '';
        $text .= healthTalkText($node['content'] ?? null).' ';
    }

    return $text;
}

/**
 * Every node type in a stored ProseMirror value.
 *
 * @return list<string>
 */
function healthTalkNodeTypes(mixed $nodes): array
{
    $types = [];

    foreach (is_array($nodes) ? $nodes : [] as $node) {
        if (is_array($node)) {
            $types[] = is_string($node['type'] ?? null) ? $node['type'] : '';
            $types = [...$types, ...healthTalkNodeTypes($node['content'] ?? null)];
        }
    }

    return $types;
}

it('imports every episode whose speakers resolve and maps the feed per the spec', function (): void {
    fakeHealthTalk(healthTalkFeed());

    $report = runHealthTalkSync();

    expect($report->completed())->toBeTrue()
        ->and($report->feedItems)->toBe(5)
        ->and($report->created)->toBe(['69402', '69184']);

    $entry = healthTalkRequiredEntry('69402');

    expect($entry->locale())->toBe('health')
        ->and($entry->blueprint() instanceof Blueprint ? $entry->blueprint()->handle() : null)->toBe('audio')
        ->and($entry->published())->toBeTrue()
        ->and($entry->get('series'))->toBe('uams-health-talk')
        ->and($entry->get('episode_number'))->toBe(120)
        ->and($entry->get('season_number'))->toBeNull()
        ->and($entry->get('episode_duration'))->toMatch('/^\d{2}:\d{2}:\d{2}$/')
        ->and($entry->get('podcast_credits'))->toBe(['guest' => ['person-stone']])
        ->and($entry->get('source_speaker_names'))->toBe(['Avery Stone, M.D.'])
        ->and($entry->date() instanceof CarbonInterface ? $entry->date()->format('Y-m-d') : null)->toBe('2026-08-27');

    // The thumbnail anchor is stripped and no image survives into the show notes
    expect(healthTalkNodeTypes($entry->get('show_notes')))->not->toContain('image')
        ->and(trim(healthTalkText($entry->get('show_notes'))))->not->toBe('')
        ->and(strlen(healthTalkText($entry->get('episode_transcript'))))->toBeGreaterThan(5000);

    $segments = healthTalkSegments($entry);
    expect($segments)->toHaveCount(1)
        ->and($segments[0]['type'] ?? null)->toBe('remote_audio')
        ->and($segments[0]['url'] ?? null)->toBe('https://support.vendor.example.test/download/69402/client_media/uams120.mp3');
});

it('defers an episode with any unresolved speaker, creating nothing and a mapping row per speaker', function (): void {
    fakeHealthTalk(healthTalkFeed());

    $report = runHealthTalkSync();

    // The panel is blocked by Casey Holt even though Morgan Reyes resolves by slug
    expect(healthTalkIds($report->deferred))->toBe(['68170', '43833', '41530'])
        ->and(array_values($report->deferred)[0])->toBe(['Casey Holt, M.D'])
        ->and(healthTalkEntry('68170'))->toBeNull()
        ->and(healthTalkEntry('43833'))->toBeNull()
        ->and(healthTalkEntry('41530'))->toBeNull()
        ->and(healthTalkEntryCount())->toBe(2);

    // The raw strings, unaltered, each unmapped -- and none added twice on a re-run
    $speakers = array_column(healthTalkMappingRows(), 'speaker');
    expect($speakers)->toBe(['Casey Holt, M.D', 'Bibor Hefubagu', 'Jamie Arden, MD'])
        ->and(array_values(array_unique(array_filter(array_column(healthTalkMappingRows(), 'disposition'), is_string(...)))))->toBe([HealthTalkSpeakerMappings::UNMAPPED]);

    runHealthTalkSync();
    expect(healthTalkMappingRows())->toHaveCount(3);
});

it('imports a deferred episode on the next run once its speakers are mapped', function (): void {
    fakeHealthTalk(healthTalkFeed());
    runHealthTalkSync();
    expect(healthTalkEntry('68170'))->toBeNull();

    mapHealthTalkSpeakers(['Casey Holt, M.D' => 'person-holt']);
    $report = runHealthTalkSync();

    $panel = healthTalkRequiredEntry('68170');
    expect($report->created)->toBe(['68170'])
        ->and($panel->get('podcast_credits'))->toBe(['guest' => ['person-reyes', 'person-holt']])
        ->and($panel->get('source_speaker_names'))->toBe(['Morgan Reyes, MD', 'Casey Holt, M.D']);
});

it('imports a speaker marked no entry expected uncredited, including the episode with no number', function (): void {
    mapHealthTalkSpeakers(['Jamie Arden, MD' => null, 'Bibor Hefubagu' => null]);
    fakeHealthTalk(healthTalkFeed());

    $report = runHealthTalkSync();

    $bioPod = healthTalkRequiredEntry('41530');
    $noTranscript = healthTalkRequiredEntry('43833');

    expect($report->created)->toContain('41530', '43833')
        ->and($bioPod->get('episode_number'))->toBeNull()
        ->and($bioPod->get('podcast_credits'))->toBe(['guest' => []])
        ->and($bioPod->published())->toBeTrue()
        ->and($noTranscript->get('episode_transcript'))->toBeNull()
        ->and($noTranscript->get('episode_number'))->toBe(37);
});

it('creates a newly published episode on the next run and never duplicates on a re-run', function (): void {
    fakeHealthTalk(healthTalkFeed(['69184']));
    runHealthTalkSync();
    expect(healthTalkEntryCount())->toBe(1);

    fakeHealthTalk(healthTalkFeed(['69402', '69184']));
    $report = runHealthTalkSync();

    expect($report->created)->toBe(['69402'])
        ->and($report->updated)->toBe([])
        ->and(healthTalkEntryCount())->toBe(2);

    // An unchanged feed fetches no item page and writes nothing
    $pagesBefore = healthTalkPageRequests();
    $rerun = runHealthTalkSync();
    expect($rerun->created)->toBe([])
        ->and($rerun->updated)->toBe([])
        ->and(healthTalkEntryCount())->toBe(2)
        ->and(healthTalkPageRequests())->toBe($pagesBefore);
});

it('updates changed feed metadata in place without clobbering fields the feed does not supply', function (): void {
    fakeHealthTalk(healthTalkFeed(['69402']));
    runHealthTalkSync();

    $entry = healthTalkRequiredEntry('69402');
    $id = $entry->id();
    $slug = $entry->slug();

    // Editor work: another credit role, a second segment, and a field the feed never sets
    $entry->set('podcast_credits', ['guest' => ['person-stone'], 'host' => ['person-nibefit']]);
    $entry->set('segments', [...healthTalkSegments($entry), ['id' => 'editor01', 'type' => 'youtube', 'enabled' => true, 'video_id' => 'abc']]);
    $entry->set('related_resources_note', 'kept');
    $entry->save();

    fakeHealthTalk(healthTalkFeed(['69402'], function (DOMElement $item): void {
        setHealthTalkItemText($item, 'title', 'A retitled episode');
        setHealthTalkItemText($item, 'duration', '00:12:34', 'http://www.itunes.com/dtds/podcast-1.0.dtd');
    }));
    $report = runHealthTalkSync();

    $updated = healthTalkRequiredEntry('69402');
    expect($report->updated)->toBe(['69402'])
        ->and(healthTalkEntryCount())->toBe(1)
        ->and($updated->id())->toBe($id)
        ->and($updated->slug())->toBe($slug)
        ->and($updated->get('title'))->toBe('A retitled episode')
        ->and($updated->get('episode_duration'))->toBe('00:12:34')
        ->and($updated->get('podcast_credits'))->toBe(['guest' => ['person-stone'], 'host' => ['person-nibefit']])
        ->and($updated->get('related_resources_note'))->toBe('kept')
        ->and(array_column(healthTalkSegments($updated), 'type'))->toBe(['remote_audio', 'youtube']);
});

it('unpublishes a withdrawn episode, keeping it whole, and republishes it when it returns', function (): void {
    fakeHealthTalk(healthTalkFeed(['69402', '69184']));
    runHealthTalkSync();

    fakeHealthTalk(healthTalkFeed(['69184']));
    $report = runHealthTalkSync();

    $withdrawn = healthTalkRequiredEntry('69402');
    $unpublishedLogs = healthTalkLogger()->transitions('unpublished');
    expect($report->unpublished)->toBe(['69402'])
        ->and($withdrawn->published())->toBeFalse()
        ->and($withdrawn->get('podcast_credits'))->toBe(['guest' => ['person-stone']])
        ->and(healthTalkText($withdrawn->get('episode_transcript')))->not->toBe('')
        ->and($unpublishedLogs)->toHaveCount(1)
        ->and($unpublishedLogs[0]['context'] ?? [])->toMatchArray([
            'source_item_id' => '69402',
            'title' => $withdrawn->get('title'),
        ]);

    fakeHealthTalk(healthTalkFeed(['69402', '69184']));
    $returned = runHealthTalkSync();

    expect($returned->republished)->toBe(['69402'])
        ->and(healthTalkRequiredEntry('69402')->published())->toBeTrue()
        ->and(healthTalkEntryCount())->toBe(2);
});

it('logs every publication transition with the episode id, title and direction', function (): void {
    fakeHealthTalk(healthTalkFeed(['69402', '69184']));
    runHealthTalkSync();

    $published = healthTalkLogger()->transitions('published');
    expect(array_column(array_column($published, 'context'), 'source_item_id'))->toBe(['69402', '69184']);

    foreach ($published as $record) {
        expect($record['context']['title'])->toBeString()->not->toBe('');
    }
});

it('changes nothing and surfaces an error when the feed cannot be read', function (Closure $fake, string $reason): void {
    fakeHealthTalk(healthTalkFeed(['69402', '69184']));
    runHealthTalkSync();
    $before = Cache::get(HealthTalkEpisodeSync::LAST_COMPLETED_REPORT_CACHE_KEY);

    $fake();
    $report = runHealthTalkSync();

    expect($report->completed())->toBeFalse()
        ->and($report->aborted)->toContain($reason)
        ->and($report->unpublished)->toBe([])
        ->and(healthTalkRequiredEntry('69402')->published())->toBeTrue()
        ->and(healthTalkRequiredEntry('69184')->published())->toBeTrue()
        ->and(Cache::get(HealthTalkEpisodeSync::LAST_REPORT_CACHE_KEY))->toMatchArray(['aborted' => $report->aborted])
        ->and(Cache::get(HealthTalkEpisodeSync::LAST_COMPLETED_REPORT_CACHE_KEY))->toBe($before)
        ->and(array_column(healthTalkLogger()->records, 'level'))->toContain('error');
})->with([
    'a non-200' => [fn () => fakeHealthTalk('', 503), 'HTTP 503'],
    'a zero-item feed' => [fn () => fakeHealthTalk(healthTalkFeed([])), 'zero items'],
    'an unreadable body' => [fn () => fakeHealthTalk('<html>maintenance</html>'), 'not a readable RSS'],
    'a transport failure' => [fn () => fakeHealthTalk('', failure: new ConnectionException('timed out')), 'timed out'],
]);

it('aborts rather than unpublish more episodes than the threshold allows', function (): void {
    mapHealthTalkSpeakers(['Jamie Arden, MD' => null, 'Bibor Hefubagu' => null]);
    fakeHealthTalk(healthTalkFeed());
    runHealthTalkSync();
    config()->set('uams_health_talk.max_unpublish_per_run', 2);

    fakeHealthTalk(healthTalkFeed(['69402']));
    $report = runHealthTalkSync();

    expect($report->completed())->toBeFalse()
        ->and($report->aborted)->toContain('would unpublish 3')
        ->and($report->unpublished)->toBe([])
        ->and(healthTalkUnpublishedCount())->toBe(0);

    // At the threshold it proceeds
    config()->set('uams_health_talk.max_unpublish_per_run', 3);
    expect(runHealthTalkSync()->unpublished)->toHaveCount(3);
});

it('keeps processing the other episodes when one item page fails', function (): void {
    fakeHealthTalk(healthTalkFeed(['69402', '69184']), failingPages: ['69402']);

    $report = runHealthTalkSync();

    expect($report->completed())->toBeTrue()
        ->and(healthTalkIds($report->pageErrors))->toBe(['69402'])
        ->and($report->created)->toBe(['69184'])
        ->and(healthTalkEntry('69402'))->toBeNull();
});

it('never publishes an entry with an unresolved speaker: a changed speaker list holds the existing credits', function (): void {
    fakeHealthTalk(healthTalkFeed(['69402']));
    runHealthTalkSync();

    // The same item, now with a new speaker nobody has mapped, and withdrawn meanwhile
    $entry = healthTalkRequiredEntry('69402');
    $entry->published(false);
    $entry->save();

    $page = (string) file_get_contents(HEALTH_TALK_FIXTURES.'/item-69402.html');
    $page = str_replace('<h6> Avery Stone, M.D. </h6>', '<h6> Avery Stone, M.D. | Riley Quinn </h6>', $page, $replaced);

    expect($replaced)->toBe(1);

    fakeHealthTalk(healthTalkFeed(['69402'], function (DOMElement $item): void {
        setHealthTalkItemText($item, 'title', 'Retitled');
    }), pages: ['69402' => $page]);
    $report = runHealthTalkSync();

    $updated = healthTalkRequiredEntry('69402');
    expect(healthTalkIds($report->heldCredits))->toBe(['69402'])
        ->and(array_values($report->heldCredits))->toBe([['Riley Quinn']])
        ->and($report->deferred)->toBe([])
        ->and($report->republished)->toBe([])
        ->and($updated->published())->toBeFalse()
        ->and($updated->get('title'))->toBe('Retitled')
        ->and($updated->get('podcast_credits'))->toBe(['guest' => ['person-stone']])
        ->and($updated->get('source_speaker_names'))->toBe(['Avery Stone, M.D.', 'Riley Quinn'])
        ->and(array_column(healthTalkMappingRows(), 'speaker'))->toBe(['Riley Quinn']);

    // Mapped later, the credit and the republish arrive without the page being fetched again
    mapHealthTalkSpeakers(['Riley Quinn' => 'person-nibefit']);
    $pagesBefore = healthTalkPageRequests();
    $mapped = runHealthTalkSync();

    $credited = healthTalkRequiredEntry('69402');
    expect($mapped->heldCredits)->toBe([])
        ->and($mapped->republished)->toBe(['69402'])
        ->and($credited->published())->toBeTrue()
        ->and($credited->get('podcast_credits'))->toBe(['guest' => ['person-stone', 'person-nibefit']])
        ->and(healthTalkPageRequests())->toBe($pagesBefore);
});

it('re-resolves an existing entry when its mapping changes, without refetching the page', function (): void {
    mapHealthTalkSpeakers(['Avery Stone, M.D.' => 'person-reyes']);
    fakeHealthTalk(healthTalkFeed(['69402']));
    runHealthTalkSync();
    expect(healthTalkRequiredEntry('69402')->get('podcast_credits'))->toBe(['guest' => ['person-reyes']]);

    mapHealthTalkSpeakers(['Avery Stone, M.D.' => 'person-holt']);
    $pagesBefore = healthTalkPageRequests();
    $report = runHealthTalkSync();

    expect($report->updated)->toBe(['69402'])
        ->and(healthTalkRequiredEntry('69402')->get('podcast_credits'))->toBe(['guest' => ['person-holt']])
        ->and(healthTalkPageRequests())->toBe($pagesBefore);

    // Back to the slug once the row says nobody, which credits no one
    mapHealthTalkSpeakers(['Avery Stone, M.D.' => null]);
    runHealthTalkSync();
    expect(healthTalkRequiredEntry('69402')->get('podcast_credits'))->toBe(['guest' => []]);
});

it('changes nothing when the speaker mapping global set is missing', function (): void {
    fakeHealthTalk(healthTalkFeed());
    $set = GlobalSet::findByHandle('podcast_speaker_mappings');
    Assert::assertInstanceOf(StatamicGlobalSet::class, $set);
    $set->delete();

    $report = runHealthTalkSync();

    expect($report->completed())->toBeFalse()
        ->and($report->aborted)->toContain('speaker mapping global set does not exist')
        ->and(healthTalkEntryCount())->toBe(0);
});

it('refuses to start while another run holds the lock', function (): void {
    fakeHealthTalk(healthTalkFeed(['69402']));
    $lock = Cache::lock(HealthTalkEpisodeSync::LOCK_KEY, 60);
    expect($lock->get())->toBeTrue();

    $report = runHealthTalkSync();
    $lock->release();

    expect($report->completed())->toBeFalse()
        ->and($report->aborted)->toContain('already running')
        ->and(healthTalkEntryCount())->toBe(0)
        ->and(Cache::get(HealthTalkEpisodeSync::LAST_REPORT_CACHE_KEY))->toBeNull();
    Http::assertNothingSent();
});

it('drops link targets outside http, https and mailto from converted show notes', function (): void {
    fakeHealthTalk(healthTalkFeed(['69402'], function (DOMElement $item): void {
        // The conversion itself already drops `javascript:` and `data:`; these it keeps, so only the scheme filter removes them
        setHealthTalkItemText($item, 'description', '<p>Hear <a href="//evil.test/x">this</a>, <a href="statamic://entry::abc">that</a>, <a href="tel:5015550100">call</a> and <a href="https://uamshealth.com/">read</a>.<img src="https://x.test/a.png"><script>alert(1)</script></p>');
    }));

    runHealthTalkSync();

    $notes = json_encode(healthTalkRequiredEntry('69402')->get('show_notes'));
    expect($notes)->toContain('https:\/\/uamshealth.com\/')
        ->toContain('this')
        ->not->toContain('evil.test')
        ->not->toContain('statamic:')
        ->not->toContain('tel:')
        ->not->toContain('x.test')
        ->not->toContain('alert');
});

it('holds converted HTML to the node types each field can edit', function (): void {
    fakeHealthTalk(healthTalkFeed(['69402'], function (DOMElement $item): void {
        setHealthTalkItemText($item, 'description', '<h1>Top</h1><table><tr><td>Cell text</td></tr></table><p>After <code>x</code></p>');
    }), pages: ['69402' => str_replace(
        '<strong>Transcription:</strong>',
        '<strong>Transcription:</strong><h2>Heading in transcript</h2><ul><li>Listed line</li></ul>',
        (string) file_get_contents(HEALTH_TALK_FIXTURES.'/item-69402.html')
    )]);

    runHealthTalkSync();
    $entry = healthTalkRequiredEntry('69402');

    // Show notes keep headings, raised to h2, and lose the table but not its text
    expect(healthTalkNodeTypes($entry->get('show_notes')))->not->toContain('table', 'tableRow', 'tableCell')
        ->toContain('heading')
        ->and(json_encode($entry->get('show_notes')))->toContain('"level":2')->toContain('Cell text')->not->toContain('"level":1');

    // The transcript's editor has paragraphs only, so everything is unwrapped into them
    expect(array_values(array_unique(healthTalkNodeTypes($entry->get('episode_transcript')))))->toEqualCanonicalizing(['paragraph', 'text', 'hardBreak'])
        ->and(healthTalkText($entry->get('episode_transcript')))->toContain('Listed line');
});

it('runs from the console, exiting non-zero when the run changed nothing', function (): void {
    fakeHealthTalk(healthTalkFeed(['69402']));
    expect(Artisan::call('podcasts:sync-health-talk'))->toBe(0)
        ->and(Artisan::output())->toContain('1 feed items: 1 created, 0 updated, 0 unpublished, 0 re-published, 0 deferred on 0 unmapped speakers, 0 item pages failed.');

    fakeHealthTalk('', 503);
    expect(Artisan::call('podcasts:sync-health-talk'))->toBe(1)
        ->and(Artisan::output())->toContain('HTTP 503');
});

it('lifts the execution time limit for the console run', function (): void {
    fakeHealthTalk(healthTalkFeed(['69402']));
    set_time_limit(30);

    try {
        Artisan::call('podcasts:sync-health-talk');

        // A backfill outlives any web-sized limit, so the command clears it rather than inheriting one
        expect(ini_get('max_execution_time'))->toBe('0');
    } finally {
        set_time_limit(0);
    }
});

it('is registered on the schedule, daily, from its configured cron', function (): void {
    // The app's own schedule was built at boot, before this test set a feed address
    $schedule = new Schedule;
    ServiceProvider::scheduleSync($schedule);

    $events = collect($schedule->events())
        ->filter(static fn (Event $event): bool => $event->description === SyncHealthTalkEpisodes::class);

    expect($events)->toHaveCount(1)
        ->and($events->first()?->expression)->toBe(config()->string('uams_health_talk.schedule.cron'))
        ->and(config('uams_health_talk.schedule.cron'))->toBe('30 4 * * *');
});

/*
|--------------------------------------------------------------------------
| The run's edges, logs and lookups (UAMS-Web/uams-statamic#919)
|--------------------------------------------------------------------------
*/

/**
 * Narrow a value to an expected class, failing by name when it is something else.
 *
 * @template TExpected of object
 *
 * @param  class-string<TExpected>  $expected  The class required.
 * @param  mixed  $value  The value to narrow.
 * @param  string  $subject  What the value is, named for the failure message.
 * @return TExpected The value, typed as the expected class.
 */
function healthTalkMustBe(string $expected, mixed $value, string $subject): object
{
    if (! $value instanceof $expected) {
        throw new RuntimeException(sprintf('Expected %s to be a %s, got %s.', $subject, $expected, get_debug_type($value)));
    }

    return $value;
}

/**
 * The records the sync logged with this message.
 *
 * @return list<array{level: string, message: string, context: array<mixed>}>
 */
function healthTalkLogged(string $message): array
{
    return array_values(array_filter(healthTalkLogger()->records, static fn (array $record): bool => $record['message'] === $message));
}

/**
 * Entry ids saved while the callback runs.
 *
 * @return list<mixed>
 */
function healthTalkSavesDuring(Closure $callback): array
{
    $saved = [];
    EventFacade::listen(EntrySaved::class, static function (EntrySaved $event) use (&$saved): void {
        $saved[] = $event->entry instanceof StatamicEntry ? $event->entry->id() : null;
    });

    $callback();

    return $saved;
}

/**
 * Save an episode entry outside the sync, as an editor or an import would.
 *
 * @param  array<string, mixed>  $data
 */
function saveHealthTalkEpisode(string $id, array $data, string $collection = 'clinical_resources', string $site = 'health'): StatamicEntry
{
    $entry = newHealthTalkEntry();
    $entry->collection($collection);
    $entry->locale($site);
    $entry->id($id);
    $entry->slug($id);
    $entry->data($data);
    $entry->saveQuietly();

    return $entry;
}

it('holds the run lock for an hour', function (): void {
    // The array store keeps each lock's expiry, read here while the run holds the lock
    Cache::setDefaultDriver('array');
    $now = CarbonImmutable::parse('2026-12-05 00:00:00');
    CarbonImmutable::setTestNow($now);
    config()->set('uams_health_talk.source.pause_ms', 1);
    Sleep::fake();

    $expiresAt = null;
    Sleep::whenFakingSleep(static function () use (&$expiresAt): void {
        $store = Cache::store()->getStore();
        Assert::assertInstanceOf(ArrayStore::class, $store);
        $expiresAt ??= $store->locks[HealthTalkEpisodeSync::LOCK_KEY]['expiresAt'] ?? null;
    });
    fakeHealthTalk(healthTalkFeed(['69402', '69184']));

    try {
        runHealthTalkSync();
    } finally {
        CarbonImmutable::setTestNow();
    }

    expect($expiresAt instanceof CarbonInterface ? $expiresAt->getTimestamp() : null)->toBe($now->addHour()->getTimestamp());
});

it('logs why it refused to start while another run holds the lock', function (): void {
    fakeHealthTalk(healthTalkFeed(['69402']));
    $lock = Cache::lock(HealthTalkEpisodeSync::LOCK_KEY, 60);
    expect($lock->get())->toBeTrue();

    runHealthTalkSync();
    $lock->release();

    expect(healthTalkLogged('Another UAMS Health Talk sync is already running.'))->toHaveCount(1);
});

it('aborts, logging the reason, when the destination blueprint does not exist', function (): void {
    config()->set('uams_health_talk.destination.blueprint', 'missing_blueprint');
    fakeHealthTalk(healthTalkFeed(['69402']));

    $report = runHealthTalkSync();

    expect($report->aborted)->toBe('The clinical_resources/missing_blueprint blueprint does not exist.')
        ->and(healthTalkEntryCount())->toBe(0)
        ->and(healthTalkLogged('UAMS Health Talk sync aborted; no entries were changed.')[0]['context'] ?? null)
        ->toBe(['reason' => 'The clinical_resources/missing_blueprint blueprint does not exist.']);
});

it('pauses between item-page requests, not before the first', function (): void {
    config()->set('uams_health_talk.source.pause_ms', 1);
    Sleep::fake();
    fakeHealthTalk(healthTalkFeed(['69402', '69184', '68170']));

    runHealthTalkSync();

    expect(healthTalkPageRequests())->toBe(3);
    Sleep::assertSequence([Sleep::for(1)->milliseconds(), Sleep::for(1)->milliseconds()]);
});

it('never pauses when the pause is zero', function (): void {
    Sleep::fake();
    fakeHealthTalk(healthTalkFeed(['69402', '69184', '68170']));

    runHealthTalkSync();

    expect(healthTalkPageRequests())->toBe(3);
    Sleep::assertNeverSlept();
});

it('logs a failed item page with its id, title and error', function (): void {
    fakeHealthTalk(healthTalkFeed(['69402']), failingPages: ['69402']);

    runHealthTalkSync();

    $context = healthTalkLogged('UAMS Health Talk item page could not be fetched; its feed changes wait for the next run.')[0]['context'] ?? [];
    expect(array_keys($context))->toBe(['source_item_id', 'title', 'error'])
        ->and($context['source_item_id'])->toBe('69402')
        ->and($context['title'])->toBeString()->not->toBe('')
        ->and($context['error'])->toBeString()->not->toBe('');
});

it('logs the run summary with every count', function (): void {
    fakeHealthTalk(healthTalkFeed(['69402', '43833']));

    runHealthTalkSync();

    expect(healthTalkLogged('UAMS Health Talk sync finished.')[0]['context'] ?? null)->toBe([
        'feed_items' => 2,
        'created' => 1,
        'updated' => 0,
        'unpublished' => 0,
        'republished' => 0,
        'deferred' => 1,
        'page_errors' => 0,
        'mapping_rows_added' => 1,
    ]);
});

it('logs a deferred episode with its id, title and unresolved speakers', function (): void {
    fakeHealthTalk(healthTalkFeed(['43833']));

    runHealthTalkSync();

    $context = healthTalkLogged('UAMS Health Talk episode deferred: a speaker is not mapped yet.')[0]['context'] ?? [];
    expect(array_keys($context))->toBe(['source_item_id', 'title', 'unresolved_speakers'])
        ->and($context['source_item_id'])->toBe('43833')
        ->and($context['title'])->toBeString()->not->toBe('')
        ->and($context['unresolved_speakers'])->toBe(['Bibor Hefubagu']);
});

it('creates an episode on the destination blueprint, published, under its title slug', function (): void {
    // A second blueprint that the collection would pick first, so the entry must name its own
    $other = BlueprintFacade::make('a_first');
    $other->setNamespace('collections.clinical_resources');
    $other->setContents(['title' => 'A first', 'tabs' => ['main' => ['sections' => [['fields' => [['handle' => 'title', 'field' => ['type' => 'text']]]]]]]]);
    $other->save();

    $default = healthTalkMustBe(StatamicCollection::class, Collection::findByHandle('clinical_resources'), 'the episode collection')->entryBlueprint();
    expect($default instanceof Blueprint ? $default->handle() : null)->toBe('a_first');

    fakeHealthTalk(healthTalkFeed(['69402']));

    runHealthTalkSync();

    $entry = healthTalkRequiredEntry('69402');
    $blueprint = $entry->blueprint();
    $title = $entry->get('title');
    expect($blueprint instanceof Blueprint ? $blueprint->handle() : null)->toBe('audio')
        ->and($entry->published())->toBeTrue()
        ->and($entry->slug())->toBe(Str::slug(is_string($title) ? $title : ''));
});

it('slugs an episode whose title has no letters from its source id', function (): void {
    fakeHealthTalk(healthTalkFeed(['69402'], function (DOMElement $item): void {
        setHealthTalkItemText($item, 'title', '!!!');
    }));

    runHealthTalkSync();

    expect(healthTalkRequiredEntry('69402')->slug())->toBe('uams-health-talk-69402');
});

it('suffixes the slug with the source id only when another episode holds it', function (): void {
    saveHealthTalkEpisode('editor-episode', ['title' => 'Editor episode']);
    fakeHealthTalk(healthTalkFeed(['69402', '69184'], function (DOMElement $item, string $id): void {
        if ($id === '69402') {
            setHealthTalkItemText($item, 'title', 'Editor episode');
        }
    }));

    runHealthTalkSync();

    $nibefit = healthTalkRequiredEntry('69184');
    $title = $nibefit->get('title');
    expect(healthTalkRequiredEntry('69402')->slug())->toBe('editor-episode-69402')
        ->and($nibefit->slug())->toBe(Str::slug(is_string($title) ? $title : ''));
});

it('updates the date, audio and log of an episode whose feed item changed', function (): void {
    fakeHealthTalk(healthTalkFeed(['69402']));
    runHealthTalkSync();

    fakeHealthTalk(healthTalkFeed(['69402'], function (DOMElement $item): void {
        setHealthTalkItemText($item, 'pubDate', 'Mon, 02 Mar 2026 10:15:00 +0000');
        $enclosure = $item->getElementsByTagName('enclosure')->item(0);
        Assert::assertInstanceOf(DOMElement::class, $enclosure);
        $enclosure->setAttribute('url', 'https://support.vendor.example.test/download/69402/client_media/new-audio.mp3');
    }));
    $report = runHealthTalkSync();

    $entry = healthTalkRequiredEntry('69402');
    $date = $entry->date();
    expect($report->updated)->toBe(['69402'])
        ->and($date instanceof CarbonInterface ? $date->format('Y-m-d H:i') : null)->toBe('2026-03-02 10:15')
        ->and((string) json_encode(healthTalkSegments($entry)))->toContain('new-audio.mp3')
        ->and(array_keys(healthTalkLogged('UAMS Health Talk episode updated from the feed.')[0]['context'] ?? []))->toBe(['source_item_id', 'title']);
});

it('reads a feed item without a date as matching on its date', function (): void {
    fakeHealthTalk(healthTalkFeed(['69402']));
    runHealthTalkSync();

    fakeHealthTalk(healthTalkFeed(['69402'], function (DOMElement $item): void {
        $pubDate = $item->getElementsByTagName('pubDate')->item(0);
        Assert::assertInstanceOf(DOMElement::class, $pubDate);
        $item->removeChild($pubDate);
    }));

    expect(runHealthTalkSync()->updated)->toBe([]);
});

it('keeps walking the feed after updating an episode', function (): void {
    fakeHealthTalk(healthTalkFeed(['69402']));
    runHealthTalkSync();

    fakeHealthTalk(healthTalkFeed(['69402', '69184'], function (DOMElement $item, string $id): void {
        if ($id === '69402') {
            setHealthTalkItemText($item, 'title', 'A retitled episode');
        }
    }));
    $report = runHealthTalkSync();

    expect($report->updated)->toBe(['69402'])
        ->and($report->created)->toBe(['69184']);
});

it('reads show notes stored with their keys in another order as unchanged', function (): void {
    fakeHealthTalk(healthTalkFeed(['69402']));
    runHealthTalkSync();

    $entry = healthTalkRequiredEntry('69402');
    $notes = $entry->get('show_notes');
    expect($notes)->toBeArray();
    $entry->set('show_notes', array_map(static fn (mixed $node): mixed => is_array($node) ? array_reverse($node, true) : $node, is_array($notes) ? $notes : []));
    $entry->saveQuietly();

    expect(runHealthTalkSync()->updated)->toBe([]);
});

it('logs an episode returning to the feed as published again', function (): void {
    fakeHealthTalk(healthTalkFeed(['69402', '69184']));
    runHealthTalkSync();
    fakeHealthTalk(healthTalkFeed(['69184']));
    runHealthTalkSync();

    fakeHealthTalk(healthTalkFeed(['69402', '69184']));
    runHealthTalkSync();

    expect(healthTalkLogged('UAMS Health Talk episode published: returned to the feed.'))->toHaveCount(1);
});

it('republishes a returning episode whose item page fails', function (): void {
    fakeHealthTalk(healthTalkFeed(['69402', '69184']));
    runHealthTalkSync();
    fakeHealthTalk(healthTalkFeed(['69184']));
    runHealthTalkSync();

    fakeHealthTalk(healthTalkFeed(['69402', '69184'], function (DOMElement $item, string $id): void {
        if ($id === '69402') {
            setHealthTalkItemText($item, 'title', 'A retitled episode');
        }
    }), failingPages: ['69402']);
    $report = runHealthTalkSync();

    expect(healthTalkIds($report->pageErrors))->toBe(['69402'])
        ->and($report->republished)->toBe(['69402'])
        ->and(healthTalkRequiredEntry('69402')->published())->toBeTrue();
});

/**
 * @param  list<string>  $failingPages
 */
function healthTalkHeldCreditsSaves(Closure $edit, array $failingPages): void
{
    fakeHealthTalk(healthTalkFeed(['69402']));
    runHealthTalkSync();
    $id = healthTalkRequiredEntry('69402')->id();
    mapHealthTalkSpeakers([]);

    fakeHealthTalk(healthTalkFeed(['69402'], $edit), failingPages: $failingPages);
    $saved = healthTalkSavesDuring(static fn (): HealthTalkSyncReport => runHealthTalkSync());

    expect($saved)->not->toContain($id);
}

it('saves no unchanged episode whose credits are held', function (Closure $edit, array $failingPages): void {
    healthTalkHeldCreditsSaves($edit, array_values(array_filter($failingPages, is_string(...))));
})->with([
    'the feed item is unchanged' => [static function (DOMElement $item): void {}, []],
    'the item changed and its page fails' => [static function (DOMElement $item): void {
        setHealthTalkItemText($item, 'title', 'A retitled episode');
    }, ['69402']],
]);

it('credits a person once when two speakers map to them', function (): void {
    mapHealthTalkSpeakers(['Morgan Reyes, MD' => 'person-reyes', 'Casey Holt, M.D' => 'person-reyes']);
    fakeHealthTalk(healthTalkFeed(['68170']));

    runHealthTalkSync();

    expect(healthTalkRequiredEntry('68170')->get('podcast_credits'))->toBe(['guest' => ['person-reyes']]);
});

it('keys existing episodes by source id: the first wins, and an empty or non-scalar id is skipped', function (): void {
    saveHealthTalkEpisode('dup-a', ['title' => 'Duplicate A', 'source_item_id' => '77777']);
    saveHealthTalkEpisode('dup-b', ['title' => 'Duplicate B', 'source_item_id' => '77777']);
    saveHealthTalkEpisode('empty-id', ['title' => 'Empty id', 'source_item_id' => '']);
    saveHealthTalkEpisode('list-id', ['title' => 'List id', 'source_item_id' => ['77777']]);
    // The Stache cannot filter on a field that holds a list in one entry, so the first duplicate is read in order
    $first = null;
    $all = healthTalkQuery()->get();
    foreach (is_iterable($all) ? $all : [] as $candidate) {
        if ($candidate instanceof StatamicEntry && $candidate->get('source_item_id') === '77777') {
            $first = $candidate;

            break;
        }
    }
    Assert::assertInstanceOf(StatamicEntry::class, $first);
    fakeHealthTalk(healthTalkFeed(['69402']));

    $report = runHealthTalkSync();

    $published = static function (mixed $id): ?bool {
        $entry = is_string($id) ? Entry::find($id) : null;

        return $entry instanceof StatamicEntry ? $entry->published() === true : null;
    };
    $other = $first->id() === 'dup-a' ? 'dup-b' : 'dup-a';
    expect($report->unpublished)->toBe(['77777'])
        ->and($published($first->id()))->toBeFalse()
        ->and($published($other))->toBeTrue()
        ->and($published('empty-id'))->toBeTrue()
        ->and($published('list-id'))->toBeTrue();
});

it('logs an unpublished episode with an integer source id and no title', function (): void {
    saveHealthTalkEpisode('int-id', ['source_item_id' => 88888]);
    fakeHealthTalk(healthTalkFeed(['69402']));

    runHealthTalkSync();

    expect(healthTalkLogger()->transitions('unpublished')[0]['context'] ?? null)->toBe([
        'source_item_id' => '88888',
        'title' => '',
        'direction' => 'unpublished',
    ]);
});

it('leaves an episode in another collection alone', function (): void {
    saveHealthTalkEpisode('other-collection', ['title' => 'Elsewhere', 'source_item_id' => '55555'], collection: 'people', site: 'default');
    fakeHealthTalk(healthTalkFeed(['69402']));

    $report = runHealthTalkSync();

    expect($report->unpublished)->toBe([])
        ->and(healthTalkMustBe(StatamicEntry::class, Entry::find('other-collection'), 'the other collection entry')->published())->toBeTrue();
});

it('updates an episode whose feed item has no date, keeping its date', function (): void {
    fakeHealthTalk(healthTalkFeed(['69402']));
    runHealthTalkSync();
    $before = healthTalkRequiredEntry('69402')->date();

    fakeHealthTalk(healthTalkFeed(['69402'], function (DOMElement $item): void {
        setHealthTalkItemText($item, 'title', 'A retitled episode');
        $pubDate = $item->getElementsByTagName('pubDate')->item(0);
        Assert::assertInstanceOf(DOMElement::class, $pubDate);
        $item->removeChild($pubDate);
    }));
    $report = runHealthTalkSync();

    $after = healthTalkRequiredEntry('69402')->date();
    expect($report->updated)->toBe(['69402'])
        ->and($after instanceof CarbonInterface ? $after->getTimestamp() : null)->toBe($before instanceof CarbonInterface ? $before->getTimestamp() : false);
});

it('updates an episode whose feed date alone changed', function (): void {
    fakeHealthTalk(healthTalkFeed(['69402']));
    runHealthTalkSync();

    fakeHealthTalk(healthTalkFeed(['69402'], function (DOMElement $item): void {
        setHealthTalkItemText($item, 'pubDate', 'Mon, 02 Mar 2026 10:15:00 +0000');
    }));

    expect(runHealthTalkSync()->updated)->toBe(['69402']);
});

it('updates an episode stored without a date', function (): void {
    saveHealthTalkEpisode('no-date', ['title' => 'Undated', 'source_item_id' => '69402']);
    fakeHealthTalk(healthTalkFeed(['69402']));

    expect(runHealthTalkSync()->updated)->toBe(['69402']);
});

it('keeps the guests a list when a repeated person drops out of the middle', function (): void {
    $page = (string) file_get_contents(HEALTH_TALK_FIXTURES.'/item-68170.html');
    $page = str_replace('Morgan Reyes, MD | Casey Holt, M.D', 'Morgan Reyes, MD | Casey Holt, M.D | Bibor Hefubagu', $page);
    mapHealthTalkSpeakers(['Casey Holt, M.D' => 'person-reyes', 'Bibor Hefubagu' => 'person-nibefit']);
    fakeHealthTalk(healthTalkFeed(['68170']), pages: ['68170' => $page]);

    runHealthTalkSync();

    expect(healthTalkRequiredEntry('68170')->get('podcast_credits'))->toBe(['guest' => ['person-reyes', 'person-nibefit']]);
});

it('leaves an episode in another collection on the same site alone', function (): void {
    saveHealthTalkCollection('other_audio', 'health', dated: true);
    saveHealthTalkEpisode('other-collection-health', ['title' => 'Elsewhere', 'source_item_id' => '55556'], collection: 'other_audio');
    fakeHealthTalk(healthTalkFeed(['69402']));

    expect(runHealthTalkSync()->unpublished)->toBe([]);
});

it('leaves an episode of the same collection on another site alone', function (): void {
    $collection = healthTalkMustBe(StatamicCollection::class, Collection::findByHandle('clinical_resources'), 'the episode collection');
    $collection->sites(['health', 'default']);
    $collection->save();
    saveHealthTalkEpisode('other-site', ['title' => 'Elsewhere', 'source_item_id' => '55557'], site: 'default');
    fakeHealthTalk(healthTalkFeed(['69402']));

    expect(runHealthTalkSync()->unpublished)->toBe([]);
});
