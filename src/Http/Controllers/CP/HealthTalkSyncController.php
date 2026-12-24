<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\MediaEmbeds\Http\Controllers\CP;

use Illuminate\Http\RedirectResponse;
use Statamic\Http\Controllers\CP\CpController;
use UAMSWeb\Aether\MediaEmbeds\Jobs\SyncHealthTalkEpisodes;
use UAMSWeb\Aether\MediaEmbeds\ServiceProvider;

/**
 * The dashboard widget's "Run sync now" button (UAMS-Web/uams-statamic-archive#1803).
 *
 * It starts the same sync the schedule runs, after the response is sent, so an
 * editor who has just completed a speaker mapping sees the result on the next
 * dashboard load rather than waiting for the nightly run. `routes/cp.php` routes
 * it as `health-talk.sync`.
 */
class HealthTalkSyncController extends CpController
{
    /**
     * Start the sync for a user holding the sync permission.
     *
     * @return RedirectResponse Back to the page the button was on, with a message.
     */
    public function __invoke(): RedirectResponse
    {
        $this->authorize(ServiceProvider::HEALTH_TALK_SYNC_PERMISSION);

        SyncHealthTalkEpisodes::dispatchAfterResponse();

        return back()->with('success', __('The UAMS Health Talk sync has started. Reload the dashboard in a minute to see its result.'));
    }
}
