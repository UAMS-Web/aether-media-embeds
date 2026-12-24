<?php

declare(strict_types=1);

use Statamic\Facades\Addon;
use UAMSWeb\Aether\MediaEmbeds\ServiceProvider;

/**
 * The add-on boots inside a minimal Statamic.
 *
 * @command  vendor/bin/pest tests/Integration/ServiceProviderTest.php
 */
it('is discovered by Statamic as an add-on', function (): void {
    // Expect the add-on among those Statamic booted
    expect(Addon::all()->map->package()->all())->toContain('uams-web/aether-media-embeds');
});

it('publishes its config file under the tag the README names', function (): void {
    // Read the paths published under the config tag
    $paths = ServiceProvider::pathsToPublish(null, 'aether-media-embeds-config');

    // Expect the package config to publish to the app's config directory
    expect(array_map(realpath(...), array_keys($paths)))->toBe([realpath(__DIR__.'/../../config/aether-media-embeds.php')])
        ->and(array_values($paths))->toBe([config_path('aether-media-embeds.php')]);
});

it('merges the config handles the site already uses', function (string $handle): void {
    // Expect the handle to hold the package's merged defaults rather than nothing
    expect(config($handle))->toBeArray();
})->with(['rss_feed', 'uams_health_talk']);

it('keeps a value the host set under a merged handle', function (string $handle): void {
    // Set a host value under the handle before the merge runs again
    config([$handle => ['host_key' => 'host value']]);

    // Run the provider's config merge on the registered provider
    $provider = app()->getProvider(ServiceProvider::class);
    if (! $provider instanceof ServiceProvider) {
        throw new LogicException('The add-on provider is not registered.');
    }

    (fn () => $this->bootConfig())->call($provider);

    // Expect the host's value to survive the merge
    expect(config($handle.'.host_key'))->toBe('host value');
})->with(['rss_feed', 'uams_health_talk']);
