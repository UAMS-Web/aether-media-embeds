<?php

declare(strict_types=1);

use Illuminate\Queue\SyncQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use UAMSWeb\Aether\MediaEmbeds\Jobs\SyncHealthTalkEpisodes;
use UAMSWeb\Aether\MediaEmbeds\Podcasts\HealthTalk\HealthTalkEpisodeSync;

/**
 * The queued UAMS Health Talk sync job runs the sync it is handed (UAMS-Web/uams-statamic#255).
 *
 * The sync caches its report and takes a lock in the default cache store. Testbench's
 * default is already the array store, private to each process; these tests set it
 * explicitly, so a file store configured for the suite could not let them take the lock
 * from, or leave a report for, `HealthTalkEpisodeSyncTest`.
 *
 * @command  vendor/bin/pest tests/Integration/Jobs/SyncHealthTalkEpisodesJobTest.php
 */
beforeEach(function (): void {
    Cache::setDefaultDriver('array');
});

it('runs the sync it is given, which aborts and reports when the feed cannot be fetched', function (): void {
    // Every request fails, so the sync aborts before it changes any entry
    Http::preventStrayRequests();
    Http::fake(fn () => Http::response('unavailable', 503));

    $logger = new class extends AbstractLogger
    {
        /** @var list<array{level: mixed, message: string}> */
        public array $records = [];

        /**
         * @param  array<mixed>  $context
         */
        public function log($level, Stringable|string $message, array $context = []): void
        {
            $this->records[] = ['level' => $level, 'message' => (string) $message];
        }
    };
    app()->instance(LoggerInterface::class, $logger);

    // A limit the job must lift: a full sync can outrun any execution limit
    set_time_limit(300);

    try {
        (new SyncHealthTalkEpisodes)->handle(app(HealthTalkEpisodeSync::class));

        $limitDuringRun = ini_get('max_execution_time');
    } finally {
        set_time_limit(0);
    }

    $report = Cache::get(HealthTalkEpisodeSync::LAST_REPORT_CACHE_KEY);

    expect($limitDuringRun)->toBe('0')
        ->and($logger->records)->toBe([['level' => 'error', 'message' => 'UAMS Health Talk sync aborted; no entries were changed.']])
        ->and($report)->toBeArray()
        ->and((is_array($report) ? $report : [])['aborted'] ?? null)->toBeString()->not->toBe('');
});

it('gives a worker thirty minutes to run the job', function (): void {
    // Build the payload the queue would push; it carries the timeout a worker enforces
    $queue = new SyncQueue;
    $queue->setContainer(app());

    $json = new ReflectionMethod($queue, 'createPayload')->invoke($queue, new SyncHealthTalkEpisodes, 'default');

    expect($json)->toBeString();

    $payload = json_decode(is_string($json) ? $json : '', true);

    expect($payload)->toBeArray()
        ->and((is_array($payload) ? $payload : [])['timeout'] ?? null)->toBe(1800);
});
