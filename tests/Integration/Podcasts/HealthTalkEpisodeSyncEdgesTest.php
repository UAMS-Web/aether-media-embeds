<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Cache\ArrayStore;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event as EventFacade;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use PHPUnit\Framework\Assert;
use Statamic\Entries\Collection as StatamicCollection;
use Statamic\Entries\Entry as StatamicEntry;
use Statamic\Events\EntrySaved;
use Statamic\Facades\Blueprint as BlueprintFacade;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Statamic\Fields\Blueprint;
use UAMSWeb\Aether\MediaEmbeds\Podcasts\HealthTalk\HealthTalkEpisodeSync;
use UAMSWeb\Aether\MediaEmbeds\Podcasts\HealthTalk\HealthTalkSyncReport;
use UAMSWeb\Aether\MediaEmbeds\Tests\Support\IsolatesStache;

require_once __DIR__.'/../../Support/HealthTalkSyncHarness.php';

uses(IsolatesStache::class);

/**
 * UAMS-Web/uams-statamic-archive#1803: the UAMS Health Talk sync's edges, logs and
 * lookups (UAMS-Web/uams-statamic#919), run against the same fixtures and harness as
 * `HealthTalkEpisodeSyncTest`, from which they were split so neither class bounds a
 * parallel run.
 *
 * @command vendor/bin/pest tests/Integration/Podcasts/HealthTalkEpisodeSyncEdgesTest.php
 */
beforeEach(function (): void {
    healthTalkSyncSetUp();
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
