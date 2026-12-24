<?php

declare(strict_types=1);

use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Gate;
use PHPUnit\Framework\Assert;
use Statamic\Auth\File\User as FileUser;
use Statamic\Facades\User;
use UAMSWeb\Aether\MediaEmbeds\Jobs\SyncHealthTalkEpisodes;
use UAMSWeb\Aether\MediaEmbeds\ServiceProvider;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\from;
use function Pest\Laravel\post;
use function Pest\Laravel\postJson;
use function Pest\Laravel\withoutMiddleware;

/**
 * UAMS-Web/aether-media-embeds#10: `HealthTalkSyncController` starts the UAMS Health
 * Talk sync from the dashboard widget's button, after the response is sent, ported
 * from the site's `HealthTalkSyncControllerTest` and the action cases of its
 * `HealthTalkEpisodeSyncTest`.
 *
 * The acting users are never saved, so nothing is written to a users directory.
 *
 * @command vendor/bin/pest tests/Integration/Http/HealthTalkSyncControllerTest.php
 */
beforeEach(function (): void {
    withoutMiddleware(PreventRequestForgery::class);
    Bus::fake([SyncHealthTalkEpisodes::class]);
});

/**
 * An unsaved Control Panel user, a super user or one with no roles at all.
 */
function healthTalkActionUser(bool $super): FileUser
{
    $user = User::make();
    Assert::assertInstanceOf(FileUser::class, $user);
    $user->id('health-talk-action-'.($super ? 'super' : 'plain'));
    $user->email('health-talk-action@example.test');

    if ($super) {
        $user->makeSuper();
    }

    return $user;
}

/**
 * The address the widget's button posts to.
 */
function healthTalkSyncRoute(): string
{
    $url = cp_route('health-talk.sync');
    Assert::assertIsString($url);

    return $url;
}

it('starts the sync after the response and returns to the page with a message', function (): void {
    actingAs(healthTalkActionUser(super: true));

    from('/cp/dashboard')->post(healthTalkSyncRoute())
        ->assertRedirect('/cp/dashboard')
        ->assertSessionHas('success', 'The UAMS Health Talk sync has started. Reload the dashboard in a minute to see its result.');

    Bus::assertDispatchedAfterResponseTimes(SyncHealthTalkEpisodes::class, 1);
    Bus::assertDispatchedTimes(SyncHealthTalkEpisodes::class, 1);
});

it('answers 403 to a user the sync permission is withheld from, and starts nothing', function (): void {
    actingAs(healthTalkActionUser(super: true));
    // A super user passes every Control Panel gate; this withholds only the sync permission
    Gate::before(static fn (mixed $user, string $ability): ?bool => $ability === ServiceProvider::HEALTH_TALK_SYNC_PERMISSION ? false : null);

    postJson(healthTalkSyncRoute())->assertForbidden();

    Bus::assertNotDispatched(SyncHealthTalkEpisodes::class);
    Bus::assertNotDispatchedAfterResponse(SyncHealthTalkEpisodes::class);
});

it('refuses a Control Panel user without the permission, from the page, and starts nothing', function (): void {
    actingAs(healthTalkActionUser(super: false));
    // Only Control Panel access, so the refusal below is this action's own check
    Gate::before(static fn (mixed $user, string $ability): ?bool => $ability === 'access cp' ? true : null);

    // The Control Panel turns a failed authorize() into a redirect carrying this error
    post(healthTalkSyncRoute())->assertRedirect()->assertSessionHas('error', 'This action is unauthorized.');
    postJson(healthTalkSyncRoute())->assertForbidden();

    Bus::assertNotDispatched(SyncHealthTalkEpisodes::class);
    Bus::assertNotDispatchedAfterResponse(SyncHealthTalkEpisodes::class);
});
