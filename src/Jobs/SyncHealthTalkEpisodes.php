<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\MediaEmbeds\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\Timeout;
use UAMSWeb\Aether\MediaEmbeds\Podcasts\HealthTalk\HealthTalkEpisodeSync;

/**
 * Runs one UAMS Health Talk sync out of band (UAMS-Web/uams-statamic-archive#1803).
 *
 * The schedule dispatches it. The dashboard widget's "Run sync now" button,
 * which moves here in a later slice, dispatches the same job after its response
 * is sent: the identical code path, so an editor who has just mapped a speaker
 * sees the episode import the same way the nightly run would import it. A first run fetches one item page per episode,
 * which is minutes rather than a request's worth of time.
 *
 * A failed run is not thrown: it is logged and cached as the run's report,
 * where the widget shows it, so no failed job has to be cleared before the
 * next run.
 */
#[Timeout(
    // An attribute argument never executes, so coverage maps no test to it and its mutants are never run; the payload test in SyncHealthTalkEpisodesJobTest pins the value
    // @pest-mutate-ignore: DecrementInteger, IncrementInteger
    1800
)]
final class SyncHealthTalkEpisodes implements ShouldQueue
{
    use Queueable;

    public function handle(
        HealthTalkEpisodeSync $sync
    ): void {
        set_time_limit(0);

        $sync->run();
    }
}
