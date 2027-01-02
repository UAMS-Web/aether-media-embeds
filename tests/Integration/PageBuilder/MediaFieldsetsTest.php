<?php

declare(strict_types=1);

use PHPUnit\Framework\Assert;
use Statamic\Facades\Fieldset;
use Statamic\Facades\YAML;

/**
 * The add-on ships the set and block fieldsets that moved from the page builder
 * and the four media fieldsets that moved from `aether-shared`, under their
 * unchanged handles, and every reference in them resolves.
 *
 * @command  vendor/bin/pest tests/Integration/PageBuilder/MediaFieldsetsTest.php
 *
 * @see https://github.com/UAMS-Web/aether-media-embeds/issues/41
 */

/**
 * The fieldset handles shipped in `resources/fieldsets`, sorted.
 *
 * @return list<string> The handles.
 */
function shippedMediaFieldsets(): array
{
    // Read the file names without their extension
    $files = glob(dirname(__DIR__, 3).'/resources/fieldsets/*.yaml');
    Assert::assertIsArray($files);
    $handles = array_map(fn (string $file): string => basename($file, '.yaml'), $files);
    sort($handles);

    return $handles;
}

/**
 * Every `import` and namespaced `field` reference in a shipped fieldset, nested ones included.
 *
 * @return list<array{string, string, string, ?string}> Each reference as file, kind, fieldset and field.
 */
function mediaFieldsetReferences(): array
{
    // Walk each file's decoded YAML for the two reference keys
    $references = [];
    foreach (shippedMediaFieldsets() as $handle) {
        $data = YAML::file(dirname(__DIR__, 3)."/resources/fieldsets/{$handle}.yaml")->parse();
        array_walk_recursive($data, function (mixed $value, int|string $key) use ($handle, &$references): void {
            if (! is_string($value)) {
                return;
            }

            if ($key === 'import') {
                $references[] = [$handle, 'import', $value, null];
            } elseif ($key === 'field' && str_contains($value, '::')) {
                [$fieldset, $field] = explode('.', $value, 2);
                $references[] = [$handle, 'field', $fieldset, $field];
            }
        });
    }

    return $references;
}

it('ships the five set and block fieldsets and the four media fieldsets, and nothing else', function (): void {
    // Expect exactly the moved handles
    expect(shippedMediaFieldsets())->toBe([
        'uamsweb_block_rss',
        'uamsweb_post_creator_roles_video',
        'uamsweb_post_creator_video',
        'uamsweb_post_video_segment',
        'uamsweb_set_audio',
        'uamsweb_set_video_box',
        'uamsweb_set_video_vimeo',
        'uamsweb_set_video_youtube',
        'uamsweb_video_caption',
    ]);
});

it("serves each fieldset under the add-on's prefix", function (string $handle): void {
    // Expect the namespaced handle to load
    expect(Fieldset::find("aether-media-embeds::{$handle}"))->not->toBeNull();
})->with(fn (): array => shippedMediaFieldsets());

it('imports the four moved media fieldsets from this add-on, never from aether-shared', function (): void {
    // Collect the import targets
    $imports = array_column(array_filter(mediaFieldsetReferences(), fn (array $r): bool => $r[1] === 'import'), 2);

    // Expect the moved ones under this prefix and none under the old one
    expect($imports)->toContain(
        'aether-media-embeds::uamsweb_video_caption',
        'aether-media-embeds::uamsweb_post_video_segment',
        'aether-media-embeds::uamsweb_post_creator_video',
        'aether-media-embeds::uamsweb_post_creator_roles_video',
    );
    foreach (mediaFieldsetReferences() as [$file, , $fieldset]) {
        expect($fieldset)->not->toMatch('/^aether-shared::uamsweb_(video_caption|post_video_segment|post_creator_video|post_creator_roles_video)$/', $file);
    }
});

it('resolves every namespaced reference to a fieldset, and every single field to a field in it', function (): void {
    // Expect references, so an empty walk cannot pass
    $references = mediaFieldsetReferences();
    expect(count($references))->toBeGreaterThan(30);

    // Read each target's own field handles, so a failure names the reference
    foreach ($references as [$file, $kind, $handle, $field]) {
        $fieldset = Fieldset::find($handle);
        expect($fieldset)->not->toBeNull("{$file}: {$handle}");
        if ($kind === 'field' && $fieldset !== null) {
            $fields = $fieldset->contents()['fields'] ?? [];
            Assert::assertIsArray($fields);
            expect(array_column($fields, 'handle'))->toContain($field);
        }
    }
});

it('resolves every field of the video segment fieldset from this add-on and its dependencies', function (): void {
    // Resolving throws on an import that no registered fieldset answers
    $segment = Fieldset::find('aether-media-embeds::uamsweb_post_video_segment');
    Assert::assertNotNull($segment);

    // Expect the field that was imported from the host
    expect($segment->fields()->all()->keys()->all())->toContain('digital_source_type');
});
