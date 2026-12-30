<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event as EventFacade;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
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
use Statamic\Facades\YAML;
use Statamic\Fields\Blueprint;
use Statamic\Globals\GlobalSet as StatamicGlobalSet;
use Statamic\Globals\Variables;
use Statamic\Stache\Query\EntryQueryBuilder;
use UAMSWeb\Aether\MediaEmbeds\Podcasts\HealthTalk\HealthTalkEpisodeSync;
use UAMSWeb\Aether\MediaEmbeds\Podcasts\HealthTalk\HealthTalkSpeakerMappings;
use UAMSWeb\Aether\MediaEmbeds\Podcasts\HealthTalk\HealthTalkSyncReport;
use UAMSWeb\Aether\MediaEmbeds\Tests\Support\Doubles\HealthTalkFakeSource;
use UAMSWeb\Aether\MediaEmbeds\Tests\Support\Doubles\HealthTalkRecordingLogger;

/**
 * The shared harness of the UAMS Health Talk sync tests, split across
 * `HealthTalkEpisodeSyncTest` and `HealthTalkEpisodeSyncEdgesTest` so neither
 * class bounds a parallel run: the fixture constants, the per-test setup each
 * file's `beforeEach()` calls, and the helpers both use.
 *
 * Each test serves its feed from the fixture through `Http::fake()`, so a
 * variant (an item added, removed or edited) is always real feed markup rather
 * than a hand-written one, and no request leaves the test.
 */
const HEALTH_TALK_FIXTURES = __DIR__.'/../Fixtures/HealthTalk';
const HEALTH_TALK_FEED_URL = 'https://support.vendor.example.test/feed';
const HEALTH_TALK_ALL_IDS = ['69402', '69184', '68170', '43833', '41530'];

/**
 * Configure the source, the sites, the destination blueprint and collections,
 * the speaker mappings global set and four people, clear the run's cache
 * entries, and answer every request from the fixtures.
 */
function healthTalkSyncSetUp(): void
{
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
    Cache::forget(HealthTalkEpisodeSync::REVISIT_SLOT_KEY);

    fakeHealthTalk('');
    Http::preventStrayRequests();
    Http::fake(function (Request $request) {
        if (HealthTalkFakeSource::$failure instanceof Throwable) {
            throw HealthTalkFakeSource::$failure;
        }

        if ($request->url() === HEALTH_TALK_FEED_URL) {
            return Http::response(HealthTalkFakeSource::$feed, HealthTalkFakeSource::$feedStatus);
        }

        if (preg_match('~/item/(\d+)\?format=json$~', $request->url(), $matches) === 1) {
            return isset(HealthTalkFakeSource::$json[$matches[1]])
                ? Http::response(HealthTalkFakeSource::$json[$matches[1]])
                : Http::response('', 404);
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
}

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
 * @param  array<int|string, string>  $json  Item JSON bodies
 */
function fakeHealthTalk(string $feed, int $feedStatus = 200, array $failingPages = [], array $pages = [], ?Throwable $failure = null, array $json = []): void
{
    HealthTalkFakeSource::$feed = $feed;
    HealthTalkFakeSource::$feedStatus = $feedStatus;
    HealthTalkFakeSource::$failingPages = $failingPages;
    HealthTalkFakeSource::$pages = $pages;
    HealthTalkFakeSource::$json = $json;
    HealthTalkFakeSource::$failure = $failure;
}

/**
 * Make the next run revisit this slice of the unchanged episodes.
 *
 * With nothing stored the day number picks the slice, so a test that counts
 * requests pins it. The default, 6, is past every fixture episode: nothing is
 * revisited.
 */
function pinHealthTalkRevisitSlot(int $slot = 6): void
{
    Cache::forever(HealthTalkEpisodeSync::REVISIT_SLOT_KEY, $slot);
}

/**
 * A `?format=json` body whose `Doctors` field holds this value.
 */
function healthTalkJson(string $doctors): string
{
    return json_encode(['item' => ['extra_fields' => [
        '1' => ['id' => '1836', 'name' => 'Audio File', 'value' => 'a.mp3'],
        '2' => ['id' => '1837', 'name' => 'Doctors', 'value' => $doctors],
    ]]], JSON_THROW_ON_ERROR);
}

/**
 * Item-page requests sent so far.
 */
function healthTalkPageRequests(): int
{
    return Http::recorded(static fn (Request $request): bool => str_contains($request->url(), '/item/') && ! str_contains($request->url(), 'format=json'))->count();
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

/**
 * A `people` entry the setup saved, failing the test when there is none.
 */
function healthTalkPerson(string $id): StatamicEntry
{
    $person = Entry::find($id);
    Assert::assertInstanceOf(StatamicEntry::class, $person, "No people entry {$id}.");

    return $person;
}

/**
 * An episode's data as its file stores it.
 *
 * A query returns the very object the sync changed in memory, so a change the
 * sync never saved still reads as made; the file shows only what was saved.
 *
 * @return array<array-key, mixed>
 */
function healthTalkStored(string $sourceId): array
{
    $path = healthTalkRequiredEntry($sourceId)->path();
    Assert::assertIsString($path);
    Assert::assertFileExists($path);

    return YAML::file($path)->parse();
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
