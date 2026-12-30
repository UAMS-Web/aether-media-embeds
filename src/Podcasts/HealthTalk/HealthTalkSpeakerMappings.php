<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\MediaEmbeds\Podcasts\HealthTalk;

use Illuminate\Support\Str;
use Statamic\Contracts\Globals\GlobalSet as GlobalSetContract;
use Statamic\Entries\Entry;
use Statamic\Facades\Entry as EntryFacade;
use Statamic\Facades\GlobalSet;
use Statamic\Globals\Variables;
use Statamic\Stache\Query\EntryQueryBuilder;

/**
 * Resolves UAMS Health Talk speakers to `people` entries (UAMS-Web/uams-statamic-archive#1803).
 *
 * Resolution never guesses by name. A speaker resolves in this order:
 *
 * 1. a mapping row whose speaker string matches exactly, either to a `people`
 *    entry or to "no entry expected": first the name the item page shows, then
 *    the same speaker's name in the player's guest list
 *    (UAMS-Web/aether-media-embeds#70). A row still not yet mapped is passed
 *    over;
 * 2. the `uamshealth.com/provider/<slug>/` slug the item page links for that
 *    speaker, when a `people` entry has that slug;
 *
 * and is otherwise unresolved. A person withheld from public view (visibility
 * level 4, UAMS-Web/uams-statamic-archive#3145) resolves as "no entry expected"
 * on either path, so the episode imports with that speaker uncredited rather
 * than naming them or waiting on a row nobody should fill. The other levels
 * credit the person as before: below Full the person has no profile URL, so
 * the reference renders as their name without a link.
 *
 * The rows live in a global set's replicator so
 * editors maintain them without a deploy, and the sync appends a row for each
 * unresolved speaker so the backlog maintains itself.
 */
final class HealthTalkSpeakerMappings
{
    /**
     * A row mapped to a `people` entry.
     */
    public const string PERSON = 'person';

    /**
     * A row deliberately resolving to nobody: the speaker imports uncredited.
     */
    public const string NO_ENTRY = 'none';

    /**
     * A row the sync added and nobody has mapped yet.
     */
    public const string UNMAPPED = 'unmapped';

    /**
     * The replicator field holding the rows.
     */
    public const string FIELD = 'mappings';

    /**
     * The replicator set every row uses.
     */
    public const string SET = 'speaker_mapping';

    /**
     * The `people` collection's handle while `people.collection` is unset.
     */
    public const string DEFAULT_PEOPLE_COLLECTION = 'people';

    /**
     * The `people` field holding a person's public visibility level.
     *
     * It is the field `uams-web/aether-people` defines (`PersonVisibility::FIELD`),
     * read here by name so this add-on does not require that one.
     */
    public const string VISIBILITY_FIELD = 'visibility_level';

    /**
     * The stored visibility level under which a person appears nowhere, references included.
     *
     * Only this exact value withholds: a missing or unknown value reads as Full,
     * as `PersonVisibility::fromStored()` reads it.
     */
    public const string WITHHELD = 'withheld';

    /**
     * Rows keyed by exact speaker string, loaded once per instance.
     *
     * @var array<string, array{disposition: string, person: string|null}>|null
     */
    private ?array $rows = null;

    /**
     * People entries keyed by slug, filled as they are looked up.
     *
     * @var array<string, Entry|null>
     */
    private array $peopleBySlug = [];

    /**
     * @param  string  $globalHandle  The global set holding the rows
     * @param  string  $site  The site whose values hold them
     */
    public function __construct(
        private readonly string $globalHandle,
        private readonly string $site
    ) {}

    /**
     * Resolve one speaker.
     *
     * @return array{status: string, person: string|null} `person` with an entry id, `none`, or `unresolved`
     */
    public function resolve(
        HealthTalkSpeaker $speaker
    ): array {
        $row = $this->filledRow($speaker->name)
            ?? ($speaker->guestName === null ? null : $this->filledRow($speaker->guestName));

        if ($row !== null && $row['disposition'] === self::NO_ENTRY) {
            return ['status' => self::NO_ENTRY, 'person' => null];
        }

        $person = $row === null || $row['person'] === null ? null : $this->person($row['person']);

        if (! $person instanceof Entry && $speaker->providerSlug !== null) {
            $person = $this->personBySlug($speaker->providerSlug);
        }

        if ($person instanceof Entry && $person->get(self::VISIBILITY_FIELD) === self::WITHHELD) {
            return ['status' => self::NO_ENTRY, 'person' => null];
        }

        $id = $person?->id();

        if (\is_string($id)) {
            return ['status' => self::PERSON, 'person' => $id];
        }

        return ['status' => 'unresolved', 'person' => null];
    }

    /**
     * Append an unmapped row for each speaker string that has no row yet.
     *
     * @param  list<string>  $names  Unresolved speaker strings
     * @return int How many rows were added
     */
    public function recordUnmapped(
        array $names
    ): int {
        $variables = $this->variables();

        if (! $variables instanceof Variables) {
            return 0;
        }

        $stored = $variables->get(self::FIELD);
        $rows = \is_array($stored) ? \array_values($stored) : [];
        $known = \array_map(strval(...), \array_keys($this->rows()));
        $added = 0;

        foreach ($names as $name) {
            if (\in_array($name, $known, true)) {
                continue;
            }

            $rows[] = [
                'id' => Str::random(8),
                'type' => self::SET,
                'enabled' => true,
                'speaker' => $name,
                'disposition' => self::UNMAPPED,
                'person' => null,
            ];
            $known[] = $name;
            $added++;
        }

        if ($added > 0) {
            $variables->set(self::FIELD, $rows);
            $variables->save();
            $this->rows = null;
        }

        return $added;
    }

    /**
     * Whether the global set holding the rows exists for the configured site.
     */
    public function exists(): bool
    {
        return $this->variables() instanceof Variables;
    }

    /**
     * Speaker strings whose row is still unmapped.
     *
     * @return list<string>
     */
    public function unmappedSpeakers(): array
    {
        $names = [];

        foreach ($this->rows() as $name => $row) {
            if ($row['disposition'] === self::UNMAPPED) {
                $names[] = (string) $name;
            }
        }

        return $names;
    }

    /**
     * The control-panel URL where the rows are edited, or null when the set is missing.
     */
    public function editUrl(): ?string
    {
        $variables = $this->variables();

        $url = $variables instanceof Variables ? $variables->editUrl() : null;

        return \is_string($url) ? $url : null;
    }

    /**
     * The row for exactly this text that says something: "no entry expected", or
     * a chosen person.
     *
     * @return array{disposition: string, person: string|null}|null
     */
    private function filledRow(
        string $text
    ): ?array {
        $row = $this->rows()[$text] ?? null;

        if ($row === null) {
            return null;
        }

        if ($row['disposition'] === self::NO_ENTRY) {
            return ['disposition' => self::NO_ENTRY, 'person' => null];
        }

        return $row['disposition'] === self::PERSON && $row['person'] !== null ? $row : null;
    }

    /**
     * The rows, keyed by exact speaker string.
     *
     * @return array<string, array{disposition: string, person: string|null}>
     */
    private function rows(): array
    {
        if ($this->rows !== null) {
            return $this->rows;
        }

        $stored = $this->variables()?->get(self::FIELD);
        $rows = [];

        foreach (\is_array($stored) ? $stored : [] as $row) {
            if (! \is_array($row)) {
                continue;
            }

            if (! \is_string($row['speaker'] ?? null)) {
                continue;
            }

            if (\trim($row['speaker']) === '') {
                continue;
            }

            $disposition = $row['disposition'] ?? null;
            $person = $row['person'] ?? null;

            if (\is_array($person)) {
                $person = $person[0] ?? null;
            }

            $rows[\trim($row['speaker'])] = [
                'disposition' => \in_array($disposition, [self::PERSON, self::NO_ENTRY], true) ? $disposition : self::UNMAPPED,
                'person' => \is_string($person) ? $person : null,
            ];
        }

        return $this->rows = $rows;
    }

    /**
     * The global set's values for the configured site, or null when the set does not exist.
     */
    private function variables(): ?Variables
    {
        $set = GlobalSet::findByHandle($this->globalHandle);

        if (! $set instanceof GlobalSetContract) {
            return null;
        }

        $variables = $set->in($this->site);

        // `in()` returns the site's values or null, so the check only narrows its untyped result for the analyser
        // @pest-mutate-ignore: InstanceOfToTrue
        return $variables instanceof Variables ? $variables : null;
    }

    /**
     * The mapped `people` entry, or null when it no longer exists or is in another collection.
     */
    private function person(
        string $id
    ): ?Entry {
        $entry = EntryFacade::find($id);

        return $entry instanceof Entry && $entry->collectionHandle() === self::peopleCollection() ? $entry : null;
    }

    /**
     * The `people` entry with this slug, or null.
     */
    private function personBySlug(
        string $slug
    ): ?Entry {
        if (\array_key_exists($slug, $this->peopleBySlug)) {
            return $this->peopleBySlug[$slug];
        }

        $query = EntryFacade::query();

        // Entries are stored in the Stache here, so the guard only narrows the type and its return never runs
        // @pest-mutate-ignore: InstanceOfToTrue, RemoveEarlyReturn
        if (! $query instanceof EntryQueryBuilder) {
            return $this->peopleBySlug[$slug] = null;
        }

        $query->where('collection', self::peopleCollection());
        $query->where('slug', $slug);

        $entry = $query->first();

        // `first()` on a Stache entry query returns an entry or null, so the check only narrows its untyped result for the analyser
        // @pest-mutate-ignore: InstanceOfToTrue
        return $this->peopleBySlug[$slug] = $entry instanceof Entry ? $entry : null;
    }

    /**
     * The handle of the `people` collection.
     *
     * It is read from `people.collection`, the key `uams-web/aether-people` sets
     * and the site's code reads, and falls back to `people` where that add-on is
     * not installed, so this add-on does not require it.
     */
    private static function peopleCollection(): string
    {
        $handle = config('people.collection');

        return \is_string($handle) && $handle !== '' ? $handle : self::DEFAULT_PEOPLE_COLLECTION;
    }
}
