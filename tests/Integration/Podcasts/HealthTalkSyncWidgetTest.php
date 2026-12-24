<?php

declare(strict_types=1);

use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use PHPUnit\Framework\Assert;
use Statamic\Auth\File\User as FileUser;
use Statamic\Facades\User;
use UAMSWeb\Aether\MediaEmbeds\Podcasts\HealthTalk\HealthTalkEpisodeSync;
use UAMSWeb\Aether\MediaEmbeds\ServiceProvider;
use UAMSWeb\Aether\MediaEmbeds\Tests\Support\IsolatesStache;
use UAMSWeb\Aether\MediaEmbeds\Widgets\HealthTalkSync;

use function Pest\Laravel\actingAs;

require_once __DIR__.'/../../Support/HealthTalkSyncHarness.php';

uses(IsolatesStache::class);

/**
 * UAMS-Web/aether-media-embeds#10: the UAMS Health Talk dashboard widget, moved
 * from the site with its tests. The data it hands its view is ported from the
 * site's `HealthTalkSyncMutationTest`, and the rendered states from the widget
 * cases of its `HealthTalkEpisodeSyncTest`, run against this package's synthetic
 * fixture (see `HealthTalkEpisodeSyncTest` for its five episodes).
 *
 * The acting users are never saved, so nothing is written to a users directory.
 *
 * @command vendor/bin/pest tests/Integration/Podcasts/HealthTalkSyncWidgetTest.php
 */
beforeEach(function (): void {
    healthTalkSyncSetUp();
});

/**
 * An unsaved Control Panel user, a super user or one with no roles at all.
 */
function healthTalkWidgetUser(bool $super): FileUser
{
    $user = User::make();
    Assert::assertInstanceOf(FileUser::class, $user);
    $user->id('health-talk-widget-'.($super ? 'super' : 'plain'));
    $user->email('health-talk-widget@example.test');

    if ($super) {
        $user->makeSuper();
    }

    return $user;
}

/**
 * The widget's view, for a user who can run the sync.
 */
function healthTalkWidgetView(): View
{
    $view = (new HealthTalkSync)->html();
    Assert::assertInstanceOf(View::class, $view);

    return $view;
}

/**
 * The widget as rendered for the current user.
 */
function healthTalkWidgetHtml(): string
{
    $html = (new HealthTalkSync)->html();

    return $html instanceof View ? $html->render() : $html;
}

it('is registered under the handle the dashboard configuration uses', function (): void {
    $widgets = app('statamic.widgets');
    Assert::assertInstanceOf(Collection::class, $widgets);

    expect(HealthTalkSync::handle())->toBe('health_talk_sync')
        ->and($widgets->get('health_talk_sync'))->toBe(HealthTalkSync::class);
});

it('returns an empty string when no user is signed in', function (): void {
    expect((new HealthTalkSync)->html())->toBe('');
});

it('returns an empty string for a signed-in user who cannot run the sync', function (): void {
    actingAs(healthTalkWidgetUser(super: false));

    expect((new HealthTalkSync)->html())->toBe('');
});

it('hands its view a not-run state and zero deferred before any run', function (): void {
    actingAs(healthTalkWidgetUser(super: true));

    $view = healthTalkWidgetView();

    expect($view->name())->toBe('aether-media-embeds::widgets.health_talk_sync')
        ->and($view->getData()['completed'])->toBeNull()
        ->and($view->getData()['deferred_count'])->toBe(0)
        ->and($view->getData()['failure'])->toBeNull()
        ->and($view->getData()['unmapped'])->toBe([])
        ->and($view->getData()['mapping_url'])->toEndWith('/cp/globals/podcast_speaker_mappings')
        ->and($view->getData()['sync_url'])->toEndWith('/cp/podcasts/health-talk/sync')
        ->and($view->getData()['title'])->toBe('UAMS Health Talk');
});

it('takes its title from the dashboard configuration', function (): void {
    actingAs(healthTalkWidgetUser(super: true));

    $widget = new HealthTalkSync;
    $widget->setConfig(['title' => 'Podcast backlog']);

    $view = $widget->html();
    Assert::assertInstanceOf(View::class, $view);

    expect($view->getData()['title'])->toBe('Podcast backlog');
});

it('counts deferred episodes and surfaces an aborted run', function (): void {
    actingAs(healthTalkWidgetUser(super: true));
    Cache::forever(HealthTalkEpisodeSync::LAST_COMPLETED_REPORT_CACHE_KEY, ['deferred' => [['id' => 'a'], ['id' => 'b']]]);
    Cache::forever(HealthTalkEpisodeSync::LAST_REPORT_CACHE_KEY, ['aborted' => 'HTTP 503']);

    $view = healthTalkWidgetView();

    expect($view->getData()['deferred_count'])->toBe(2)
        ->and($view->getData()['failure'])->toBe('HTTP 503')
        ->and($view->getData()['completed'])->toBe(['deferred' => [['id' => 'a'], ['id' => 'b']]]);
});

it('ignores cached reports of the wrong shape', function (): void {
    actingAs(healthTalkWidgetUser(super: true));
    Cache::forever(HealthTalkEpisodeSync::LAST_COMPLETED_REPORT_CACHE_KEY, 'stale');
    Cache::forever(HealthTalkEpisodeSync::LAST_REPORT_CACHE_KEY, ['aborted' => ['not', 'a', 'string']]);

    $view = healthTalkWidgetView();

    expect($view->getData()['completed'])->toBeNull()
        ->and($view->getData()['deferred_count'])->toBe(0)
        ->and($view->getData()['failure'])->toBeNull();
});

it('treats a completed report without a deferred list as zero deferred', function (): void {
    actingAs(healthTalkWidgetUser(super: true));
    // And to Or would still reach count() when the report is an array but its deferred entry is not
    Cache::forever(HealthTalkEpisodeSync::LAST_COMPLETED_REPORT_CACHE_KEY, ['deferred' => 'not-an-array']);

    $view = healthTalkWidgetView();

    expect($view->getData()['completed'])->toBe(['deferred' => 'not-an-array'])
        ->and($view->getData()['deferred_count'])->toBe(0);
});

it('reports the deferred episodes and unmapped speakers on the dashboard', function (): void {
    actingAs(healthTalkWidgetUser(super: true));

    // Before any run: its own state, never "nothing deferred"
    expect(healthTalkWidgetHtml())->toContain('data-health-talk-state="not-run"')
        ->not->toContain('data-health-talk-state="deferred"');

    fakeHealthTalk(healthTalkFeed());
    runHealthTalkSync();
    $html = healthTalkWidgetHtml();

    expect($html)->toContain('3 episodes deferred on 3 unmapped speakers')
        ->toContain('Casey Holt, M.D')
        ->toContain('Bibor Hefubagu')
        ->toContain('Jamie Arden, MD')
        ->toContain('/cp/globals/podcast_speaker_mappings')
        ->toContain('data-health-talk-sync-now');

    // A failed run is named, and the last completed backlog still shows
    fakeHealthTalk('', 503);
    runHealthTalkSync();
    expect(healthTalkWidgetHtml())->toContain('data-health-talk-state="failed"')
        ->toContain('HTTP 503')
        ->toContain('3 episodes deferred');
});

it('keeps a speaker string from the feed inert, since the dashboard compiles widgets as Vue templates', function (): void {
    actingAs(healthTalkWidgetUser(super: true));

    // An unlinked speaker, so the string becomes a mapping row the widget lists
    $page = str_replace(
        'Jamie Arden, MD',
        'Dr X {{ $emit.constructor(1)() }}',
        (string) file_get_contents(HEALTH_TALK_FIXTURES.'/item-41530.html'),
        $replaced
    );
    expect($replaced)->toBeGreaterThan(0);
    fakeHealthTalk(healthTalkFeed(['41530']), pages: ['41530' => $page]);
    runHealthTalkSync();

    $html = healthTalkWidgetHtml();

    // `v-pre` on the root stops Vue compiling anything inside it, the speaker list included
    expect(preg_match('/^\s*<div\s+v-pre\b/', $html))->toBe(1)
        ->and($html)->toContain('Dr X {{ $emit.constructor(1)() }}');
});

it('shows nothing to a user the permission is withheld from, even a super user', function (): void {
    actingAs(healthTalkWidgetUser(super: true));
    // A super user passes every gate; this withholds only the sync permission
    Gate::before(static fn (mixed $user, string $ability): ?bool => $ability === ServiceProvider::HEALTH_TALK_SYNC_PERMISSION ? false : null);

    expect(healthTalkWidgetHtml())->toBe('');
});
