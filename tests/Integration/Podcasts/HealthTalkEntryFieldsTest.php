<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Assert;
use Statamic\Entries\Collection as StatamicCollection;
use Statamic\Entries\Entry as StatamicEntry;
use Statamic\Facades\Blueprint;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use UAMSWeb\Aether\MediaEmbeds\Podcasts\HealthTalk\HealthTalkEntryFields;
use UAMSWeb\Aether\MediaEmbeds\Podcasts\HealthTalk\HealthTalkFeedItem;
use UAMSWeb\Aether\MediaEmbeds\Podcasts\HealthTalk\HealthTalkItemPage;
use UAMSWeb\Aether\MediaEmbeds\Podcasts\HealthTalk\HealthTalkSourceException;
use UAMSWeb\Aether\MediaEmbeds\Podcasts\HealthTalk\HealthTalkSpeaker;
use UAMSWeb\Aether\MediaEmbeds\Tests\Support\IsolatesStache;

uses(IsolatesStache::class);

/**
 * UAMS-Web/uams-statamic-archive#1803: the feed-owned field builder, called directly against the
 * `clinical_resources/audio` blueprint (a trimmed fixture copy), so each conversion rule is pinned by an
 * input shaped for it rather than inferred from a whole sync run.
 *
 * Mutation: the UAMS-Web/uams-statamic#1367 record measured 210 mutants without --covered-only and 25 survivors.
 * UAMS-Web/uams-statamic#918 killed each with the tests after `healthTalkFieldsPrivate()` below. The guards on
 * converter output the converter never produces are reached through that helper.
 *
 * @command vendor/bin/pest tests/Integration/Podcasts/HealthTalkEntryFieldsTest.php
 */
const HEALTH_TALK_AUDIO_URL = 'https://support.vendor.example.test/download/1/x/uams007.mp3';

beforeEach(function (): void {
    // The trimmed audio blueprint, on a `clinical_resources` collection of this test's own
    File::ensureDirectoryExists(Blueprint::directory().'/collections/clinical_resources');
    File::copy(__DIR__.'/../../Fixtures/HealthTalk/blueprints/audio.yaml', Blueprint::directory().'/collections/clinical_resources/audio.yaml');

    $collection = Collection::make('clinical_resources');
    Assert::assertInstanceOf(StatamicCollection::class, $collection);
    $collection->save();
});

function healthTalkFields(): HealthTalkEntryFields
{
    return HealthTalkEntryFields::for('clinical_resources', 'audio');
}

/**
 * An in-memory entry carrying this data.
 *
 * @param  array<string, mixed>  $data
 */
function healthTalkFieldsEntry(array $data): StatamicEntry
{
    $entry = Entry::make();
    Assert::assertInstanceOf(StatamicEntry::class, $entry);
    $entry->collection('clinical_resources');
    $entry->data($data);

    return $entry;
}

function healthTalkFieldsItem(?string $audioUrl): HealthTalkFeedItem
{
    return new HealthTalkFeedItem('1', 'T', null, '', null, 7, $audioUrl);
}

it('reads stored speakers as name and slug pairs, skipping empty names and treating an empty slug as none', function (): void {
    $speakers = healthTalkFields()->storedSpeakers(healthTalkFieldsEntry([
        'source_speaker_names' => ['First', '', 'Second', 'Third'],
        // Keys as a list field could hold them after an edit: not starting at zero
        'source_speaker_slugs' => [5 => 'first-slug', 6 => '', 7 => '', 8 => 'third-slug'],
    ]));

    expect(array_map(static fn (HealthTalkSpeaker $speaker): array => [$speaker->name, $speaker->providerSlug], $speakers))
        ->toBe([['First', 'first-slug'], ['Second', null], ['Third', 'third-slug']]);
});

it('sets only the first feed audio row, leaving the rows before and after it alone', function (): void {
    $rows = healthTalkFields()->segments([
        'not a row',
        ['id' => 'a', 'type' => 'youtube', 'video_id' => 'v'],
        ['id' => 'b', 'type' => 'remote_audio', 'url' => 'https://support.vendor.example.test/old.mp3'],
        ['id' => 'c', 'type' => 'remote_audio', 'url' => 'https://support.vendor.example.test/second.mp3'],
    ], healthTalkFieldsItem(HEALTH_TALK_AUDIO_URL));

    expect($rows)->toBe([
        ['id' => 'a', 'type' => 'youtube', 'video_id' => 'v'],
        ['id' => 'b', 'type' => 'remote_audio', 'url' => HEALTH_TALK_AUDIO_URL],
        ['id' => 'c', 'type' => 'remote_audio', 'url' => 'https://support.vendor.example.test/second.mp3'],
    ]);
});

it('adds the feed audio row first when there is none, and removes it when the feed has no audio', function (): void {
    $added = healthTalkFields()->segments([['id' => 'a', 'type' => 'youtube']], healthTalkFieldsItem(HEALTH_TALK_AUDIO_URL));
    expect(array_column($added, 'type'))->toBe(['remote_audio', 'youtube'])
        ->and($added[0]['url'] ?? null)->toBe(HEALTH_TALK_AUDIO_URL);

    $removed = healthTalkFields()->segments([['id' => 'a', 'type' => 'youtube'], ['id' => 'b', 'type' => 'remote_audio', 'url' => 'x']], healthTalkFieldsItem(null));
    expect($removed)->toBe([['id' => 'a', 'type' => 'youtube']]);
});

it('reads the stored audio URL from the feed row only', function (): void {
    $entry = healthTalkFieldsEntry(['segments' => [
        'not a row',
        ['type' => 'youtube', 'url' => 'https://www.youtube.com/watch?v=x'],
        ['type' => 'remote_audio', 'url' => HEALTH_TALK_AUDIO_URL],
    ]]);

    expect(healthTalkFields()->storedAudioUrl($entry))->toBe(HEALTH_TALK_AUDIO_URL)
        ->and(healthTalkFields()->storedAudioUrl(healthTalkFieldsEntry(['segments' => [['type' => 'youtube']]])))->toBeNull();
});

it('keeps what follows a dropped image', function (): void {
    expect(healthTalkFields()->prosemirror('show_notes', '<p>Before<img src="https://x.test/a.png">After</p>'))
        ->toBe([['type' => 'paragraph', 'attrs' => ['textAlign' => 'left'], 'content' => [['type' => 'text', 'text' => 'Before'], ['type' => 'text', 'text' => 'After']]]]);
});

it('raises an h1 to h2 and keeps the other heading levels and attributes', function (string $html, int $level): void {
    expect(healthTalkFields()->prosemirror('show_notes', $html))
        ->toBe([['type' => 'heading', 'attrs' => ['level' => $level, 'textAlign' => 'left'], 'content' => [['type' => 'text', 'text' => 'H']]]]);
})->with([
    'h1' => ['<h1>H</h1>', 2],
    'h3' => ['<h3>H</h3>', 3],
    'h6' => ['<h6>H</h6>', 6],
]);

it('keeps an allowed mark beside a link that loses its mark, in either order', function (string $html): void {
    $nodes = healthTalkFields()->prosemirror('show_notes', $html);

    expect(json_encode($nodes))->toContain('"bold"')->not->toContain('tel:');
})->with([
    'link outside' => ['<p><a href="tel:5015550100"><strong>Call</strong></a></p>'],
    'link inside' => ['<p><strong><a href="tel:5015550100">Call</a></strong></p>'],
    'unknown mark first' => ['<p><u><strong>Call</strong></u></p>'],
]);

it('wraps text left at the top of a transcript into a paragraph', function (): void {
    expect(healthTalkFields()->prosemirror('episode_transcript', '<h2>Heading</h2>'))
        ->toBe([['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Heading']]]]);
});

it('stores nothing for HTML with no text, and for a field it does not convert', function (): void {
    expect(healthTalkFields()->prosemirror('show_notes', '<p> <img src="https://x.test/a.png"> </p>'))->toBeNull()
        ->and(healthTalkFields()->prosemirror('title', '<p>Text</p>'))->toBeNull();
});

it('refuses a destination whose collection or blueprint does not exist', function (string $collection, string $blueprint): void {
    expect(fn (): HealthTalkEntryFields => HealthTalkEntryFields::for($collection, $blueprint))->toThrow(HealthTalkSourceException::class, "{$collection}/{$blueprint}");
})->with([
    'no collection' => ['no_such_collection', 'audio'],
    'no blueprint' => ['clinical_resources', 'no_such_blueprint'],
]);

it('pairs a stored name with its slug by position, whatever keys the names list carries', function (): void {
    $speakers = healthTalkFields()->storedSpeakers(healthTalkFieldsEntry([
        'source_speaker_names' => [2 => 'First', 3 => 'Second'],
        'source_speaker_slugs' => ['first-slug', 'second-slug'],
    ]));

    expect(array_map(static fn (HealthTalkSpeaker $speaker): ?string => $speaker->providerSlug, $speakers))->toBe(['first-slug', 'second-slug']);
});

it('keeps the rows after a feed audio row it removes', function (): void {
    expect(healthTalkFields()->segments([
        ['id' => 'b', 'type' => 'remote_audio', 'url' => 'x'],
        ['id' => 'a', 'type' => 'youtube'],
    ], healthTalkFieldsItem(null)))->toBe([['id' => 'a', 'type' => 'youtube']]);
});

it('adds a complete, enabled feed audio row', function (): void {
    $row = healthTalkFields()->segments([], healthTalkFieldsItem(HEALTH_TALK_AUDIO_URL))[0] ?? [];

    expect(array_keys($row))->toBe(['id', 'type', 'enabled', 'url'])
        ->and(is_string($row['id']) ? strlen($row['id']) : 0)->toBe(8)
        ->and($row['type'])->toBe('remote_audio')
        ->and($row['enabled'])->toBeTrue();
});

it('keeps the nodes after one it unwraps', function (): void {
    expect(healthTalkFields()->prosemirror('episode_transcript', '<p>One</p><h2>Two</h2><p>Three</p>'))->toBe([
        ['type' => 'paragraph', 'attrs' => ['textAlign' => 'left'], 'content' => [['type' => 'text', 'text' => 'One']]],
        // The unwrapped heading's text, wrapped in a new paragraph
        ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Two']]],
        ['type' => 'paragraph', 'attrs' => ['textAlign' => 'left'], 'content' => [['type' => 'text', 'text' => 'Three']]],
    ]);
});

it('keeps an allowed mark and a safe link exactly', function (string $href): void {
    expect(healthTalkFields()->prosemirror('show_notes', '<p><strong>B</strong> <a href="'.$href.'">L</a></p>'))->toBe([[
        'type' => 'paragraph',
        'attrs' => ['textAlign' => 'left'],
        'content' => [
            ['type' => 'text', 'text' => 'B', 'marks' => [['type' => 'bold']]],
            ['type' => 'text', 'text' => ' '],
            ['type' => 'text', 'text' => 'L', 'marks' => [['type' => 'link', 'attrs' => ['href' => $href]]]],
        ],
    ]]);
})->with([
    'https' => ['https://uamshealth.com/'],
    'upper-case scheme' => ['HTTPS://uamshealth.com/'],
    'mailto' => ['mailto:a@example.test'],
    'padded' => ['  https://uamshealth.com/'],
]);

it('drops a mark the field cannot edit', function (): void {
    expect(healthTalkFields()->prosemirror('episode_transcript', '<p><s>Struck</s> <a href="https://uamshealth.com/">Linked</a></p>'))->toBe([
        ['type' => 'paragraph', 'attrs' => ['textAlign' => 'left'], 'content' => [['type' => 'text', 'text' => 'Struck'], ['type' => 'text', 'text' => ' '], ['type' => 'text', 'text' => 'Linked']]],
    ]);
});

/**
 * Call one of the builder's private steps directly, for guards on converter output the
 * converter itself never produces.
 */
function healthTalkFieldsPrivate(string $method, mixed ...$arguments): mixed
{
    return new ReflectionMethod(HealthTalkEntryFields::class, $method)->invoke(healthTalkFields(), ...$arguments);
}

it('gives a speaker with no provider an empty slug in the stored list', function (): void {
    $fields = healthTalkFields()->feedOwned(
        healthTalkFieldsItem(null),
        new HealthTalkItemPage([new HealthTalkSpeaker('First', 'first-slug'), new HealthTalkSpeaker('Second', null)], null)
    );

    expect($fields['source_speaker_names'])->toBe(['First', 'Second'])
        ->and($fields['source_speaker_slugs'])->toBe(['first-slug', '']);
});

it('keeps reading stored speakers after a name that is not text', function (): void {
    $speakers = healthTalkFields()->storedSpeakers(healthTalkFieldsEntry([
        'source_speaker_names' => [5, 'Second'],
        'source_speaker_slugs' => ['five-slug', 'second-slug'],
    ]));

    expect(array_map(static fn (HealthTalkSpeaker $speaker): array => [$speaker->name, $speaker->providerSlug], $speakers))
        ->toBe([['Second', 'second-slug']]);
});

it('keeps the line breaks, lists, list items and rules show notes can edit', function (): void {
    expect(healthTalkFields()->prosemirror('show_notes', '<p>A<br>B</p><ul><li>One</li></ul><ol><li>Two</li></ol><hr>'))->toBe([
        ['type' => 'paragraph', 'attrs' => ['textAlign' => 'left'], 'content' => [['type' => 'text', 'text' => 'A'], ['type' => 'hardBreak'], ['type' => 'text', 'text' => 'B']]],
        ['type' => 'bulletList', 'content' => [['type' => 'listItem', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'One']]]]]]],
        ['type' => 'orderedList', 'content' => [['type' => 'listItem', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Two']]]]]]],
        ['type' => 'horizontalRule'],
    ]);
});

it('keeps each mark show notes can edit', function (): void {
    expect(healthTalkFields()->prosemirror('show_notes', '<p><em>i</em><s>s</s><sup>p</sup><sub>b</sub><code>c</code></p>'))->toBe([
        ['type' => 'paragraph', 'attrs' => ['textAlign' => 'left'], 'content' => [
            ['type' => 'text', 'text' => 'i', 'marks' => [['type' => 'italic']]],
            ['type' => 'text', 'text' => 's', 'marks' => [['type' => 'strike']]],
            ['type' => 'text', 'text' => 'p', 'marks' => [['type' => 'superscript']]],
            ['type' => 'text', 'text' => 'b', 'marks' => [['type' => 'subscript']]],
            ['type' => 'text', 'text' => 'c', 'marks' => [['type' => 'code']]],
        ]],
    ]);
});

it('keeps each mark a transcript can edit', function (): void {
    expect(healthTalkFields()->prosemirror('episode_transcript', '<p><strong>b</strong><em>i</em><sup>p</sup><sub>s</sub></p>'))->toBe([
        ['type' => 'paragraph', 'attrs' => ['textAlign' => 'left'], 'content' => [
            ['type' => 'text', 'text' => 'b', 'marks' => [['type' => 'bold']]],
            ['type' => 'text', 'text' => 'i', 'marks' => [['type' => 'italic']]],
            ['type' => 'text', 'text' => 'p', 'marks' => [['type' => 'superscript']]],
            ['type' => 'text', 'text' => 's', 'marks' => [['type' => 'subscript']]],
        ]],
    ]);
});

it('keeps an http link', function (): void {
    expect(healthTalkFields()->prosemirror('show_notes', '<p><a href="http://uamshealth.com/">L</a></p>'))->toBe([
        ['type' => 'paragraph', 'attrs' => ['textAlign' => 'left'], 'content' => [['type' => 'text', 'text' => 'L', 'marks' => [['type' => 'link', 'attrs' => ['href' => 'http://uamshealth.com/']]]]]],
    ]);
});

it('keeps a line break inline with the text of a node it unwraps', function (): void {
    expect(healthTalkFields()->prosemirror('episode_transcript', '<h2>A<br>B</h2>'))->toBe([
        ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'A'], ['type' => 'hardBreak'], ['type' => 'text', 'text' => 'B']]],
    ]);
});

it('wraps text a list item is left holding into a paragraph', function (): void {
    expect(healthTalkFieldsPrivate('allowedNodes', [
        ['type' => 'bulletList', 'content' => [['type' => 'listItem', 'content' => [['type' => 'text', 'text' => 'X']]]]],
    ], ['nodes' => ['bulletList', 'listItem', 'text'], 'marks' => []]))->toBe([
        ['type' => 'bulletList', 'content' => [['type' => 'listItem', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'X']]]]]]],
    ]);
});

it('skips a node that is not an array, has no type, or is empty text, and keeps the nodes after it', function (): void {
    expect(healthTalkFieldsPrivate('allowedNodes', [
        'not a node',
        ['content' => [['type' => 'text', 'text' => 'untyped']]],
        ['type' => 'text', 'text' => ''],
        ['type' => 'text', 'text' => 'Kept'],
    ], ['nodes' => ['text'], 'marks' => []]))->toBe([['type' => 'text', 'text' => 'Kept']]);
});

it('skips a mark that is not an array, and a link with no usable href, and keeps the marks after them', function (): void {
    expect(healthTalkFieldsPrivate('allowedMarks', [
        'not a mark',
        ['type' => 'link'],
        ['type' => 'link', 'attrs' => ['href' => 5]],
        ['type' => 'bold'],
    ], ['bold', 'link']))->toBe([['type' => 'bold']]);
});

it('treats a link target that is not text as unsafe', function (mixed $href): void {
    expect(healthTalkFieldsPrivate('isSafeHref', $href))->toBeFalse();
})->with([
    'null' => [null],
    'integer' => [5],
    'array' => [['https://uamshealth.com/']],
]);

it('builds every feed-owned field, and nothing else', function (): void {
    $fields = healthTalkFields()->feedOwned(
        new HealthTalkFeedItem('1', 'Episode title', null, '<p>Notes</p>', '00:21:14', 7, HEALTH_TALK_AUDIO_URL),
        new HealthTalkItemPage([new HealthTalkSpeaker('First', 'first-slug')], '<p>Said</p>')
    );

    expect($fields)->toBe([
        'title' => 'Episode title',
        'show_notes' => [['type' => 'paragraph', 'attrs' => ['textAlign' => 'left'], 'content' => [['type' => 'text', 'text' => 'Notes']]]],
        'episode_duration' => '00:21:14',
        'episode_number' => 7,
        'episode_transcript' => [['type' => 'paragraph', 'attrs' => ['textAlign' => 'left'], 'content' => [['type' => 'text', 'text' => 'Said']]]],
        'source_speaker_names' => ['First'],
        'source_speaker_slugs' => ['first-slug'],
    ]);
});

it('stores no transcript when the item page has none', function (): void {
    expect(healthTalkFields()->feedOwned(healthTalkFieldsItem(null), new HealthTalkItemPage([], null))['episode_transcript'])->toBeNull();
});
