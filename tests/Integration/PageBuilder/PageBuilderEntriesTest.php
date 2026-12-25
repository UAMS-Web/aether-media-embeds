<?php

declare(strict_types=1);

use PHPUnit\Framework\Assert;
use Statamic\Facades\Fieldset;
use UAMSWeb\Aether\MediaEmbeds\ServiceProvider;
use UAMSWeb\Aether\PageBuilder\BlockRegistry;
use UAMSWeb\Aether\PageBuilder\DefaultRegistrations;

covers(ServiceProvider::class);

/**
 * The video, audio and RSS page builder entries register from this add-on under
 * the handles stored content uses, on the registry the page builder binds.
 *
 * @command  vendor/bin/pest tests/Integration/PageBuilder/PageBuilderEntriesTest.php
 *
 * @see https://github.com/UAMS-Web/aether-media-embeds/issues/41
 */

/**
 * The entries of one kind in the grouped picker config, by handle.
 *
 * @param  string  $kind  {@see BlockRegistry::BLOCK} or {@see BlockRegistry::SET}.
 * @return array<string, array<mixed>> Each entry's picker config.
 */
function pageBuilderEntriesOf(string $kind): array
{
    // Flatten the groups into one map keyed by handle
    $entries = [];
    foreach (app(BlockRegistry::class)->grouped($kind) as $group) {
        Assert::assertIsArray($group['sets'] ?? null);
        foreach ($group['sets'] as $handle => $entry) {
            Assert::assertIsString($handle);
            Assert::assertIsArray($entry);
            $entries[$handle] = $entry;
        }
    }

    return $entries;
}

it('registers the sets and the block under the handles stored content uses', function (): void {
    // Expect exactly the moved handles
    expect(array_keys(ServiceProvider::PAGE_BUILDER_SETS))->toBe(['audio', 'youtube', 'vimeo', 'box'])
        ->and(array_keys(ServiceProvider::PAGE_BUILDER_BLOCKS))->toBe(['uamsweb_block_rss']);
});

it("fills the registry the page builder binds, each entry importing this add-on's fieldset", function (string $kind, string $handle, string $fieldset): void {
    // Expect the picker entry to import the add-on's fieldset
    expect(pageBuilderEntriesOf($kind)[$handle]['fields'] ?? null)->toBe([['import' => $fieldset]]);
})->with([
    'audio' => [BlockRegistry::SET, 'audio', 'aether-media-embeds::uamsweb_set_audio'],
    'youtube' => [BlockRegistry::SET, 'youtube', 'aether-media-embeds::uamsweb_set_video_youtube'],
    'vimeo' => [BlockRegistry::SET, 'vimeo', 'aether-media-embeds::uamsweb_set_video_vimeo'],
    'box' => [BlockRegistry::SET, 'box', 'aether-media-embeds::uamsweb_set_video_box'],
    'rss block' => [BlockRegistry::BLOCK, 'uamsweb_block_rss', 'aether-media-embeds::uamsweb_block_rss'],
]);

it('lists each entry in the picker as the page builder did', function (): void {
    // Expect the display, instructions and icon the page builder shipped at v0.10.0
    $sets = pageBuilderEntriesOf(BlockRegistry::SET);
    expect($sets['youtube'])->toMatchArray(['display' => 'YouTube Video', 'icon' => 'movie-video-clip'])
        ->and($sets['audio'])->toMatchArray(['display' => 'Audio', 'icon' => 'media-music-notes'])
        ->and(pageBuilderEntriesOf(BlockRegistry::BLOCK)['uamsweb_block_rss'])
        ->toMatchArray(['display' => 'RSS Feed', 'instructions' => 'Display entries from any RSS or Atom feed.', 'icon' => 'programming-rss-feed']);
});

it('files the sets and the block in the page builder groups they had', function (): void {
    // Expect each handle under its group
    $groups = app(BlockRegistry::class)->grouped(BlockRegistry::SET);
    Assert::assertIsArray($groups['image_video']['sets'] ?? null);
    Assert::assertIsArray($groups['interactive']['sets'] ?? null);
    expect(array_keys($groups['image_video']['sets']))->toContain('youtube', 'vimeo', 'box')
        ->and(array_keys($groups['interactive']['sets']))->toContain('audio');
});

it("serves every fieldset the entries import from this add-on's namespace", function (): void {
    // Expect each imported fieldset to load
    foreach ([...ServiceProvider::PAGE_BUILDER_SETS, ...ServiceProvider::PAGE_BUILDER_BLOCKS] as $entry) {
        expect(Fieldset::find($entry['fieldset']))->not->toBeNull($entry['fieldset']);
    }
});

it("joins the page builder's own entries without a conflict, in the picker order the page builder gave them", function (): void {
    // Register the page builder's shipped entries on the same registry, as its provider does in a host
    $registry = app(BlockRegistry::class);
    DefaultRegistrations::register($registry);

    // List each group's handles
    $handles = fn (string $kind): array => array_map(
        function (array $group): array {
            Assert::assertIsArray($group['sets'] ?? null);

            return array_keys($group['sets']);
        },
        $registry->grouped($kind),
    );

    // Expect the lists the page builder's own test pinned at v0.10.0, before the move
    expect($handles(BlockRegistry::SET))->toBe([
        'interactive' => ['audio', 'calculator', 'file', 'form'],
        'text' => ['pull_quote'],
        'image_video' => ['image', 'portrait', 'portrait_wide', 'gallery', 'youtube', 'vimeo', 'box'],
    ])
        ->and($handles(BlockRegistry::BLOCK)['interactive'] ?? null)->toBe([
            'uamsweb_block_action_bar', 'uamsweb_block_button', 'uamsweb_block_cta', 'uamsweb_block_embedded_form',
            'uamsweb_block_embedded_form_module', 'uamsweb_block_form',
            'uamsweb_block_gallery', 'uamsweb_block_link_list', 'uamsweb_block_livewhale',
            'uamsweb_block_rss',
            'uamsweb_block_image_side_by_side', 'uamsweb_block_stacked', 'uamsweb_block_overlay',
        ]);
});

it('lists each entry with the instructions the page builder gave it', function (): void {
    // Expect every entry's instructions as the page builder shipped them at v0.10.0
    $sets = pageBuilderEntriesOf(BlockRegistry::SET);
    expect(array_map(fn (array $entry): mixed => $entry['instructions'] ?? null, $sets))->toBe([
        'audio' => 'Embed a hosted audio file (MP3, optional OGG) with the Audio Post segment fields.',
        'youtube' => 'Add a YouTube video as a simple embed, or as a full segment with transcript, creators, and transparency metadata.',
        'vimeo' => 'Add a Vimeo video as a simple embed, or as a full segment with transcript, creators, and transparency metadata.',
        'box' => 'Add a Box.com direct-link video as a simple embed, or as a full segment with transcript, creators, and transparency metadata.',
    ])
        ->and($sets['vimeo'])->toMatchArray(['display' => 'Vimeo Video', 'icon' => 'movie-video-clip'])
        ->and($sets['box'])->toMatchArray(['display' => 'Box.com Video', 'icon' => 'movie-video-clip']);
});

it('keeps every picker option the page builder gave each entry at v0.10.0', function (): void {
    // Expect the constants to hold the v0.10.0 registry values, order included, since the registry's picker config does not expose the order
    expect(ServiceProvider::PAGE_BUILDER_SETS)->toBe([
        'audio' => [
            'fieldset' => 'aether-media-embeds::uamsweb_set_audio',
            'options' => ['display' => 'Audio', 'instructions' => 'Embed a hosted audio file (MP3, optional OGG) with the Audio Post segment fields.', 'icon' => 'media-music-notes', 'group' => 'interactive', 'order' => 10],
        ],
        'youtube' => [
            'fieldset' => 'aether-media-embeds::uamsweb_set_video_youtube',
            'options' => ['display' => 'YouTube Video', 'instructions' => 'Add a YouTube video as a simple embed, or as a full segment with transcript, creators, and transparency metadata.', 'icon' => 'movie-video-clip', 'group' => 'image_video', 'order' => 50],
        ],
        'vimeo' => [
            'fieldset' => 'aether-media-embeds::uamsweb_set_video_vimeo',
            'options' => ['display' => 'Vimeo Video', 'instructions' => 'Add a Vimeo video as a simple embed, or as a full segment with transcript, creators, and transparency metadata.', 'icon' => 'movie-video-clip', 'group' => 'image_video', 'order' => 60],
        ],
        'box' => [
            'fieldset' => 'aether-media-embeds::uamsweb_set_video_box',
            'options' => ['display' => 'Box.com Video', 'instructions' => 'Add a Box.com direct-link video as a simple embed, or as a full segment with transcript, creators, and transparency metadata.', 'icon' => 'movie-video-clip', 'group' => 'image_video', 'order' => 70],
        ],
    ])
        ->and(ServiceProvider::PAGE_BUILDER_BLOCKS)->toBe([
            'uamsweb_block_rss' => [
                'fieldset' => 'aether-media-embeds::uamsweb_block_rss',
                'options' => ['display' => 'RSS Feed', 'instructions' => 'Display entries from any RSS or Atom feed.', 'icon' => 'programming-rss-feed', 'group' => 'interactive', 'order' => 130],
            ],
        ]);
});
