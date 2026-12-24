<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\MediaEmbeds\Widgets;

use Illuminate\Contracts\View\Factory as ViewFactory;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Cache;
use Statamic\Auth\User;
use Statamic\Facades\User as UserFacade;
use Statamic\Widgets\Widget;
use UAMSWeb\Aether\MediaEmbeds\Podcasts\HealthTalk\HealthTalkEpisodeSync;
use UAMSWeb\Aether\MediaEmbeds\Podcasts\HealthTalk\HealthTalkSpeakerMappings;
use UAMSWeb\Aether\MediaEmbeds\ServiceProvider;

/**
 * Control Panel dashboard widget surfacing the UAMS Health Talk speaker-mapping backlog (UAMS-Web/uams-statamic-archive#1803).
 *
 * An episode whose speakers are not all mapped is deferred (it has no entry at
 * all), so the backlog is invisible in the collection by construction and has
 * to be shown here. The widget reports how many episodes the last completed
 * sync deferred, the speaker strings still waiting on a mapping, a link to the
 * global set where they are mapped, and a button that runs the sync now. It
 * never fetches the feed itself: it reads the report the last run cached.
 *
 * Its handle is `health_talk_sync`, derived from the class name, which is the
 * handle a dashboard configuration already lists. It is shown only to users who
 * can run the sync, since the button is the widget's point.
 */
class HealthTalkSync extends Widget
{
    /**
     * The view the widget renders, in the add-on's view namespace, so a site can
     * override it from `resources/views/vendor/aether-media-embeds`.
     */
    public const string VIEW = 'aether-media-embeds::widgets.health_talk_sync';

    /**
     * Render the widget, or nothing for a user who cannot run the sync.
     *
     * @return string|View The widget's view, or an empty string.
     */
    #[\Override]
    public function html(): string|View
    {
        /** @var User|null $user */
        $user = UserFacade::current();

        if ($user === null || ! $user->can(ServiceProvider::HEALTH_TALK_SYNC_PERMISSION)) {
            return '';
        }

        $mappings = app(HealthTalkSpeakerMappings::class);
        $completed = Cache::get(HealthTalkEpisodeSync::LAST_COMPLETED_REPORT_CACHE_KEY);
        $last = Cache::get(HealthTalkEpisodeSync::LAST_REPORT_CACHE_KEY);
        $syncUrl = cp_route('health-talk.sync');

        // `first()` with the one name: the analyzer rejects a view string it cannot see on disk
        return app(ViewFactory::class)->first([self::VIEW], [
            'title' => $this->config('title', __('UAMS Health Talk')),
            'completed' => \is_array($completed) ? $completed : null,
            'deferred_count' => \is_array($completed) && \is_array($completed['deferred'] ?? null) ? \count($completed['deferred']) : 0,
            'failure' => \is_array($last) && \is_string($last['aborted'] ?? null) ? $last['aborted'] : null,
            'unmapped' => $mappings->unmappedSpeakers(),
            'mapping_url' => $mappings->editUrl(),
            // cp_route() always returns a string here; the empty fallback is defensive.
            // @pest-mutate-ignore: EmptyStringToNotEmpty
            'sync_url' => \is_string($syncUrl) ? $syncUrl : '',
        ]);
    }
}
