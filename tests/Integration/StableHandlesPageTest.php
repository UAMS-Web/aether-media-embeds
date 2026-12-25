<?php

declare(strict_types=1);

use Illuminate\Routing\Route;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use PHPUnit\Framework\Assert;
use Statamic\Auth\Permission as StatamicPermission;
use Statamic\Facades\Permission;
use UAMSWeb\Aether\MediaEmbeds\ServiceProvider;

/**
 * The wiki's Stable handles page lists every name a site may depend on. Each
 * table on it is compared with what the add-on registers, both ways, so a
 * handle added, renamed or removed in the code fails here until the page
 * follows.
 *
 * @command  vendor/bin/pest tests/Integration/StableHandlesPageTest.php
 */
const STABLE_HANDLES_PAGE = __DIR__.'/../../docs/wiki/Stable-handles.md';

const STABLE_HANDLES_NAMESPACE = 'UAMSWeb\\Aether\\MediaEmbeds\\';

/**
 * Read one table of the Stable handles page.
 *
 * @param  string  $heading  The `##` heading the table sits under
 * @return array<string, string> Each row's backticked handle, mapped to its second cell
 */
function stableHandlesTable(string $heading): array
{
    // Read the page and find the section under the heading
    $page = (string) file_get_contents(STABLE_HANDLES_PAGE);
    $sections = preg_split('/^## /m', $page) ?: [];
    $section = collect($sections)->first(
        fn (string $section): bool => str_starts_with($section, $heading."\n"),
    );
    Assert::assertIsString($section, "The Stable handles page has no '## {$heading}' section");

    // Read each table row whose first cell is a backticked handle
    preg_match_all('/^\| `([^`]+)` \|(.*)\|\s*$/m', $section, $rows, PREG_SET_ORDER);
    $table = [];
    foreach ($rows as $row) {
        $table[$row[1]] = trim(str_replace('\|', '|', $row[2]));
    }

    Assert::assertNotEmpty($table, "The '## {$heading}' table has no rows");

    return $table;
}

/**
 * Keep the entries of a Statamic registry whose class is the add-on's own.
 *
 * @param  string  $binding  The container binding of the registry
 * @return list<string> The handles, sorted
 */
function stableHandlesRegistered(string $binding): array
{
    // Read the registry and keep the add-on's classes
    $registry = app($binding);
    Assert::assertInstanceOf(Collection::class, $registry);

    $handles = $registry
        ->filter(fn (mixed $class): bool => is_string($class) && str_starts_with($class, STABLE_HANDLES_NAMESPACE))
        ->keys()
        ->map(fn (mixed $handle): string => (string) $handle)
        ->all();
    sort($handles);

    return $handles;
}

/**
 * Sort a table's handles for comparison.
 *
 * @param  array<string, string>  $table  A table from stableHandlesTable()
 * @return list<string> Its handles, sorted
 */
function stableHandlesKeys(array $table): array
{
    $keys = array_keys($table);
    sort($keys);

    return $keys;
}

it('lists every validation rule the add-on registers, with its display name', function (): void {
    $expected = array_map(
        fn (array $rule): string => $rule[1],
        ServiceProvider::VALIDATION_RULES,
    );
    ksort($expected);

    $table = stableHandlesTable('Validation rules');
    ksort($table);

    expect($table)->toBe($expected);
});

it('lists every modifier, tag and dashboard widget the add-on registers', function (string $heading, string $binding): void {
    expect(stableHandlesKeys(stableHandlesTable($heading)))->toBe(stableHandlesRegistered($binding));
})->with([
    'modifiers' => ['Modifiers', 'statamic.modifiers'],
    'tags' => ['Tags', 'statamic.tags'],
    'widgets' => ['Dashboard widgets', 'statamic.widgets'],
]);

it('lists the permission the add-on registers, in its group', function (): void {
    $permission = Permission::boot()->get(ServiceProvider::HEALTH_TALK_SYNC_PERMISSION);
    Assert::assertInstanceOf(StatamicPermission::class, $permission);
    /** @var array{handle: string, label: string}|null $group */
    $group = collect(Permission::tree())->firstWhere('handle', $permission->group());

    expect(stableHandlesTable('Permissions'))->toBe([
        ServiceProvider::HEALTH_TALK_SYNC_PERMISSION => $group['label'] ?? null,
    ]);
});

it('lists every Control Panel route the add-on registers, with its method and path', function (): void {
    $routes = collect(app('router')->getRoutes()->getRoutes())
        ->filter(fn (Route $route): bool => str_starts_with($route->getActionName(), STABLE_HANDLES_NAMESPACE))
        ->mapWithKeys(fn (Route $route): array => [
            (string) $route->getName() => '`'.implode(', ', array_diff($route->methods(), ['HEAD'])).' '.$route->uri().'`',
        ])
        ->sortKeys()
        ->all();

    expect(stableHandlesTable('Control Panel routes'))->toBe($routes)
        ->and($routes)->not->toBeEmpty();
});

it('lists every console command the add-on registers', function (): void {
    $commands = collect(Artisan::all())
        ->filter(fn (object $command): bool => str_starts_with($command::class, STABLE_HANDLES_NAMESPACE))
        ->keys()
        ->map(fn (mixed $name): string => (string) $name)
        ->sort()
        ->values()
        ->all();

    expect(stableHandlesKeys(stableHandlesTable('Console commands')))->toBe($commands)
        ->and($commands)->not->toBeEmpty();
});

it('lists every configuration key of the rss_feed and uams_health_talk files, with its environment variable', function (): void {
    $expected = [];
    foreach (['rss_feed', 'uams_health_talk'] as $file) {
        // Read the add-on's file, so a host file cannot add or hide a key
        $path = __DIR__.'/../../config/'.$file.'.php';

        /** @var array<string, mixed> $config */
        $config = require $path;

        // Map each leaf key to the environment variable its line reads, if any
        preg_match_all("/'(\w+)' => \(\w+\) env\('(\w+)'/", (string) file_get_contents($path), $env, PREG_SET_ORDER);
        $variables = array_column($env, 2, 1);

        foreach (array_keys(Arr::dot($config)) as $key) {
            $leaf = substr((string) strrchr('.'.$key, '.'), 1);
            $expected[$file.'.'.$key] = isset($variables[$leaf]) ? '`'.$variables[$leaf].'`' : '';
        }
    }

    ksort($expected);
    $table = stableHandlesTable('Configuration keys');
    ksort($table);

    expect($table)->toBe($expected);
});

it('lists the global set the Health Talk sync reads by default', function (): void {
    expect(stableHandlesKeys(stableHandlesTable('Global sets')))
        ->toBe([config('uams_health_talk.speaker_mappings.global')]);
});

it('lists every page builder set and block the add-on registers, with its fieldset', function (): void {
    // Expect the handles and their fieldsets, backticked, in registration order
    $sets = [];
    foreach (ServiceProvider::PAGE_BUILDER_SETS as $handle => $entry) {
        $sets[$handle] = "`{$entry['fieldset']}`";
    }

    $blocks = [];
    foreach (ServiceProvider::PAGE_BUILDER_BLOCKS as $handle => $entry) {
        $blocks[$handle] = "`{$entry['fieldset']}`";
    }

    expect(stableHandlesTable('Page builder sets'))->toBe($sets)
        ->and(stableHandlesTable('Page builder blocks'))->toBe($blocks);
});

it('lists every fieldset the add-on ships, under its prefix', function (): void {
    $files = glob(__DIR__.'/../../resources/fieldsets/*.yaml') ?: [];
    $handles = array_map(fn (string $file): string => 'aether-media-embeds::'.basename($file, '.yaml'), $files);
    sort($handles);

    expect(stableHandlesKeys(stableHandlesTable('Fieldsets')))->toBe($handles)
        ->and($handles)->not->toBeEmpty();
});

it('lists every set and page builder view the add-on serves', function (): void {
    $files = [...(glob(__DIR__.'/../../resources/views/sets/_*.antlers.html') ?: []), ...(glob(__DIR__.'/../../resources/views/page_builder/_*.antlers.html') ?: [])];
    $names = array_map(fn (string $file): string => basename(dirname($file)).'/'.substr(basename($file, '.antlers.html'), 1), $files);
    sort($names);

    expect(stableHandlesKeys(stableHandlesTable('Views')))->toBe($names)
        ->and($names)->not->toBeEmpty();
});

it('lists every Alpine component the front-end script registers', function (): void {
    $script = (string) file_get_contents(__DIR__.'/../../resources/frontend/lite-video.js');
    preg_match_all("/Alpine\.data\('([^']+)'/", $script, $components);
    $names = $components[1];
    sort($names);

    expect(stableHandlesKeys(stableHandlesTable('Front-end components')))->toBe($names)
        ->and($names)->not->toBeEmpty();
});
