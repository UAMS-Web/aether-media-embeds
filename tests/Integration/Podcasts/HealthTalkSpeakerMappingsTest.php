<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Assert;
use Statamic\Entries\Collection as StatamicCollection;
use Statamic\Entries\Entry as StatamicEntry;
use Statamic\Events\GlobalVariablesSaved;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Statamic\Facades\GlobalSet;
use Statamic\Globals\GlobalSet as StatamicGlobalSet;
use Statamic\Globals\Variables;
use UAMSWeb\Aether\MediaEmbeds\Podcasts\HealthTalk\HealthTalkSpeaker;
use UAMSWeb\Aether\MediaEmbeds\Podcasts\HealthTalk\HealthTalkSpeakerMappings;
use UAMSWeb\Aether\MediaEmbeds\Tests\Support\IsolatesStache;

uses(IsolatesStache::class);

/**
 * UAMS-Web/uams-statamic#921: pins `HealthTalkSpeakerMappings`, which resolves UAMS Health Talk speakers to `people`
 * entries (UAMS-Web/uams-statamic-archive#1803): the order a speaker resolves in, how the global set's rows are read
 * and cached, and the unmapped rows the sync appends for speakers nobody has mapped yet.
 *
 * @command  vendor/bin/pest tests/Integration/Podcasts/HealthTalkSpeakerMappingsTest.php
 */
const HEALTH_TALK_MAPPINGS_GLOBAL = 'podcast_speaker_mappings';

beforeEach(function (): void {
    foreach (['people', 'clinical_resources'] as $handle) {
        $collection = Collection::make($handle);
        Assert::assertInstanceOf(StatamicCollection::class, $collection);
        $collection->sites(['default']);
        $collection->save();
    }

    $set = GlobalSet::make(HEALTH_TALK_MAPPINGS_GLOBAL);
    Assert::assertInstanceOf(StatamicGlobalSet::class, $set);
    $set->title('Podcast Speaker Mappings');
    $set->sites(['default' => null]);
    $set->save();

    storeHealthTalkMappingRows([]);

    saveHealthTalkMappingEntry('people', 'person-a', 'a-person');
});

/**
 * A mappings instance over the test global set, for the default site unless another is named.
 */
function healthTalkMappings(string $site = 'default', string $global = HEALTH_TALK_MAPPINGS_GLOBAL): HealthTalkSpeakerMappings
{
    return new HealthTalkSpeakerMappings($global, $site);
}

/**
 * The mapping global's values for the default site.
 */
function healthTalkMappingValues(): Variables
{
    $set = GlobalSet::findByHandle(HEALTH_TALK_MAPPINGS_GLOBAL);
    Assert::assertInstanceOf(StatamicGlobalSet::class, $set);
    $variables = $set->in('default');
    Assert::assertInstanceOf(Variables::class, $variables);

    return $variables;
}

/**
 * Replace the stored rows with these, exactly as given.
 *
 * @param  array<array-key, mixed>  $rows
 */
function storeHealthTalkMappingRows(array $rows): void
{
    $set = GlobalSet::findByHandle(HEALTH_TALK_MAPPINGS_GLOBAL);
    Assert::assertInstanceOf(StatamicGlobalSet::class, $set);
    $variables = $set->in('default') ?? $set->makeLocalization('default');
    Assert::assertInstanceOf(Variables::class, $variables);
    $variables->data([HealthTalkSpeakerMappings::FIELD => $rows]);
    $variables->save();
}

/**
 * A stored row in the shape the control panel saves.
 *
 * @return array<string, mixed>
 */
function healthTalkMappingRow(mixed $speaker, mixed $disposition, mixed $person = null): array
{
    return [
        'id' => 'row'.substr(md5(serialize([$speaker, $disposition, $person])), 0, 5),
        'type' => HealthTalkSpeakerMappings::SET,
        'enabled' => true,
        'speaker' => $speaker,
        'disposition' => $disposition,
        'person' => $person,
    ];
}

function saveHealthTalkMappingEntry(string $collection, string $id, string $slug): StatamicEntry
{
    $entry = Entry::make();
    Assert::assertInstanceOf(StatamicEntry::class, $entry);
    $entry->collection($collection);
    $entry->locale('default');
    $entry->id($id);
    $entry->slug($slug);
    $entry->data(['title' => $slug]);
    $entry->saveQuietly();

    return $entry;
}

/**
 * The stored rows, as saved.
 *
 * @return array<array-key, mixed>
 */
function storedHealthTalkMappingRows(): array
{
    $rows = healthTalkMappingValues()->get(HealthTalkSpeakerMappings::FIELD);

    return is_array($rows) ? $rows : [];
}

/**
 * How many times the mapping global's values were saved while the callback ran.
 */
function healthTalkMappingSavesDuring(Closure $callback): int
{
    $saves = 0;
    Event::listen(GlobalVariablesSaved::class, function () use (&$saves): void {
        $saves++;
    });

    $callback();

    return $saves;
}

it('resolves a speaker mapped to no entry, before any provider link', function (): void {
    storeHealthTalkMappingRows([healthTalkMappingRow('A Person', HealthTalkSpeakerMappings::NO_ENTRY)]);

    expect(healthTalkMappings()->resolve(new HealthTalkSpeaker('A Person', 'a-person')))
        ->toBe(['status' => HealthTalkSpeakerMappings::NO_ENTRY, 'person' => null]);
});

it('resolves a speaker mapped to a person, read from the relationship list', function (): void {
    storeHealthTalkMappingRows([healthTalkMappingRow('A Person', HealthTalkSpeakerMappings::PERSON, ['person-a'])]);

    expect(healthTalkMappings()->resolve(new HealthTalkSpeaker('A Person', null)))
        ->toBe(['status' => HealthTalkSpeakerMappings::PERSON, 'person' => 'person-a']);
});

it('resolves a speaker by the provider slug the page links when no row maps it', function (): void {
    expect(healthTalkMappings()->resolve(new HealthTalkSpeaker('A Person', 'a-person')))
        ->toBe(['status' => HealthTalkSpeakerMappings::PERSON, 'person' => 'person-a']);
});

it('leaves a speaker unresolved with no row and no matching slug', function (?string $slug): void {
    expect(healthTalkMappings()->resolve(new HealthTalkSpeaker('A Person', $slug)))
        ->toBe(['status' => 'unresolved', 'person' => null]);
})->with([
    'no slug' => [null],
    'a slug no person has' => ['someone-else'],
]);

it('falls through to the slug when the mapped person is not a people entry', function (mixed $person): void {
    saveHealthTalkMappingEntry('clinical_resources', 'episode-1', 'episode-1');

    storeHealthTalkMappingRows([healthTalkMappingRow('A Person', HealthTalkSpeakerMappings::PERSON, $person)]);

    expect(healthTalkMappings()->resolve(new HealthTalkSpeaker('A Person', 'a-person')))
        ->toBe(['status' => HealthTalkSpeakerMappings::PERSON, 'person' => 'person-a'])
        ->and(healthTalkMappings()->resolve(new HealthTalkSpeaker('A Person', null)))
        ->toBe(['status' => 'unresolved', 'person' => null]);
})->with([
    'missing' => [['person-gone']],
    'in another collection' => [['episode-1']],
    'empty' => [['']],
    'not a string' => [[5]],
]);

it('resolves no slug to an entry of another collection', function (): void {
    saveHealthTalkMappingEntry('clinical_resources', 'episode-1', 'episode-slug');

    expect(healthTalkMappings()->resolve(new HealthTalkSpeaker('A Person', 'episode-slug')))
        ->toBe(['status' => 'unresolved', 'person' => null]);
});

it('looks a slug up once per instance', function (): void {
    $mappings = healthTalkMappings();

    expect($mappings->resolve(new HealthTalkSpeaker('A Person', 'a-person'))['person'])->toBe('person-a');

    $person = Entry::find('person-a');
    Assert::assertInstanceOf(StatamicEntry::class, $person);
    $person->delete();

    expect($mappings->resolve(new HealthTalkSpeaker('B Person', 'a-person'))['person'])->toBe('person-a')
        ->and(healthTalkMappings()->resolve(new HealthTalkSpeaker('B Person', 'a-person'))['person'])->toBeNull();
});

it('reads the rows once per instance', function (): void {
    $mappings = healthTalkMappings();

    expect($mappings->resolve(new HealthTalkSpeaker('A Person', null))['status'])->toBe('unresolved');

    storeHealthTalkMappingRows([healthTalkMappingRow('A Person', HealthTalkSpeakerMappings::NO_ENTRY)]);

    expect($mappings->resolve(new HealthTalkSpeaker('A Person', null))['status'])->toBe('unresolved')
        ->and(healthTalkMappings()->resolve(new HealthTalkSpeaker('A Person', null))['status'])->toBe(HealthTalkSpeakerMappings::NO_ENTRY);
});

it('skips a malformed row and reads the rows after it', function (mixed $row): void {
    storeHealthTalkMappingRows([$row, healthTalkMappingRow('A Person', HealthTalkSpeakerMappings::NO_ENTRY)]);

    expect(healthTalkMappings()->resolve(new HealthTalkSpeaker('A Person', null))['status'])->toBe(HealthTalkSpeakerMappings::NO_ENTRY)
        ->and(healthTalkMappings()->unmappedSpeakers())->toBe([]);
})->with([
    'not an array' => ['A Person'],
    'speaker not a string' => [healthTalkMappingRow(7, HealthTalkSpeakerMappings::UNMAPPED)],
    'speaker empty' => [healthTalkMappingRow('', HealthTalkSpeakerMappings::UNMAPPED)],
    'speaker only spaces' => [healthTalkMappingRow('   ', HealthTalkSpeakerMappings::UNMAPPED)],
]);

it('matches a row by its speaker trimmed', function (): void {
    storeHealthTalkMappingRows([healthTalkMappingRow('  A Person ', HealthTalkSpeakerMappings::NO_ENTRY)]);

    expect(healthTalkMappings()->resolve(new HealthTalkSpeaker('A Person', 'a-person'))['status'])->toBe(HealthTalkSpeakerMappings::NO_ENTRY);
});

it('reads a disposition it does not know, strictly, as unmapped', function (mixed $disposition): void {
    storeHealthTalkMappingRows([healthTalkMappingRow('A Person', $disposition, ['person-a'])]);

    expect(healthTalkMappings()->unmappedSpeakers())->toBe(['A Person'])
        ->and(healthTalkMappings()->resolve(new HealthTalkSpeaker('A Person', null))['status'])->toBe('unresolved');
})->with([
    'true' => [true],
    'missing' => [null],
    'unknown' => ['maybe'],
]);

it('lists the unmapped speakers as strings', function (): void {
    storeHealthTalkMappingRows([
        healthTalkMappingRow('2024', HealthTalkSpeakerMappings::UNMAPPED),
        healthTalkMappingRow('A Person', HealthTalkSpeakerMappings::NO_ENTRY),
        healthTalkMappingRow('B Person', HealthTalkSpeakerMappings::UNMAPPED),
    ]);

    expect(healthTalkMappings()->unmappedSpeakers())->toBe(['2024', 'B Person']);
});

it('appends one unmapped row for each new speaker and saves once', function (): void {
    $existing = healthTalkMappingRow('A Person', HealthTalkSpeakerMappings::NO_ENTRY);
    storeHealthTalkMappingRows([$existing]);
    $mappings = healthTalkMappings();
    $added = null;

    $saves = healthTalkMappingSavesDuring(function () use ($mappings, &$added): void {
        $added = $mappings->recordUnmapped(['A Person', 'B Person', 'B Person', 'C Person']);
    });

    $rows = storedHealthTalkMappingRows();
    $appended = [];

    foreach (array_slice($rows, 1) as $row) {
        Assert::assertIsArray($row);
        Assert::assertIsString($row['id']);
        $appended[] = [...$row, 'id' => strlen($row['id'])];
    }

    expect($added)->toBe(2)
        ->and($saves)->toBe(1)
        ->and(array_is_list($rows))->toBeTrue()
        ->and($rows[0])->toBe($existing)
        ->and($appended)->toBe([
            ['id' => 8, 'type' => HealthTalkSpeakerMappings::SET, 'enabled' => true, 'speaker' => 'B Person', 'disposition' => HealthTalkSpeakerMappings::UNMAPPED, 'person' => null],
            ['id' => 8, 'type' => HealthTalkSpeakerMappings::SET, 'enabled' => true, 'speaker' => 'C Person', 'disposition' => HealthTalkSpeakerMappings::UNMAPPED, 'person' => null],
        ])
        ->and($mappings->unmappedSpeakers())->toBe(['B Person', 'C Person']);
});

it('stores the rows as a list when they were saved with keys', function (): void {
    storeHealthTalkMappingRows(['first' => healthTalkMappingRow('A Person', HealthTalkSpeakerMappings::NO_ENTRY)]);

    healthTalkMappings()->recordUnmapped(['B Person']);

    expect(array_column(storedHealthTalkMappingRows(), 'speaker'))->toBe(['A Person', 'B Person'])
        ->and(array_is_list(storedHealthTalkMappingRows()))->toBeTrue();
});

it('adds no row and saves nothing when every speaker has a row', function (): void {
    storeHealthTalkMappingRows([
        healthTalkMappingRow('2024', HealthTalkSpeakerMappings::NO_ENTRY),
        healthTalkMappingRow('10', HealthTalkSpeakerMappings::NO_ENTRY),
    ]);
    $added = null;

    $saves = healthTalkMappingSavesDuring(function () use (&$added): void {
        $added = healthTalkMappings()->recordUnmapped(['2024', '2024']);
    });

    expect($added)->toBe(0)
        ->and($saves)->toBe(0)
        ->and(count(storedHealthTalkMappingRows()))->toBe(2);
});

it('compares speakers strictly, so a numeric spelling is a new speaker', function (): void {
    storeHealthTalkMappingRows([healthTalkMappingRow('10', HealthTalkSpeakerMappings::NO_ENTRY)]);

    expect(healthTalkMappings()->recordUnmapped(['1e1']))->toBe(1)
        ->and(array_column(storedHealthTalkMappingRows(), 'speaker'))->toBe(['10', '1e1']);
});

it('reports the set missing and changes nothing without it', function (string $site, string $global): void {
    $mappings = healthTalkMappings($site, $global);

    expect($mappings->exists())->toBeFalse()
        ->and($mappings->editUrl())->toBeNull()
        ->and($mappings->unmappedSpeakers())->toBe([])
        ->and($mappings->resolve(new HealthTalkSpeaker('A Person', null)))->toBe(['status' => 'unresolved', 'person' => null])
        ->and($mappings->recordUnmapped(['A Person']))->toBe(0);
})->with([
    'no such global' => ['default', 'no_such_global'],
    'a site the global is not on' => ['health', HEALTH_TALK_MAPPINGS_GLOBAL],
]);

it('gives the control-panel edit URL when the set exists', function (): void {
    $mappings = healthTalkMappings();

    expect($mappings->exists())->toBeTrue()
        ->and($mappings->editUrl())->toBe(healthTalkMappingValues()->editUrl())
        ->and($mappings->editUrl())->toContain(HEALTH_TALK_MAPPINGS_GLOBAL);
});

it('reads the people collection from people.collection, by slug and by mapping', function (): void {
    // People in a collection the host has configured under another handle
    $collection = Collection::make('staff');
    Assert::assertInstanceOf(StatamicCollection::class, $collection);
    $collection->sites(['default']);
    $collection->save();
    saveHealthTalkMappingEntry('staff', 'staff-a', 'a-staff-member');
    config()->set('people.collection', 'staff');

    storeHealthTalkMappingRows([healthTalkMappingRow('Mapped', HealthTalkSpeakerMappings::PERSON, ['staff-a'])]);

    // Expect a staff entry found by slug and accepted by a mapping, and a `people` entry by neither
    expect(healthTalkMappings()->resolve(new HealthTalkSpeaker('Linked', 'a-staff-member')))
        ->toBe(['status' => HealthTalkSpeakerMappings::PERSON, 'person' => 'staff-a'])
        ->and(healthTalkMappings()->resolve(new HealthTalkSpeaker('Mapped', null)))
        ->toBe(['status' => HealthTalkSpeakerMappings::PERSON, 'person' => 'staff-a'])
        ->and(healthTalkMappings()->resolve(new HealthTalkSpeaker('Other', 'a-person')))
        ->toBe(['status' => 'unresolved', 'person' => null]);
});

it('reads the people collection as people while people.collection is unusable', function (mixed $handle): void {
    // `uams-web/aether-people` is not installed here, so the key is set only by the dataset
    config()->set('people.collection', $handle);
    storeHealthTalkMappingRows([healthTalkMappingRow('Mapped', HealthTalkSpeakerMappings::PERSON, ['person-a'])]);

    // Expect a person found by slug, and a mapping to them accepted as a `people` entry
    expect(healthTalkMappings()->resolve(new HealthTalkSpeaker('A Person', 'a-person')))
        ->toBe(['status' => HealthTalkSpeakerMappings::PERSON, 'person' => 'person-a'])
        ->and(healthTalkMappings()->resolve(new HealthTalkSpeaker('Mapped', null)))
        ->toBe(['status' => HealthTalkSpeakerMappings::PERSON, 'person' => 'person-a']);
})->with([
    'unset' => [null],
    'empty' => [''],
    'not a string' => [['people']],
]);

/**
 * Store a visibility level, and a published status, on the `person-a` entry.
 */
function setHealthTalkMappingVisibility(mixed $level, bool $published = true): void
{
    $person = Entry::find('person-a');
    Assert::assertInstanceOf(StatamicEntry::class, $person);
    $person->set(HealthTalkSpeakerMappings::VISIBILITY_FIELD, $level);
    $person->published($published);
    $person->saveQuietly();
}

it('credits a person at each visibility level but Withheld, by row and by slug', function (mixed $level): void {
    setHealthTalkMappingVisibility($level);
    storeHealthTalkMappingRows([healthTalkMappingRow('Mapped', HealthTalkSpeakerMappings::PERSON, ['person-a'])]);

    $credited = ['status' => HealthTalkSpeakerMappings::PERSON, 'person' => 'person-a'];

    expect(healthTalkMappings()->resolve(new HealthTalkSpeaker('Mapped', null)))->toBe($credited)
        ->and(healthTalkMappings()->resolve(new HealthTalkSpeaker('Linked', 'a-person')))->toBe($credited);
})->with([
    '1 Full' => ['full'],
    '2 Listed' => ['listed'],
    '3 References only' => ['references'],
    'no level stored' => [null],
    'a level it does not know' => ['hidden'],
    'not a string' => [['withheld']],
]);

it('names no Withheld person, by row or by slug, published or draft', function (bool $published): void {
    setHealthTalkMappingVisibility(HealthTalkSpeakerMappings::WITHHELD, $published);
    storeHealthTalkMappingRows([healthTalkMappingRow('Mapped', HealthTalkSpeakerMappings::PERSON, ['person-a'])]);

    $uncredited = ['status' => HealthTalkSpeakerMappings::NO_ENTRY, 'person' => null];

    expect(healthTalkMappings()->resolve(new HealthTalkSpeaker('Mapped', null)))->toBe($uncredited)
        ->and(healthTalkMappings()->resolve(new HealthTalkSpeaker('Linked', 'a-person')))->toBe($uncredited);
})->with([
    'published' => [true],
    'draft' => [false],
]);

it('credits a draft person below Withheld as before, by entry id', function (): void {
    setHealthTalkMappingVisibility('listed', published: false);
    storeHealthTalkMappingRows([healthTalkMappingRow('Mapped', HealthTalkSpeakerMappings::PERSON, ['person-a'])]);

    expect(healthTalkMappings()->resolve(new HealthTalkSpeaker('Mapped', null)))
        ->toBe(['status' => HealthTalkSpeakerMappings::PERSON, 'person' => 'person-a']);
});

it('names nobody for a row mapped to a Withheld person, even when the page links someone else', function (): void {
    setHealthTalkMappingVisibility(HealthTalkSpeakerMappings::WITHHELD);
    saveHealthTalkMappingEntry('people', 'person-b', 'b-person');
    storeHealthTalkMappingRows([healthTalkMappingRow('Mapped', HealthTalkSpeakerMappings::PERSON, ['person-a'])]);

    expect(healthTalkMappings()->resolve(new HealthTalkSpeaker('Mapped', 'b-person')))
        ->toBe(['status' => HealthTalkSpeakerMappings::NO_ENTRY, 'person' => null]);
});

it('leaves a speaker unresolved when the person its slug finds carries no string id', function (): void {
    $person = Entry::make();
    Assert::assertInstanceOf(StatamicEntry::class, $person);
    $person->collection('people');
    $person->locale('default');
    $person->id(7);
    $person->slug('numbered-person');
    $person->data(['title' => 'Numbered']);
    $person->saveQuietly();

    expect(healthTalkMappings()->resolve(new HealthTalkSpeaker('Numbered', 'numbered-person')))
        ->toBe(['status' => 'unresolved', 'person' => null]);
});

/**
 * How a speaker of this name resolves, with no profile link on the page.
 *
 * @return array{status: string, person: string|null}
 */
function healthTalkByName(string $name, ?string $slug = null): array
{
    return healthTalkMappings()->resolve(new HealthTalkSpeaker($name, $slug));
}

/**
 * The resolution for the first test person.
 *
 * @return array{status: string, person: string}
 */
function healthTalkPersonA(): array
{
    return ['status' => HealthTalkSpeakerMappings::PERSON, 'person' => 'person-a'];
}

it('resolves the feed name from a Last, First row, whatever its credentials', function (string $row, string $feed): void {
    storeHealthTalkMappingRows([healthTalkMappingRow($row, HealthTalkSpeakerMappings::PERSON, ['person-a'])]);

    expect(healthTalkByName($feed))->toBe(healthTalkPersonA());
})->with([
    'a middle name' => ['Quill, Q. Harper', 'Q. Harper Quill, MD'],
    'other credentials' => ['Quill, Q. Harper', 'Q. Harper Quill, Ph.D., FACE'],
    'no credentials' => ['Quill, Q. Harper', 'Q. Harper Quill'],
    'letter case' => ['QUILL, q. harper', 'Q. Harper Quill, MD'],
    'extra spaces' => ['Quill,   Q.  Harper ', '  Q. Harper   Quill , MD'],
    'no period after the initial' => ['Quill, Q Harper', 'Q. Harper Quill, MD'],
    'initials run together' => ['Quill, Q.R.', 'Q. R. Quill, MD'],
    'curly quotation marks' => ['Quill, Mary “Moll”', "Mary 'Moll' Quill, MD"],
    'curly single quotation marks' => ['Quill, Mary ‘Moll’', 'Mary "Moll" Quill, MD'],
    'a suffix read only before the credentials' => ['Quill, Harper', 'Harper Quill, MD, Jr.'],
    'a curly apostrophe' => ['O’Quill, Harper', "Harper O'Quill, MD"],
    'a two-word last name' => ['Van Quill, Harper', 'Harper Van Quill, MD'],
    'two given names before the last' => ['Quill, Harper Lee', 'Harper Lee Quill, MD'],
    'a suffix after the given name' => ['Quill, Harper Jr.', 'Harper Quill Jr., MD'],
    'a suffix after a second comma' => ['Quill, Harper, III', 'Harper Quill III, MD'],
    'a suffix after the last name' => ['Quill Jr., Harper', 'Harper Quill, Jr., MD'],
    'a suffix and no credentials' => ['Quill, Harper Sr.', 'Harper Quill, Sr.'],
    'a suffix with no space after the comma' => ['Quill, Harper Jr.', 'Harper Quill,Jr.,MD'],
]);

it('does not match a different name through a Last, First row', function (string $row, string $feed): void {
    storeHealthTalkMappingRows([healthTalkMappingRow($row, HealthTalkSpeakerMappings::PERSON, ['person-a'])]);

    expect(healthTalkByName($feed))->toBe(['status' => 'unresolved', 'person' => null]);
})->with([
    'another first name' => ['Quill, Harper', 'Harold Quill, MD'],
    'another middle name' => ['Quill, Harper Lee', 'Harper Ray Quill, MD'],
    'a middle name the feed lacks' => ['Quill, Harper Lee', 'Harper Quill, MD'],
    'an initial the row lacks' => ['Quill, Harper', 'Harper L. Quill, MD'],
    'an initial for a full name' => ['Quill, Harper', 'H. Quill, MD'],
    'a suffix the row lacks' => ['Quill, Harper', 'Harper Quill Jr., MD'],
    'a last name alone' => ['Quill, Harper', 'Quill, MD'],
    'two names run together' => ['Quill, Harper Lee', 'HarperLee Quill, MD'],
    'a row in the feed order' => ['Harper Quill, PhD', 'Harper Quill, MD'],
    'a row with a second comma and no suffix' => ['Quill, Harper, Lee', 'Harper Quill Lee'],
    'a row with no given name' => ['Quill,', 'Quill'],
    'a row with no last name' => [', Harper', 'Harper'],
    'a row with only a suffix for a given name' => ['Quill, Jr.', 'Quill Jr.'],
]);

it('lets a filled-in exact row win over a Last, First row', function (string $disposition, mixed $person, array $expected): void {
    saveHealthTalkMappingEntry('people', 'person-b', 'b-person');
    storeHealthTalkMappingRows([
        healthTalkMappingRow('Harper Quill, MD', $disposition, $person),
        healthTalkMappingRow('Quill, Harper', HealthTalkSpeakerMappings::PERSON, ['person-a']),
    ]);

    expect(healthTalkByName('Harper Quill, MD'))->toBe($expected);
})->with([
    'mapped' => [HealthTalkSpeakerMappings::PERSON, ['person-b'], ['status' => HealthTalkSpeakerMappings::PERSON, 'person' => 'person-b']],
    'no entry expected' => [HealthTalkSpeakerMappings::NO_ENTRY, null, ['status' => HealthTalkSpeakerMappings::NO_ENTRY, 'person' => null]],
    'mapped to a person since removed' => [HealthTalkSpeakerMappings::PERSON, ['person-gone'], ['status' => 'unresolved', 'person' => null]],
    'not yet mapped' => [HealthTalkSpeakerMappings::UNMAPPED, null, ['status' => HealthTalkSpeakerMappings::PERSON, 'person' => 'person-a']],
    'no person chosen' => [HealthTalkSpeakerMappings::PERSON, null, ['status' => HealthTalkSpeakerMappings::PERSON, 'person' => 'person-a']],
]);

it('takes a Last, First row ahead of the profile link', function (): void {
    saveHealthTalkMappingEntry('people', 'person-b', 'b-person');
    storeHealthTalkMappingRows([healthTalkMappingRow('Quill, Harper', HealthTalkSpeakerMappings::PERSON, ['person-a'])]);

    expect(healthTalkByName('Harper Quill, MD', 'b-person'))->toBe(healthTalkPersonA());
});

it('resolves nobody when Last, First rows that match point to different people', function (string $disposition, mixed $person): void {
    saveHealthTalkMappingEntry('people', 'person-b', 'b-person');
    storeHealthTalkMappingRows([
        healthTalkMappingRow('Quill, Harper', HealthTalkSpeakerMappings::PERSON, ['person-a']),
        healthTalkMappingRow('QUILL, Harper', $disposition, $person),
    ]);

    expect(healthTalkByName('Harper Quill, MD', 'b-person'))->toBe(['status' => 'unresolved', 'person' => null]);
})->with([
    'another person' => [HealthTalkSpeakerMappings::PERSON, ['person-b']],
    'no entry expected' => [HealthTalkSpeakerMappings::NO_ENTRY, null],
]);

it('resolves when the Last, First rows that match agree, or point to nobody', function (string $disposition, mixed $person): void {
    storeHealthTalkMappingRows([
        healthTalkMappingRow('QUILL, Harper', $disposition, $person),
        healthTalkMappingRow('Quill, Harper', HealthTalkSpeakerMappings::PERSON, ['person-a']),
    ]);

    expect(healthTalkByName('Harper Quill, MD'))->toBe(healthTalkPersonA());
})->with([
    'the same person' => [HealthTalkSpeakerMappings::PERSON, ['person-a']],
    'not yet mapped' => [HealthTalkSpeakerMappings::UNMAPPED, null],
    'a person since removed' => [HealthTalkSpeakerMappings::PERSON, ['person-gone']],
    'no person chosen' => [HealthTalkSpeakerMappings::PERSON, null],
]);

it('treats no entry expected and Withheld the same through a Last, First row', function (): void {
    $uncredited = ['status' => HealthTalkSpeakerMappings::NO_ENTRY, 'person' => null];
    storeHealthTalkMappingRows([healthTalkMappingRow('Quill, Harper', HealthTalkSpeakerMappings::NO_ENTRY)]);

    expect(healthTalkByName('Harper Quill, MD', 'a-person'))->toBe($uncredited);

    setHealthTalkMappingVisibility(HealthTalkSpeakerMappings::WITHHELD);
    storeHealthTalkMappingRows([healthTalkMappingRow('Quill, Harper', HealthTalkSpeakerMappings::PERSON, ['person-a'])]);

    expect(healthTalkByName('Harper Quill, MD'))->toBe($uncredited);
});

it('lists no row as awaiting mapping when a Last, First row resolves it, and adds none', function (): void {
    storeHealthTalkMappingRows([
        healthTalkMappingRow('Harper Quill, MD', HealthTalkSpeakerMappings::UNMAPPED),
        healthTalkMappingRow('Quill, Harper', HealthTalkSpeakerMappings::PERSON, ['person-a']),
        healthTalkMappingRow('Someone Else, MD', HealthTalkSpeakerMappings::UNMAPPED),
    ]);

    expect(healthTalkMappings()->unmappedSpeakers())->toBe(['Someone Else, MD']);
});

it('reads past rows that cannot match on the way to the one that does', function (): void {
    storeHealthTalkMappingRows([
        healthTalkMappingRow('7', HealthTalkSpeakerMappings::PERSON, ['person-a']),
        healthTalkMappingRow('Someone Else', HealthTalkSpeakerMappings::PERSON, ['person-a']),
        healthTalkMappingRow('Quill, Harper', HealthTalkSpeakerMappings::PERSON, ['person-a']),
    ]);

    expect(healthTalkByName('Harper Quill, MD'))->toBe(healthTalkPersonA());
});

it('resolves nobody when a no entry row comes before a person row for one name', function (): void {
    storeHealthTalkMappingRows([
        healthTalkMappingRow('QUILL, Harper', HealthTalkSpeakerMappings::NO_ENTRY),
        healthTalkMappingRow('Quill, Harper', HealthTalkSpeakerMappings::PERSON, ['person-a']),
    ]);

    expect(healthTalkByName('Harper Quill, MD'))->toBe(['status' => 'unresolved', 'person' => null]);
});
