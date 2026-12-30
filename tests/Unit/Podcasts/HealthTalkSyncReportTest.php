<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use UAMSWeb\Aether\MediaEmbeds\Podcasts\HealthTalk\HealthTalkSyncReport;

/**
 * UAMS-Web/uams-statamic#921: pins `HealthTalkSyncReport`, the record of one UAMS Health Talk sync run
 * (UAMS-Web/uams-statamic-archive#1803): the array form the dashboard widget reads from the cache, and the
 * distinct unresolved speakers it collects from deferred episodes and held credits.
 *
 * @command  vendor/bin/pest tests/Unit/Podcasts/HealthTalkSyncReportTest.php
 */
function healthTalkReport(): HealthTalkSyncReport
{
    return new HealthTalkSyncReport(CarbonImmutable::parse('2026-12-05T09:30:00+00:00'));
}

it('reads a new report as completed with nothing done', function (): void {
    expect(healthTalkReport()->toArray())->toBe([
        'ran_at' => '2026-12-05T09:30:00+00:00',
        'completed' => true,
        'aborted' => null,
        'feed_items' => 0,
        'created' => [],
        'updated' => [],
        'unpublished' => [],
        'republished' => [],
        'deferred' => [],
        'held_credits' => [],
        'page_errors' => [],
        'unpaired_guests' => [],
        'mapping_rows_added' => 0,
    ]);
});

it('carries every count and list into its array form, in order', function (): void {
    $report = healthTalkReport();
    $report->aborted = 'The feed could not be read.';
    $report->feedItems = 5;
    $report->created = ['1'];
    $report->updated = ['2'];
    $report->unpublished = ['3'];
    $report->republished = ['4'];
    $report->deferred = ['item-5' => ['A Person']];
    $report->heldCredits = ['item-6' => ['B Person']];
    $report->pageErrors = ['item-7' => 'HTTP 500'];
    $report->unpairedGuests = ['8'];
    $report->mappingRowsAdded = 2;

    expect($report->completed())->toBeFalse()
        ->and($report->toArray())->toBe([
            'ran_at' => '2026-12-05T09:30:00+00:00',
            'completed' => false,
            'aborted' => 'The feed could not be read.',
            'feed_items' => 5,
            'created' => ['1'],
            'updated' => ['2'],
            'unpublished' => ['3'],
            'republished' => ['4'],
            'deferred' => ['item-5' => ['A Person']],
            'held_credits' => ['item-6' => ['B Person']],
            'page_errors' => ['item-7' => 'HTTP 500'],
            'unpaired_guests' => ['8'],
            'mapping_rows_added' => 2,
        ]);
});

it('lists each unresolved speaker once, deferred first, as strings', function (): void {
    $report = healthTalkReport();
    $report->deferred = ['item-100' => ['A Person', '2024'], 'item-101' => ['B Person']];
    $report->heldCredits = ['item-102' => ['A Person', 'C Person']];

    expect($report->unresolvedSpeakers())->toBe(['A Person', '2024', 'B Person', 'C Person']);
});

it('lists no unresolved speaker when nothing was deferred or held', function (): void {
    expect(healthTalkReport()->unresolvedSpeakers())->toBe([]);
});
