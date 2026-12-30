<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use PHPUnit\Framework\Assert;
use UAMSWeb\Aether\MediaEmbeds\Podcasts\HealthTalk\HealthTalkEpisodeSync;
use UAMSWeb\Aether\MediaEmbeds\Tests\Support\Doubles\HealthTalkFakeSource;
use UAMSWeb\Aether\MediaEmbeds\Tests\Support\IsolatesStache;

require_once __DIR__.'/../../Support/HealthTalkSyncHarness.php';

uses(IsolatesStache::class);

/**
 * UAMS-Web/aether-media-embeds#49: each run fetches the item pages of a rotating
 * slice of the episodes the feed left unchanged, because a transcript or a
 * speaker can change there alone.
 *
 * @command vendor/bin/pest tests/Integration/Podcasts/HealthTalkEpisodeSyncRevisitTest.php
 */
beforeEach(function (): void {
    healthTalkSyncSetUp();
});

/**
 * One fixture episode's item page.
 */
function healthTalkFixturePage(string $sourceId): string
{
    $page = file_get_contents(HEALTH_TALK_FIXTURES.'/item-'.$sourceId.'.html');
    Assert::assertIsString($page);

    return $page;
}

/**
 * A page with its transcript box's contents replaced.
 */
function healthTalkPageWithTranscript(string $sourceId, string $text): string
{
    $page = preg_replace(
        '~(<div class="transcriptbox"[^>]*>).*?(<div class="clr"></div>)~s',
        '$1 <p>'.$text.'</p> $2',
        healthTalkFixturePage($sourceId),
        -1,
        $count
    );
    Assert::assertSame(1, $count);
    Assert::assertIsString($page);

    return $page;
}

/**
 * A page with its speaker heading replaced.
 */
function healthTalkPageWithSpeakers(string $sourceId, string $heading): string
{
    $page = preg_replace('~<h6>.*?</h6>~s', '<h6> '.$heading.' </h6>', healthTalkFixturePage($sourceId), 1, $count);
    Assert::assertSame(1, $count);
    Assert::assertIsString($page);

    return $page;
}

/**
 * A feed of copies of episode 69402, one per id, and a page for each.
 *
 * @param  list<string>  $ids
 */
function serveHealthTalkCopies(array $ids): void
{
    $feed = healthTalkFeed(['69402']);
    $document = new DOMDocument;

    if ($feed === '') {
        Assert::fail('The fixture feed is empty.');
    }

    Assert::assertTrue($document->loadXML($feed));

    $template = $document->getElementsByTagName('item')->item(0);
    Assert::assertInstanceOf(DOMElement::class, $template);
    $channel = $template->parentNode;
    Assert::assertInstanceOf(DOMElement::class, $channel);
    $channel->removeChild($template);

    foreach ($ids as $id) {
        $item = $template->cloneNode(true);
        Assert::assertInstanceOf(DOMElement::class, $item);
        setHealthTalkItemText($item, 'customid', $id);
        setHealthTalkItemText($item, 'title', 'Episode '.$id);
        $channel->appendChild($item);
    }

    $xml = $document->saveXML();
    Assert::assertIsString($xml);

    fakeHealthTalk($xml, pages: array_fill_keys($ids, healthTalkFixturePage('69402')));
}

/**
 * The ids of the item pages requested while the callback runs.
 *
 * @return list<string>
 */
function healthTalkPagesDuring(Closure $callback): array
{
    $before = healthTalkPageRequests();

    $callback();

    $ids = [];

    foreach (Http::recorded(static fn (Request $request): bool => str_contains($request->url(), '/item/') && ! str_contains($request->url(), 'format=json')) as $pair) {
        $request = $pair[0];
        Assert::assertInstanceOf(Request::class, $request);
        $ids[] = basename($request->url());
    }

    return array_slice($ids, $before);
}

it('brings in a transcript published after the import within seven runs, with no feed change', function (): void {
    mapHealthTalkSpeakers(['Bibor Hefubagu' => null]);
    fakeHealthTalk(healthTalkFeed(['69402', '43833']));
    runHealthTalkSync();
    expect(healthTalkRequiredEntry('43833')->get('episode_transcript'))->toBeNull();

    $page = str_replace(
        '</body>',
        '<div class="transcriptbox"><p>Published later.</p></div></body>',
        healthTalkFixturePage('43833')
    );
    fakeHealthTalk(healthTalkFeed(['69402', '43833']), pages: ['43833' => $page]);

    $updated = [];
    for ($run = 0; $run < 7; $run++) {
        $updated = [...$updated, ...runHealthTalkSync()->updated];
    }

    expect($updated)->toBe(['43833'])
        ->and(healthTalkText(healthTalkStored('43833')['episode_transcript'] ?? null))->toContain('Published later.')
        ->and(healthTalkLogged('UAMS Health Talk episode updated from its item page.'))->toHaveCount(1)
        ->and(healthTalkLogged('UAMS Health Talk episode updated from its item page.')[0]['context'])
        ->toBe(['source_item_id' => '43833', 'title' => healthTalkStored('43833')['title']]);
});

it('replaces a stored transcript that differs on a revisit', function (): void {
    fakeHealthTalk(healthTalkFeed(['69402']));
    runHealthTalkSync();

    fakeHealthTalk(healthTalkFeed(['69402']), pages: ['69402' => healthTalkPageWithTranscript('69402', 'Corrected.')]);
    pinHealthTalkRevisitSlot(0);
    $report = runHealthTalkSync();

    expect($report->updated)->toBe(['69402'])
        ->and(trim(healthTalkText(healthTalkStored('69402')['episode_transcript'] ?? null)))->toBe('Corrected.');
});

it('saves nothing when a revisited page says what is stored', function (): void {
    fakeHealthTalk(healthTalkFeed(['69402']));
    runHealthTalkSync();
    pinHealthTalkRevisitSlot(0);

    $report = null;
    $saves = [];
    $fetched = healthTalkPagesDuring(function () use (&$report, &$saves): void {
        $saves = healthTalkSavesDuring(function () use (&$report): void {
            $report = runHealthTalkSync();
        });
    });

    expect($fetched)->toBe(['69402'])
        ->and($saves)->toBe([])
        ->and($report?->updated)->toBe([]);
});

it('keeps the stored transcript and speakers when a revisited page gives none, or fails', function (string $case): void {
    fakeHealthTalk(healthTalkFeed(['69402']));
    runHealthTalkSync();
    $before = healthTalkStored('69402');
    expect($before['episode_transcript'] ?? null)->not->toBeNull();

    $empty = '<html><body><div class="transcriptbox"><strong>Transcription:</strong></div></body></html>';
    fakeHealthTalk(
        healthTalkFeed(['69402']),
        failingPages: $case === 'failed' ? ['69402'] : [],
        pages: $case === 'empty' ? ['69402' => $empty] : []
    );
    pinHealthTalkRevisitSlot(0);
    $report = runHealthTalkSync();

    expect(healthTalkStored('69402'))->toBe($before)
        ->and($report->updated)->toBe([])
        ->and(healthTalkIds($report->pageErrors))->toBe($case === 'failed' ? ['69402'] : [])
        ->and(healthTalkLogged('UAMS Health Talk item page could not be fetched; it is revisited on a later run.'))
        ->toHaveCount($case === 'failed' ? 1 : 0);
})->with(['empty', 'failed']);

it('keeps the stored transcript and speakers when the page of a changed episode gives none', function (): void {
    fakeHealthTalk(healthTalkFeed(['69402']));
    runHealthTalkSync();
    $before = healthTalkStored('69402');

    $feed = healthTalkFeed(['69402'], function (DOMElement $item): void {
        setHealthTalkItemText($item, 'title', 'Retitled');
    });
    fakeHealthTalk($feed, pages: ['69402' => '<html><body></body></html>']);
    $report = runHealthTalkSync();

    $after = healthTalkStored('69402');

    expect($report->updated)->toBe(['69402'])
        ->and($after['title'] ?? null)->toBe('Retitled')
        ->and($after['episode_transcript'] ?? null)->toBe($before['episode_transcript'] ?? null)
        ->and($after['source_speaker_names'] ?? null)->toBe(['Avery Stone, M.D.'])
        ->and($after['podcast_credits'] ?? null)->toBe(['guest' => ['person-stone']]);
});

it("credits a speaker added on the item page on that episode's revisit", function (): void {
    mapHealthTalkSpeakers(['Avery Stone, M.D.' => 'person-stone', 'Casey Holt, M.D' => 'person-holt']);
    fakeHealthTalk(healthTalkFeed(['69402']));
    runHealthTalkSync();

    $page = healthTalkPageWithSpeakers('69402', 'Avery Stone, M.D. | Casey Holt, M.D');
    fakeHealthTalk(healthTalkFeed(['69402']), pages: ['69402' => $page]);

    // Not on a run whose slice leaves the episode out
    pinHealthTalkRevisitSlot();
    expect(runHealthTalkSync()->updated)->toBe([]);

    pinHealthTalkRevisitSlot(0);
    $report = runHealthTalkSync();

    $stored = healthTalkStored('69402');
    expect($report->updated)->toBe(['69402'])
        ->and($stored['source_speaker_names'] ?? null)->toBe(['Avery Stone, M.D.', 'Casey Holt, M.D'])
        ->and($stored['podcast_credits'] ?? null)->toBe(['guest' => ['person-stone', 'person-holt']]);
});

it('stores an unmapped speaker found on a revisit and keeps the previous guests', function (): void {
    fakeHealthTalk(healthTalkFeed(['69402']));
    runHealthTalkSync();

    $page = healthTalkPageWithSpeakers('69402', 'Riley Quinn');
    fakeHealthTalk(healthTalkFeed(['69402']), pages: ['69402' => str_replace('uamshealth.com/provider/', 'uamshealth.com/elsewhere/', $page)]);
    pinHealthTalkRevisitSlot(0);
    $report = runHealthTalkSync();

    $stored = healthTalkStored('69402');
    expect($stored['source_speaker_names'] ?? null)->toBe(['Riley Quinn'])
        ->and($stored['source_speaker_slugs'] ?? null)->toBe([''])
        ->and($stored['podcast_credits'] ?? null)->toBe(['guest' => ['person-stone']])
        ->and(healthTalkIds($report->heldCredits))->toBe(['69402'])
        ->and(array_column(healthTalkMappingRows(), 'speaker'))->toBe(['Riley Quinn']);
});

it('fetches at most a seventh of the episodes a run, and every one of them across seven', function (): void {
    // Ids of two lengths: in id order, not text order, each new episode joins at the end
    // Newest first, as the feed lists them, so the slices come from id order and not feed order
    $ids = array_map(strval(...), range(10007, 9992));
    serveHealthTalkCopies($ids);
    runHealthTalkSync();
    expect(healthTalkEntryCount())->toBe(16);

    pinHealthTalkRevisitSlot(0);
    $runs = [];
    while (count($runs) < 7) {
        $runs[] = healthTalkPagesDuring(runHealthTalkSync(...));
    }

    expect(max(array_map(count(...), $runs)))->toBe(3)
        ->and($runs[0])->toBe(['10006', '9999', '9992'])
        ->and(array_sum(array_map(count(...), $runs)))->toBe(16)
        ->and(array_values(array_unique(array_merge(...$runs))))->toHaveCount(16);
});

it('pauses between revisits', function (): void {
    serveHealthTalkCopies(array_map(strval(...), range(100, 107)));
    runHealthTalkSync();

    config()->set('uams_health_talk.source.pause_ms', 1);
    Sleep::fake();
    pinHealthTalkRevisitSlot(0);

    expect(healthTalkPagesDuring(runHealthTalkSync(...)))->toBe(['100', '107']);
    Sleep::assertSequence([Sleep::for(1)->milliseconds(), Sleep::for(1)->milliseconds(), Sleep::for(1)->milliseconds()]);
});

it('moves to the next slice after each completed run, wrapping after the seventh', function (int|string $stored, int $next): void {
    Cache::forever(HealthTalkEpisodeSync::REVISIT_SLOT_KEY, $stored);
    fakeHealthTalk(healthTalkFeed(['69402']));

    runHealthTalkSync();

    expect(Cache::get(HealthTalkEpisodeSync::REVISIT_SLOT_KEY))->toBe($next);
})->with([
    'the first' => [0, 1],
    'the last' => [6, 0],
    'a number a Redis store returns as a string' => ['2', 3],
]);

it('leaves the slice for the next run when a run aborts', function (): void {
    pinHealthTalkRevisitSlot(4);
    fakeHealthTalk('', feedStatus: 500);

    runHealthTalkSync();

    expect(Cache::get(HealthTalkEpisodeSync::REVISIT_SLOT_KEY))->toBe(4);
});

it('takes the slice from the day number when none is stored', function (): void {
    // Day 20,449 since the epoch leaves 2 over seven, so a run at either end of it takes slice 2 and stores 3
    $this->travelTo(CarbonImmutable::parse('2025-12-27 00:00:00', 'UTC'));
    fakeHealthTalk(healthTalkFeed(['69402']));
    runHealthTalkSync();
    expect(Cache::get(HealthTalkEpisodeSync::REVISIT_SLOT_KEY))->toBe(3);

    Cache::forget(HealthTalkEpisodeSync::REVISIT_SLOT_KEY);
    $this->travelTo(CarbonImmutable::parse('2025-12-27 23:59:59', 'UTC'));
    runHealthTalkSync();
    expect(Cache::get(HealthTalkEpisodeSync::REVISIT_SLOT_KEY))->toBe(3);
});

it('keeps a stored provider slug when a revisited page drops the link but keeps the name', function (): void {
    fakeHealthTalk(healthTalkFeed(['69402']));
    runHealthTalkSync();
    expect(healthTalkStored('69402')['source_speaker_slugs'] ?? null)->toBe(['avery-h-stone-jr']);

    $page = str_replace('uamshealth.com/provider/', 'uamshealth.com/elsewhere/', healthTalkFixturePage('69402'));
    fakeHealthTalk(healthTalkFeed(['69402']), pages: ['69402' => $page]);
    pinHealthTalkRevisitSlot(0);
    $report = runHealthTalkSync();

    expect($report->updated)->toBe([])
        ->and($report->heldCredits)->toBe([])
        ->and(healthTalkStored('69402')['source_speaker_slugs'] ?? null)->toBe(['avery-h-stone-jr']);
});

it('keeps every other episode in its slice when a deferred one is imported', function (): void {
    $ids = array_map(strval(...), range(100, 114));
    serveHealthTalkCopies($ids);
    HealthTalkFakeSource::$pages['100'] = healthTalkPageWithSpeakers('69402', 'Riley Quinn');
    HealthTalkFakeSource::$pages['100'] = str_replace('uamshealth.com/provider/', 'uamshealth.com/elsewhere/', HealthTalkFakeSource::$pages['100']);
    runHealthTalkSync();
    expect(healthTalkEntry('100'))->toBeNull();

    mapHealthTalkSpeakers(['Riley Quinn' => 'person-nibefit']);
    pinHealthTalkRevisitSlot(1);

    // The import of 100 fetches its page too; the slice is 101 and 108 as before it
    expect(healthTalkPagesDuring(runHealthTalkSync(...)))->toBe(['100', '101', '108']);
});

it('takes a changed provider link from a revisited page', function (): void {
    fakeHealthTalk(healthTalkFeed(['69402']));
    runHealthTalkSync();

    $page = str_replace('provider/avery-h-stone-jr/', 'provider/avery-stone/', healthTalkFixturePage('69402'));
    fakeHealthTalk(healthTalkFeed(['69402']), pages: ['69402' => $page]);
    pinHealthTalkRevisitSlot(0);
    runHealthTalkSync();

    expect(healthTalkStored('69402')['source_speaker_slugs'] ?? null)->toBe(['avery-stone']);
});

it('writes nothing when the stored transcript differs only in the order of its keys', function (): void {
    fakeHealthTalk(healthTalkFeed(['69402']));
    runHealthTalkSync();

    $entry = healthTalkRequiredEntry('69402');
    $transcript = $entry->get('episode_transcript');
    Assert::assertIsArray($transcript);
    $reordered = array_map(
        static fn (mixed $node): mixed => is_array($node) ? array_reverse($node, true) : $node,
        $transcript
    );
    Assert::assertNotSame($transcript, $reordered);
    $entry->set('episode_transcript', $reordered);
    $entry->saveQuietly();

    pinHealthTalkRevisitSlot(0);

    expect(runHealthTalkSync()->updated)->toBe([]);
});
