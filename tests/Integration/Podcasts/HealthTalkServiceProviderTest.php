<?php

declare(strict_types=1);

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Assert;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Statamic\Auth\Permission as StatamicPermission;
use Statamic\Facades\Blueprint;
use Statamic\Facades\Permission;
use Statamic\Fields\Blueprint as StatamicBlueprint;
use Statamic\Fields\Field;
use UAMSWeb\Aether\MediaEmbeds\Http\Controllers\CP\HealthTalkSyncController;
use UAMSWeb\Aether\MediaEmbeds\Jobs\SyncHealthTalkEpisodes;
use UAMSWeb\Aether\MediaEmbeds\Podcasts\HealthTalk\HealthTalkClient;
use UAMSWeb\Aether\MediaEmbeds\Podcasts\HealthTalk\HealthTalkEpisodeSync;
use UAMSWeb\Aether\MediaEmbeds\Podcasts\HealthTalk\HealthTalkFeedParser;
use UAMSWeb\Aether\MediaEmbeds\Podcasts\HealthTalk\HealthTalkItemPageParser;
use UAMSWeb\Aether\MediaEmbeds\Podcasts\HealthTalk\HealthTalkSpeakerMappings;
use UAMSWeb\Aether\MediaEmbeds\ServiceProvider;
use UAMSWeb\Aether\MediaEmbeds\Tests\Support\IsolatesStache;

uses(IsolatesStache::class);

/**
 * The provider's half of the UAMS Health Talk sync: the sync and the speaker
 * mappings built from `uams_health_talk`, the `podcasts:sync-health-talk`
 * command, the scheduled job, and the speaker mappings blueprint served while the
 * host has none of its own. The bindings are ported from the site's
 * `HealthTalkServiceProviderTest`, where every configuration value is set to a
 * distinct marker, so a binding that reads the wrong key, or passes its arguments
 * in the wrong order, is visible.
 *
 * @command  vendor/bin/pest tests/Integration/Podcasts/HealthTalkServiceProviderTest.php
 */
const HEALTH_TALK_PROVIDER_VARIABLES = ['HEALTH_TALK_SYNC_ENABLED', 'HEALTH_TALK_SYNC_CRON', 'HEALTH_TALK_MAX_UNPUBLISH', 'HEALTH_TALK_FEED_URL'];

afterEach(function (): void {
    // Unset every variable a test set
    foreach (HEALTH_TALK_PROVIDER_VARIABLES as $variable) {
        putenv($variable);
    }
});

/**
 * A private property of a built service, read through reflection.
 */
function healthTalkProviderProperty(object $service, string $property): mixed
{
    return new ReflectionProperty($service, $property)->getValue($service);
}

/**
 * A collaborator property of a built service, which must hold an object.
 */
function healthTalkProviderCollaborator(object $service, string $property): object
{
    $value = healthTalkProviderProperty($service, $property);

    if (! is_object($value)) {
        throw new RuntimeException($property.' does not hold an object');
    }

    return $value;
}

/**
 * The sync job's events on a schedule.
 *
 * @return list<Event>
 */
function healthTalkScheduledSyncs(Schedule $schedule): array
{
    return array_values(array_filter($schedule->events(), static fn (Event $event): bool => $event->description === SyncHealthTalkEpisodes::class));
}

/**
 * Set every value the bindings read to a distinct marker.
 */
function healthTalkProviderMarkers(): void
{
    config([
        'uams_health_talk.source.feed_url' => 'https://feed.test/marker-feed',
        'uams_health_talk.source.item_url' => 'https://item.test/%s/marker-item',
        'uams_health_talk.source.timeout' => 17,
        'uams_health_talk.source.pause_ms' => 23,
        'uams_health_talk.source.audio_url_prefix' => 'https://audio.test/marker-prefix/',
        'uams_health_talk.speaker_mappings.global' => 'marker_global',
        'uams_health_talk.speaker_mappings.site' => 'marker_site',
        'uams_health_talk.destination.collection' => 'marker_collection',
        'uams_health_talk.destination.blueprint' => 'marker_blueprint',
        'uams_health_talk.destination.site' => 'marker_destination_site',
        'uams_health_talk.destination.series' => 'marker_series',
        'uams_health_talk.max_unpublish_per_run' => 29,
    ]);
}

it('ships the site schedule, destination, mappings and unpublish defaults', function (): void {
    expect(config('uams_health_talk.schedule'))->toBe(['enabled' => true, 'cron' => '30 4 * * *'])
        ->and(config('uams_health_talk.destination'))->toBe([
            'collection' => 'clinical_resources',
            'blueprint' => 'audio',
            'site' => 'health',
            'taxonomy' => 'audio_series',
            'series' => 'uams-health-talk',
        ])
        ->and(config('uams_health_talk.speaker_mappings'))->toBe(['global' => 'podcast_speaker_mappings', 'site' => 'default'])
        ->and(config('uams_health_talk.max_unpublish_per_run'))->toBe(5);
});

it('reads the schedule and unpublish limit from the environment variables the site uses', function (): void {
    // Set every variable, then read the config file again
    putenv('HEALTH_TALK_SYNC_ENABLED=false');
    putenv('HEALTH_TALK_SYNC_CRON=15 2 * * 1');
    putenv('HEALTH_TALK_MAX_UNPUBLISH=3');

    /** @var array{schedule: array<string, mixed>, max_unpublish_per_run: int} $config */
    $config = require __DIR__.'/../../../config/uams_health_talk.php';

    expect($config['schedule'])->toBe(['enabled' => false, 'cron' => '15 2 * * 1'])
        ->and($config['max_unpublish_per_run'])->toBe(3);
});

it('builds the speaker mappings from the configured global set and site', function (): void {
    healthTalkProviderMarkers();

    $mappings = app()->make(HealthTalkSpeakerMappings::class);

    expect(healthTalkProviderProperty($mappings, 'globalHandle'))->toBe('marker_global')
        ->and(healthTalkProviderProperty($mappings, 'site'))->toBe('marker_site');
});

it('builds the sync from the bound collaborators, the destination and the run limits', function (): void {
    healthTalkProviderMarkers();
    $logger = new NullLogger;
    app()->instance(LoggerInterface::class, $logger);
    $http = new HttpFactory;
    app()->instance(HttpFactory::class, $http);

    $sync = app()->make(HealthTalkEpisodeSync::class);

    $client = healthTalkProviderCollaborator($sync, 'client');
    $feedParser = healthTalkProviderCollaborator($sync, 'feedParser');
    $mappings = healthTalkProviderCollaborator($sync, 'mappings');

    expect($client)->toBeInstanceOf(HealthTalkClient::class)
        ->and(healthTalkProviderProperty($client, 'http'))->toBe($http)
        ->and(healthTalkProviderProperty($client, 'feedUrl'))->toBe('https://feed.test/marker-feed')
        ->and(healthTalkProviderProperty($client, 'itemUrlPattern'))->toBe('https://item.test/%s/marker-item')
        ->and(healthTalkProviderProperty($client, 'timeout'))->toBe(17)
        ->and($feedParser)->toBeInstanceOf(HealthTalkFeedParser::class)
        ->and(healthTalkProviderProperty($feedParser, 'audioUrlPrefix'))->toBe('https://audio.test/marker-prefix/')
        ->and(healthTalkProviderProperty($sync, 'pageParser'))->toBeInstanceOf(HealthTalkItemPageParser::class)
        ->and($mappings)->toBeInstanceOf(HealthTalkSpeakerMappings::class)
        ->and(healthTalkProviderProperty($mappings, 'globalHandle'))->toBe('marker_global')
        ->and(healthTalkProviderProperty($sync, 'log'))->toBe($logger)
        ->and(healthTalkProviderProperty($sync, 'destination'))->toBe([
            'collection' => 'marker_collection',
            'blueprint' => 'marker_blueprint',
            'site' => 'marker_destination_site',
            'series' => 'marker_series',
        ])
        ->and(healthTalkProviderProperty($sync, 'maxUnpublishPerRun'))->toBe(29)
        ->and(healthTalkProviderProperty($sync, 'pauseMs'))->toBe(23);
});

it('refuses a configuration value of the wrong type rather than casting it', function (string $key, mixed $value, string $service): void {
    healthTalkProviderMarkers();
    config(['uams_health_talk.'.$key => $value]);

    expect(fn (): mixed => app()->make($service))->toThrow(InvalidArgumentException::class);
})->with([
    'a numeric-string unpublish limit' => ['max_unpublish_per_run', '29', HealthTalkEpisodeSync::class],
    'a numeric-string pause' => ['source.pause_ms', '23', HealthTalkEpisodeSync::class],
    'an integer mappings global' => ['speaker_mappings.global', 42, HealthTalkSpeakerMappings::class],
    'an integer destination site' => ['destination.site', 42, HealthTalkEpisodeSync::class],
]);

it('registers the sync command under the site signature', function (): void {
    expect(Artisan::all())->toHaveKey('podcasts:sync-health-talk');
});

it('schedules the sync job at the configured cron while enabled and the feed is set', function (): void {
    config()->set('uams_health_talk.source.feed_url', 'https://feed.test/marker-feed');
    config()->set('uams_health_talk.schedule.cron', '15 2 * * 1');

    $schedule = new Schedule;

    ServiceProvider::scheduleSync($schedule);

    $events = healthTalkScheduledSyncs($schedule);
    expect($events)->toHaveCount(1)
        ->and($events[0]->expression)->toBe('15 2 * * 1');
});

it('schedules nothing while disabled or while the feed is unset', function (bool $enabled, string $feedUrl): void {
    config()->set('uams_health_talk.schedule.enabled', $enabled);
    config()->set('uams_health_talk.source.feed_url', $feedUrl);

    $schedule = new Schedule;

    ServiceProvider::scheduleSync($schedule);

    // Counted rather than compared: a failing diff of an Event would print the whole container
    expect(count($schedule->events()))->toBe(0);
})->with([
    'disabled' => [false, 'https://feed.test/marker-feed'],
    'an empty feed' => [true, ''],
    'a blank feed' => [true, '   '],
]);

it('schedules the sync on the application schedule when it boots with a feed set', function (): void {
    // Boot again with the feed address in the environment, as a host sets it
    putenv('HEALTH_TALK_FEED_URL=https://feed.test/marker-feed');
    $this->refreshApplication();

    expect(healthTalkScheduledSyncs(app()->make(Schedule::class)))->toHaveCount(1);
});

it('schedules nothing on the application schedule when it boots with the feed unset', function (): void {
    expect(count(healthTalkScheduledSyncs(app()->make(Schedule::class))))->toBe(0);
});

it('serves the speaker mappings blueprint while the host has none', function (): void {
    $blueprint = Blueprint::find('globals.podcast_speaker_mappings');
    Assert::assertInstanceOf(StatamicBlueprint::class, $blueprint);

    $field = $blueprint->field('mappings');
    Assert::assertInstanceOf(Field::class, $field);

    expect($field->type())->toBe('replicator');
});

it('serves the speaker mappings blueprint under the configured handle', function (): void {
    // Serve it again with another handle configured, as a host config file would set it
    config()->set('uams_health_talk.speaker_mappings.global', 'marker_global');
    app()->make(ServiceProvider::class, ['app' => app()])->bootAddon();

    $blueprint = Blueprint::find('globals.marker_global');
    Assert::assertInstanceOf(StatamicBlueprint::class, $blueprint);

    $field = $blueprint->field('mappings');
    Assert::assertInstanceOf(Field::class, $field);

    expect($field->type())->toBe('replicator');
});

it('lets a host blueprint file override the served one', function (): void {
    // A host copy of the blueprint, with one field of its own
    File::ensureDirectoryExists(Blueprint::directory().'/globals');
    File::put(Blueprint::directory().'/globals/podcast_speaker_mappings.yaml', "fields:\n  -\n    handle: host_field\n    field:\n      type: text\n");

    $blueprint = Blueprint::find('globals.podcast_speaker_mappings');
    Assert::assertInstanceOf(StatamicBlueprint::class, $blueprint);

    expect($blueprint->field('host_field'))->not->toBeNull()
        ->and($blueprint->field('mappings'))->toBeNull();
});

it("registers the run-sync permission, labeled, in the Podcasts group, under the site's handle", function (): void {
    $permission = Permission::boot()->get('run uams health talk sync');
    Assert::assertInstanceOf(StatamicPermission::class, $permission);
    /** @var array{handle: string, label: string}|null $group */
    $group = collect(Permission::tree())->firstWhere('handle', 'podcasts');

    // The literal handle, so a rename that would drop existing role grants fails here
    expect(ServiceProvider::HEALTH_TALK_SYNC_PERMISSION)->toBe('run uams health talk sync')
        ->and($permission->label())->toBe('Run the UAMS Health Talk sync')
        ->and($permission->group())->toBe('podcasts')
        ->and($group['label'] ?? null)->toBe('Podcasts');
});

it("adds the Control Panel route the widget posts to, under the site's name and path", function (): void {
    $route = app('router')->getRoutes()->getByName('statamic.cp.health-talk.sync');
    Assert::assertNotNull($route, 'No route is named statamic.cp.health-talk.sync');

    expect($route->uri())->toBe('cp/podcasts/health-talk/sync')
        ->and($route->methods())->toBe(['POST'])
        ->and($route->getActionName())->toBe(HealthTalkSyncController::class)
        ->and(cp_route('health-talk.sync'))->toEndWith('/cp/podcasts/health-talk/sync');
});
