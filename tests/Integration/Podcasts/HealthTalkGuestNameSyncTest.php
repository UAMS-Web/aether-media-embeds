<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use UAMSWeb\Aether\MediaEmbeds\Podcasts\HealthTalk\HealthTalkEntryFields;
use UAMSWeb\Aether\MediaEmbeds\Podcasts\HealthTalk\HealthTalkSpeaker;
use UAMSWeb\Aether\MediaEmbeds\Podcasts\HealthTalk\HealthTalkSpeakerMappings;
use UAMSWeb\Aether\MediaEmbeds\Tests\Support\IsolatesStache;

require_once __DIR__.'/../../Support/HealthTalkSyncHarness.php';

uses(IsolatesStache::class);

/**
 * UAMS-Web/aether-media-embeds#70: a mapping row matches a speaker by the
 * spelling on the episode page or the one in the player's guest list.
 *
 * @command vendor/bin/pest tests/Integration/Podcasts/HealthTalkGuestNameSyncTest.php
 */
beforeEach(function (): void {
    healthTalkSyncSetUp();
});

/**
 * An item page naming these speakers, with no provider link.
 */
function healthTalkGuestPage(string $heading): string
{
    return '<html><body><span class="featured_speaker">Speaker</span><h6>'.$heading.'</h6>'
        .'<div class="transcriptbox"><p>Text.</p></div></body></html>';
}

/**
 * Serve episode 69402 with these speakers and this JSON body.
 */
function serveHealthTalkGuests(string $heading, ?string $json): void
{
    fakeHealthTalk(
        healthTalkFeed(['69402']),
        pages: ['69402' => healthTalkGuestPage($heading)],
        json: $json === null ? [] : ['69402' => $json]
    );
}

/**
 * Store mapping rows as speaker, disposition and person triples.
 *
 * @param  list<array{string, string, string|null}>  $rows
 */
function storeHealthTalkDispositions(array $rows): void
{
    $variables = healthTalkMappingVariables();
    $variables->set('mappings', array_map(static fn (array $row, int $index): array => [
        'id' => 'row'.$index,
        'type' => 'speaker_mapping',
        'enabled' => true,
        'speaker' => $row[0],
        'disposition' => $row[1],
        'person' => $row[2] === null ? null : [$row[2]],
    ], $rows, array_keys($rows)));
    $variables->save();
}

/**
 * The title the fixture feed gives episode 69402.
 */
function healthTalkFeedTitle(): string
{
    $title = '';
    healthTalkFeed(['69402'], function (DOMElement $item) use (&$title): void {
        $title = trim((string) $item->getElementsByTagName('title')->item(0)?->textContent);
    });

    return $title;
}

/**
 * The guests credited on the imported episode.
 */
function healthTalkGuests(): mixed
{
    return data_get(healthTalkStored('69402'), 'podcast_credits.guest');
}

it('gives each speaker its guest-list name and matches rows written that way', function (): void {
    mapHealthTalkSpeakers(['Quill, Harper' => 'person-stone', 'Roe, Jo' => 'person-reyes']);
    serveHealthTalkGuests('Harper Quill, MD | Jo Roe', healthTalkJson('Quill, Harper;Roe, Jo'));

    $report = runHealthTalkSync();

    expect($report->created)->toBe(['69402'])
        ->and($report->unpairedGuests)->toBe([])
        ->and($report->mappingRowsAdded)->toBe(0)
        ->and(healthTalkGuests())->toBe(['person-stone', 'person-reyes'])
        ->and(healthTalkStored('69402')['source_speaker_names'])->toBe(['Harper Quill, MD', 'Jo Roe'])
        ->and(healthTalkStored('69402')['source_speaker_guest_names'])->toBe(['Quill, Harper', 'Roe, Jo'])
        ->and(healthTalkMappingRows())->toHaveCount(2);
});

it('lets a filled-in row for the page name win, and passes over one not yet mapped', function (string $disposition, ?string $person, mixed $guests): void {
    storeHealthTalkDispositions([
        ['Harper Quill, MD', $disposition, $person],
        ['Quill, Harper', HealthTalkSpeakerMappings::PERSON, 'person-stone'],
    ]);
    serveHealthTalkGuests('Harper Quill, MD', healthTalkJson('Quill, Harper'));

    expect(runHealthTalkSync()->created)->toBe(['69402'])
        ->and(healthTalkGuests())->toBe($guests)
        ->and(healthTalkMappingRows())->toHaveCount(2);
})->with([
    'mapped' => [HealthTalkSpeakerMappings::PERSON, 'person-reyes', ['person-reyes']],
    'no entry expected' => [HealthTalkSpeakerMappings::NO_ENTRY, null, []],
    'not yet mapped' => [HealthTalkSpeakerMappings::UNMAPPED, null, ['person-stone']],
    'no person chosen' => [HealthTalkSpeakerMappings::PERSON, null, ['person-stone']],
]);

it('treats no entry expected and Withheld the same for a guest-list row', function (bool $withheld): void {
    if ($withheld) {
        $person = healthTalkPerson('person-stone');
        $person->set(HealthTalkSpeakerMappings::VISIBILITY_FIELD, HealthTalkSpeakerMappings::WITHHELD);
        $person->saveQuietly();
    }

    storeHealthTalkDispositions([['Quill, Harper', $withheld ? HealthTalkSpeakerMappings::PERSON : HealthTalkSpeakerMappings::NO_ENTRY, $withheld ? 'person-stone' : null]]);
    serveHealthTalkGuests('Harper Quill, MD', healthTalkJson('Quill, Harper'));

    $report = runHealthTalkSync();

    expect($report->created)->toBe(['69402'])
        ->and($report->mappingRowsAdded)->toBe(0)
        ->and(healthTalkGuests())->toBe([]);
})->with(['no entry expected' => [false], 'Withheld' => [true]]);

it('matches the guest-list name exactly', function (string $row): void {
    mapHealthTalkSpeakers([$row => 'person-stone']);
    serveHealthTalkGuests('Harper Quill, MD', healthTalkJson('Quill, Harper'));

    $report = runHealthTalkSync();

    expect($report->deferred)->toBe([69402 => ['Harper Quill, MD']])
        ->and($report->mappingRowsAdded)->toBe(1);
})->with([
    'letter case' => ['quill, harper'],
    'no comma space' => ['Quill,Harper'],
    'a middle initial' => ['Quill, Harper L.'],
    'rearranged' => ['Harper Quill'],
]);

it('gives no guest-list name when the lists cannot be paired, and names the episode', function (string $doctors): void {
    mapHealthTalkSpeakers(['Quill, Harper' => 'person-stone']);
    serveHealthTalkGuests('Harper Quill, MD', healthTalkJson($doctors));

    $report = runHealthTalkSync();

    expect($report->unpairedGuests)->toBe(['69402'])
        ->and($report->deferred)->toBe([69402 => ['Harper Quill, MD']])
        ->and(healthTalkLogged('UAMS Health Talk guest-list names could not be paired with the speakers.'))->toHaveCount(1)
        ->and(healthTalkLogged('UAMS Health Talk guest-list names could not be paired with the speakers.')[0]['context'])
        ->toBe(['source_item_id' => '69402', 'title' => healthTalkFeedTitle()]);
})->with([
    'a name too many' => ['Quill, Harper;Roe, Jo'],
    'another last name' => ['Roe, Jo'],
]);

it('says on the command line which episodes could not be paired', function (): void {
    mapHealthTalkSpeakers(['Harper Quill, MD' => 'person-stone']);
    serveHealthTalkGuests('Harper Quill, MD', healthTalkJson('Roe, Jo'));

    Artisan::call('podcasts:sync-health-talk');

    expect(Artisan::output())->toContain('Guest-list names could not be paired with the speakers of: 69402.');
});

it('syncs as before when the JSON is missing, unreadable or names nobody', function (?string $json, int $warnings): void {
    mapHealthTalkSpeakers(['Harper Quill, MD' => 'person-stone']);
    serveHealthTalkGuests('Harper Quill, MD', $json);

    $report = runHealthTalkSync();

    expect($report->created)->toBe(['69402'])
        ->and($report->unpairedGuests)->toBe([])
        ->and($report->pageErrors)->toBe([])
        ->and(healthTalkGuests())->toBe(['person-stone'])
        ->and(healthTalkStored('69402'))->not->toHaveKey('source_speaker_guest_names')
        ->and(healthTalkLogged('UAMS Health Talk guest-list names could not be fetched.'))->toHaveCount($warnings);
})->with([
    'missing' => [null, 1],
    'unreadable' => ['<html></html>', 0],
    'no Doctors value' => ['{"item":{"extra_fields":[]}}', 0],
]);

it('makes two requests for an episode, and one for a page naming nobody', function (string $heading, int $requests): void {
    config()->set('uams_health_talk.source.pause_ms', 1);
    Sleep::fake();
    serveHealthTalkGuests($heading, healthTalkJson('Quill, Harper'));

    runHealthTalkSync();

    expect(Http::recorded(static fn (Request $request): bool => str_contains($request->url(), '/item/')))->toHaveCount($requests);
    Sleep::assertSleptTimes($requests - 1);
})->with(['a speaker' => ['Harper Quill', 2], 'no speaker' => ['', 1]]);

it('adds the guest-list name to an imported episode when its page is revisited, and keeps it', function (): void {
    mapHealthTalkSpeakers(['Harper Quill, MD' => 'person-stone']);
    serveHealthTalkGuests('Harper Quill, MD', null);
    runHealthTalkSync();

    serveHealthTalkGuests('Harper Quill, MD', healthTalkJson('Quill, Harper'));
    pinHealthTalkRevisitSlot(0);

    expect(runHealthTalkSync()->updated)->toBe(['69402'])
        ->and(healthTalkStored('69402')['source_speaker_guest_names'])->toBe(['Quill, Harper']);

    // Not revisited: the stored spelling still resolves, so a row in it takes effect
    mapHealthTalkSpeakers(['Quill, Harper' => 'person-reyes']);
    pinHealthTalkRevisitSlot();
    runHealthTalkSync();

    expect(healthTalkGuests())->toBe(['person-reyes']);

    // Revisited with no JSON: the stored spelling stays and nothing changes
    serveHealthTalkGuests('Harper Quill, MD', null);
    pinHealthTalkRevisitSlot(0);

    expect(runHealthTalkSync()->updated)->toBe([])
        ->and(healthTalkStored('69402')['source_speaker_guest_names'])->toBe(['Quill, Harper']);
});

it('clears a stored guest-list name that no longer pairs, keeping the previous credit', function (): void {
    mapHealthTalkSpeakers(['Quill, Harper' => 'person-stone']);
    serveHealthTalkGuests('Harper Quill, MD', healthTalkJson('Quill, Harper'));
    runHealthTalkSync();

    serveHealthTalkGuests('Harper Quill, MD', healthTalkJson('Roe, Jo'));
    pinHealthTalkRevisitSlot(0);
    $report = runHealthTalkSync();

    expect($report->unpairedGuests)->toBe(['69402'])
        ->and($report->heldCredits)->toBe([69402 => ['Harper Quill, MD']])
        ->and(healthTalkStored('69402')['source_speaker_guest_names'])->toBe([''])
        ->and(healthTalkGuests())->toBe(['person-stone']);
});

it('keeps each stored guest-list name with its speaker when the page reorders them', function (): void {
    mapHealthTalkSpeakers(['Quill, Harper' => 'person-stone', 'Roe, Jo' => 'person-reyes']);
    serveHealthTalkGuests('Harper Quill | Jo Roe', healthTalkJson('Quill, Harper;Roe, Jo'));
    runHealthTalkSync();

    serveHealthTalkGuests('Jo Roe | Harper Quill', null);
    pinHealthTalkRevisitSlot(0);
    runHealthTalkSync();

    expect(healthTalkStored('69402')['source_speaker_names'])->toBe(['Jo Roe', 'Harper Quill'])
        ->and(healthTalkStored('69402')['source_speaker_guest_names'])->toBe(['Roe, Jo', 'Quill, Harper']);
});

it("logs which episode's guest-list names could not be fetched, and why", function (): void {
    serveHealthTalkGuests('Harper Quill', null);

    runHealthTalkSync();

    $context = healthTalkLogged('UAMS Health Talk guest-list names could not be fetched.')[0]['context'];

    expect(array_keys($context))->toBe(['source_item_id', 'title', 'error'])
        ->and($context['source_item_id'])->toBe('69402')
        ->and($context['title'])->toBe(healthTalkFeedTitle())
        ->and($context['error'])->toContain('HTTP 404');
});

it('saves nothing for an unchanged episode that is not revisited and holds its credit', function (): void {
    mapHealthTalkSpeakers(['Harper Quill' => 'person-stone']);
    serveHealthTalkGuests('Harper Quill', null);
    runHealthTalkSync();
    mapHealthTalkSpeakers([]);
    pinHealthTalkRevisitSlot();

    $held = [];
    $saves = healthTalkSavesDuring(function () use (&$held): void {
        $held = runHealthTalkSync()->heldCredits;
    });

    expect($held)->toBe([69402 => ['Harper Quill']])
        ->and($saves)->toBe([]);
});

it('reads stored guest-list names by position, and only text', function (): void {
    $entry = saveHealthTalkEpisode('stored-names', [
        'source_speaker_names' => ['A Person', 'B Person', 'C Person'],
        'source_speaker_guest_names' => [4 => 'Person, A', 5 => '', 6 => 7],
    ]);

    $speakers = HealthTalkEntryFields::for('clinical_resources', 'audio')->storedSpeakers($entry);

    expect(array_map(static fn (HealthTalkSpeaker $speaker): ?string => $speaker->guestName, $speakers))->toBe(['Person, A', null, null]);
});
