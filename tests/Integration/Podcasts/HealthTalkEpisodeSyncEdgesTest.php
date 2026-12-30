<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Cache\ArrayStore;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use PHPUnit\Framework\Assert;
use Statamic\Entries\Collection as StatamicCollection;
use Statamic\Facades\Blueprint as BlueprintFacade;
use Statamic\Facades\Collection;
use Statamic\Fields\Blueprint;
use UAMSWeb\Aether\MediaEmbeds\Podcasts\HealthTalk\HealthTalkEpisodeSync;
use UAMSWeb\Aether\MediaEmbeds\Tests\Support\IsolatesStache;

require_once __DIR__.'/../../Support/HealthTalkSyncHarness.php';

uses(IsolatesStache::class);

/**
 * UAMS-Web/uams-statamic-archive#1803: the UAMS Health Talk sync's edges, logs and
 * lookups (UAMS-Web/uams-statamic#919), run against the same fixtures and harness as
 * `HealthTalkEpisodeSyncTest`, from which they were split so neither class bounds a
 * parallel run. The lock, the logs, and creating, updating and republishing an
 * episode are here; held credits and the lookup of existing episodes are in
 * `HealthTalkEpisodeSyncLookupsTest`.
 *
 * @command vendor/bin/pest tests/Integration/Podcasts/HealthTalkEpisodeSyncEdgesTest.php
 */
beforeEach(function (): void {
    healthTalkSyncSetUp();
});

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

    // Each episode is its page and then its JSON form, every request but the first after a pause
    expect(healthTalkPageRequests())->toBe(3);
    Sleep::assertSequence(array_map(static fn () => Sleep::for(1)->milliseconds(), range(1, 5)));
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

it('aborts before the first change when an address is unset', function (string $key, string $variable): void {
    fakeHealthTalk(healthTalkFeed(['69402', '69184']));
    runHealthTalkSync();
    $completed = Cache::get(HealthTalkEpisodeSync::LAST_COMPLETED_REPORT_CACHE_KEY);
    $requests = count(Http::recorded());

    // One episode left the feed, so a run that went ahead would unpublish it
    config()->set($key, '');
    fakeHealthTalk(healthTalkFeed(['69402']));
    $report = runHealthTalkSync();

    expect($report->aborted)->toBe("The UAMS Health Talk source is not configured: set {$variable}.")
        ->and(healthTalkRequiredEntry('69184')->published())->toBeTrue()
        ->and(count(Http::recorded()))->toBe($requests)
        ->and(Cache::get(HealthTalkEpisodeSync::LAST_COMPLETED_REPORT_CACHE_KEY))->toBe($completed);
})->with([
    'no feed URL' => ['uams_health_talk.source.feed_url', 'HEALTH_TALK_FEED_URL'],
    'no item URL' => ['uams_health_talk.source.item_url', 'HEALTH_TALK_ITEM_URL'],
]);

it('completes a run in which one item page fails, and keeps it as the last completed one', function (): void {
    fakeHealthTalk(healthTalkFeed(['69402', '69184']), failingPages: ['69184']);

    $report = runHealthTalkSync();

    expect($report->completed())->toBeTrue()
        ->and(healthTalkIds($report->pageErrors))->toBe(['69184'])
        ->and($report->created)->toBe(['69402'])
        ->and(Cache::get(HealthTalkEpisodeSync::LAST_COMPLETED_REPORT_CACHE_KEY))->toBe($report->toArray());
});
