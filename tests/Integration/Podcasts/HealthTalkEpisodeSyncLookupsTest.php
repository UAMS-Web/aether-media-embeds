<?php

declare(strict_types=1);

use Carbon\CarbonInterface;
use PHPUnit\Framework\Assert;
use Statamic\Entries\Collection as StatamicCollection;
use Statamic\Entries\Entry as StatamicEntry;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use UAMSWeb\Aether\MediaEmbeds\Podcasts\HealthTalk\HealthTalkSyncReport;
use UAMSWeb\Aether\MediaEmbeds\Tests\Support\IsolatesStache;

require_once __DIR__.'/../../Support/HealthTalkSyncHarness.php';

uses(IsolatesStache::class);

/**
 * UAMS-Web/uams-statamic-archive#1803: the UAMS Health Talk sync's held credits and
 * its lookup of existing episodes (UAMS-Web/uams-statamic#919), split from
 * `HealthTalkEpisodeSyncEdgesTest` so neither class bounds a parallel run.
 *
 * @command vendor/bin/pest tests/Integration/Podcasts/HealthTalkEpisodeSyncLookupsTest.php
 */
beforeEach(function (): void {
    healthTalkSyncSetUp();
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
