<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\View;
use Illuminate\View\FileViewFinder;
use Statamic\Assets\AssetContainer;
use Statamic\Facades\Antlers;
use Statamic\Fields\Field;
use Statamic\Fields\Value;
use Statamic\Fieldtypes\Assets\Assets;
use Statamic\Modifiers\Modifier;
use Statamic\Tags\Tags;
use UAMSWeb\Aether\MediaEmbeds\Tests\Support\IsolatesStache;
use UAMSWeb\Aether\PageBuilder\Modifiers\SafeButtonUrl;

uses(IsolatesStache::class);

/**
 * Stands in for the `rss_feed` tag with one feed item, so the block renders without a network read.
 */
class MediaViewsRssFeed extends Tags
{
    /**
     * The handle templates use.
     *
     * @var list<string>|string
     */
    protected static $handle = 'rss_feed';

    /**
     * One item, under the alias the template asks for.
     *
     * @return array<string, mixed> The scope the tag pair renders with.
     */
    public function index(): array
    {
        /** @var array<string, mixed> $scope */
        $scope = $this->aliasedResult([['title' => 'A post', 'permalink' => '/a-post']]);

        return $scope;
    }
}

/**
 * Stands in for the host's `sanitize_url` modifier, which the RSS template uses and this package does not ship.
 */
class MediaViewsSanitizeUrl extends Modifier
{
    /**
     * The handle templates use.
     *
     * @var list<string>|string
     */
    protected static $handle = 'sanitize_url';

    /**
     * Return the value as it is.
     *
     * @param  mixed  $value  The value to pass.
     * @param  array<int, mixed>  $params  Unused.
     * @param  array<string, mixed>  $context  Unused.
     * @return mixed The value.
     */
    public function index($value, $params, $context): mixed
    {
        return $value;
    }
}

/**
 * The video, audio and RSS views this add-on serves render through the names the
 * host calls them by: `partial:sets/<handle>` and `partial:page_builder/<handle>`.
 *
 * The host's own pieces (the block wrapper, the creator roles and caption
 * partials, the new-window indicator) are stood in by a temporary folder, and the
 * page builder's components are served from its installed copy.
 *
 * @command  vendor/bin/pest tests/Integration/PageBuilder/MediaSetViewsTest.php
 *
 * @see https://github.com/UAMS-Web/aether-media-embeds/issues/41
 */
beforeEach(function (): void {
    // Serve the pieces the host owns, so the views render into plain markup
    $this->host = sys_get_temp_dir().'/aether-media-host-'.uniqid('', true);
    $this->hostViews = [
        'page_builder/_uamsweb_block.antlers.html' => '<section>{{ slot }}</section>',
        'components/_new_window_indicator.antlers.html' => '',
        'layout/page-header/entry-meta/_creator_roles.antlers.html' => '<span class="creators">creators</span>',
        'typography/_caption.antlers.html' => '<figcaption>{{ slot }}</figcaption>',
    ];
    foreach ($this->hostViews as $path => $contents) {
        @mkdir(dirname("{$this->host}/{$path}"), 0777, true);
        file_put_contents("{$this->host}/{$path}", $contents);
    }

    $finder = View::getFinder();
    if (! $finder instanceof FileViewFinder) {
        throw new RuntimeException('The view finder is not a file view finder.');
    }

    $finder->prependLocation($this->host);

    // Serve the page builder's components, as its provider does in a host
    View::addLocation(dirname(__DIR__, 3).'/vendor/uams-web/aether-page-builder/resources/views');

    // Register the stand-ins for the feed tag and the host's modifier, and the page builder's modifier its provider registers
    app('statamic.tags')->put('rss_feed', MediaViewsRssFeed::class);
    MediaViewsSanitizeUrl::register();
    SafeButtonUrl::register();
});

afterEach(function (): void {
    // Remove the host view folder this test wrote, deepest first
    foreach (array_keys($this->hostViews) as $path) {
        @unlink("{$this->host}/{$path}");
    }

    foreach (['layout/page-header/entry-meta', 'layout/page-header', 'layout', 'page_builder', 'components', 'typography', ''] as $directory) {
        @rmdir(rtrim("{$this->host}/{$directory}", '/'));
    }
});

/**
 * Render a partial with the given values in scope.
 *
 * @param  string  $partial  The partial name, such as `sets/youtube`.
 * @param  array<string, mixed>  $values  The set or block values.
 * @return string The rendered markup, trimmed.
 */
function renderMediaPartial(string $partial, array $values): string
{
    return trim((string) Antlers::parse("{{ partial:{$partial} }}", $values, true));
}

it('renders a YouTube set as the lite facade, with no segment markup in simple mode', function (): void {
    $out = renderMediaPartial('sets/youtube', ['url' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ', 'title' => 'A talk', 'embed_mode' => 'simple']);

    // Expect the facade and no transcript or schema
    expect($out)->toContain('x-data="liteVideo"')
        ->toContain('data-video-url="https://www.youtube.com/watch?v=dQw4w9WgXcQ"')
        ->not->toContain('entry-segment-transcript')
        ->not->toContain('VideoObject');
});

it('renders a full-mode YouTube set with its summary, creators, transcript and VideoObject data', function (): void {
    $out = renderMediaPartial('sets/youtube', [
        'url' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
        'title' => 'A talk',
        'caption' => 'Heart health',
        'embed_mode' => 'full',
        'excerpt' => 'A short summary.',
        'transcript' => '<p>Hello and welcome.</p>',
        'creator' => [['name' => 'A host']],
    ]);

    // Expect the segment pieces after the embed
    expect($out)->toContain('x-data="liteVideo"')
        ->toContain('<div class="entry-segment-summary">A short summary.</div>')
        ->toContain('class="creators"')
        ->toContain('aria-label="View Transcript for Heart health"')
        ->toContain('"@type": "VideoObject"')
        ->toContain('"name": "Heart health"')
        ->toContain('"embedUrl": "https:\/\/www.youtube.com\/watch?v=dQw4w9WgXcQ"');
});

it('renders a Vimeo set as a player iframe', function (): void {
    $out = renderMediaPartial('sets/vimeo', ['url' => 'https://vimeo.com/76979871', 'title' => 'A talk', 'embed_mode' => 'simple']);

    // Expect the Vimeo player
    expect($out)->toContain('<iframe')
        ->toContain('player.vimeo.com/video/76979871')
        ->not->toContain('liteVideo');
});

it('renders a Box set as a native video with its external caption track', function (): void {
    $out = renderMediaPartial('sets/box', [
        'url' => 'https://app.box.com/shared/static/abc123.mp4',
        'title' => 'A talk',
        'embed_mode' => 'simple',
        'caption_track_url' => 'https://app.box.com/shared/static/abc123.vtt',
    ]);

    // Expect a video element with the track, loaded cross-origin
    expect($out)->toContain('<video')
        ->toContain('<track')
        ->toContain('https://app.box.com/shared/static/abc123.vtt')
        ->toContain('crossorigin');
});

it('names the player of every video source', function (string $partial, string $url, string $player, int $players, ?string $title, ?string $caption, string $name): void {
    $out = renderMediaPartial($partial, ['url' => $url, 'embed_mode' => 'simple', 'title' => $title, 'caption' => $caption]);

    // Expect every player to carry the name, the one inside <noscript> included (WCAG 4.1.2)
    $found = preg_match_all('/<'.$player.'\b[^>]*>/', $out, $tags);

    expect($found)->toBe($players)
        ->and($tags[0])->each->toContain(' title="'.$name.'"');
})->with([
    'YouTube' => ['sets/youtube', 'https://www.youtube.com/watch?v=dQw4w9WgXcQ', 'iframe', 2],
    'Vimeo' => ['sets/vimeo', 'https://vimeo.com/76979871', 'iframe', 1],
    'Box' => ['sets/box', 'https://app.box.com/shared/static/abc123.mp4', 'video', 1],
])->with([
    'a title before a caption' => ['A talk', 'Heart health', 'A talk'],
    'only a caption, as plain text' => [null, 'Heart "health" & you', 'Heart &quot;health&quot; &amp; you'],
    'neither' => [null, null, 'Video'],
]);

it('names the play button after its video', function (?string $title, ?string $caption, string $label): void {
    $out = renderMediaPartial('sets/youtube', [
        'url' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
        'embed_mode' => 'simple',
        'title' => $title,
        'caption' => $caption,
    ]);

    expect($out)->toContain('aria-label="'.$label.'"');
})->with([
    'a title before a caption' => ['A talk', 'Heart health', 'Play video: A talk'],
    'only a caption, as plain text' => [null, 'Heart "health" & you', 'Play video: Heart &quot;health&quot; &amp; you'],
    'neither' => [null, null, 'Play video'],
]);

it('renders an audio set from a Box URL as a native audio player', function (): void {
    $out = renderMediaPartial('sets/audio', ['audio_url' => 'https://app.box.com/shared/static/abc123.mp3', 'title' => 'An episode']);

    // Expect an audio element with the Box source, typed by `box_mime`
    expect($out)->toContain('<audio')
        ->toContain('<source src="https://app.box.com/shared/static/abc123.mp3" type="audio/');
});

/**
 * Render the RSS block with the fields given over a valid base.
 *
 * @param  array<mixed>  $fields  Fields that replace or add to the base.
 * @return string The rendered markup, trimmed.
 */
function renderMediaRssBlock(array $fields): string
{
    $block = array_merge([
        'block_heading' => 'News',
        'feed_url' => 'https://example.org/feed',
        'item_limit' => 3,
        'background_color' => 'bg-auto',
    ], $fields);

    return renderMediaPartial('page_builder/uamsweb_block_rss', array_merge($block, ['block' => $block]));
}

/**
 * The link fields of a switched-on RSS block.
 *
 * @return array<string, mixed> The link fields.
 */
function mediaRssLinkFields(): array
{
    return [
        'more_query' => true,
        'more_heading' => 'Read more news',
        'more_button_text' => 'All news',
        'more_button_url' => '/news',
    ];
}

it('renders the RSS block with its link switch off, unset or null, and prints no link', function (array $fields): void {
    $out = renderMediaRssBlock($fields);

    // Expect the feed, and no footer link
    expect($out)->toContain('feed-list')
        ->toContain('A post')
        ->not->toContain('class="col-12 more"');
})->with([
    'off' => [['more_query' => false]],
    'unset' => [[]],
    'null' => [['more_query' => null]],
]);

it('renders the RSS block with its link switch on and prints the link', function (): void {
    // Expect the feed and the footer link
    expect(renderMediaRssBlock(mediaRssLinkFields()))->toContain('feed-list')
        ->toContain('class="col-12 more"')
        ->toContain('href="/news"');
});

it('hides the RSS block when a required field or a switched-on link field is missing', function (array $fields): void {
    // Expect nothing printed
    expect(renderMediaRssBlock($fields))->toBe('');
})->with([
    'heading' => [['block_heading' => null]],
    'feed' => [['feed_url' => null]],
    'link heading' => [[...mediaRssLinkFields(), 'more_heading' => null]],
    'link text' => [[...mediaRssLinkFields(), 'more_button_text' => null]],
    'link url' => [[...mediaRssLinkFields(), 'more_button_url' => null]],
]);

it('hands the caption partial and prints the summary as text, escaped once', function (string $partial, array $values): void {
    // Print the caption the way the host does: as it is given
    file_put_contents("{$this->host}/typography/_caption.antlers.html", '<figcaption>{{ caption }}</figcaption>');

    /** @var array<string, mixed> $values */
    $out = renderMediaPartial($partial, $values);

    // Expect the caption as typed, with no tag of its own
    expect($out)->toContain('<figcaption>Watch&lt;b&gt;this&lt;/b&gt;&amp;</figcaption>')
        ->not->toContain('<b>')
        ->not->toContain('&amp;amp;');
})->with([
    'a video caption' => ['sets/youtube', ['url' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ', 'caption' => 'Watch<b>this</b>&amp;', 'embed_mode' => 'simple']],
    'an audio caption' => ['sets/audio', ['audio_url' => 'https://app.box.com/shared/static/abc123.mp3', 'caption' => 'Watch<b>this</b>&amp;']],
    'an audio excerpt used as the caption' => ['sets/audio', ['audio_url' => 'https://app.box.com/shared/static/abc123.mp3', 'excerpt_override' => 'Watch<b>this</b>&amp;']],
]);

it('prints a full-mode segment summary as text', function (): void {
    $out = renderMediaPartial('sets/youtube', [
        'url' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
        'title' => 'A talk',
        'embed_mode' => 'full',
        'excerpt' => 'Short<b>x</b>',
    ]);

    // Expect the summary as typed
    expect($out)->toContain('<div class="entry-segment-summary">Short&lt;b&gt;x&lt;/b&gt;</div>');
});

it('prints an address with quotation marks as typed', function (string $partial, array $values, string $typed): void {
    /** @var array<string, mixed> $values */
    $out = renderMediaPartial($partial, $values);

    // Expect the quotes inside the attribute, wherever the address is printed
    expect($out)->toContain('x&quot;y')
        ->not->toContain($typed);
})->with([
    'a YouTube video' => ['sets/video', ['video_url' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ&t=x"y'], 'x"y'],
    'a Vimeo video' => ['sets/video', ['video_url' => 'https://vimeo.com/123456?h=x"y'], 'x"y'],
    'a Box video' => ['sets/video', ['video_url' => 'https://app.box.com/shared/static/abc.mp4?h=x"y'], 'x"y'],
    'a Box audio file' => ['sets/audio', ['audio_url' => 'https://app.box.com/shared/static/abc.mp3?h=x"y'], 'x"y'],
]);

it('prints the address of an uploaded audio file', function (): void {
    // Upload two files the way a site stores them
    config(['filesystems.disks.media-audio' => ['driver' => 'local', 'root' => "{$this->host}/audio", 'url' => '/audio']]);
    $container = new AssetContainer;
    $container->handle('audio');
    $container->disk('media-audio');
    $container->save();
    Storage::disk('media-audio')->put('one&two.mp3', 'x');
    Storage::disk('media-audio')->put('one&two.ogg', 'x');

    // Hand the set its files as its fields do
    $field = new Assets;
    $field->setField(new Field('file', ['type' => 'assets', 'container' => 'audio', 'max_files' => 1]));

    $out = renderMediaPartial('sets/audio', [
        'file' => new Value('one&two.mp3', 'file', $field),
        'file_alternate' => new Value('one&two.ogg', 'file_alternate', $field),
    ]);

    File::deleteDirectory("{$this->host}/audio");

    // Expect each file's own address
    expect($out)->toContain('<source src="/audio/one%26two.mp3" type="audio/mpeg">')
        ->toContain('<source src="/audio/one%26two.ogg" type="audio/ogg">')
        ->toContain('href="/audio/one%26two.mp3"');
});

it("frames a YouTube video as the WordPress Lyte player does, around the add-on's own preview", function (): void {
    $out = trim((string) preg_replace('/\s+/', ' ', renderMediaPartial('sets/video', ['video_url' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ', 'title' => 'A talk', 'align' => 'alignwide'])));

    preg_match('/<figure class="([^"]*)"/', $out, $figure);

    // Expect the WordPress figure classes, a named lyte-wrapper, the add-on's preview inside it and a named play button
    expect(explode(' ', $figure[1] ?? ''))->toContain('wp-block-embed-youtube', 'wp-block-embed', 'is-type-video', 'is-provider-youtube', 'lyte-align', 'alignwide')
        ->and($out)->toMatch('/<div class="lyte-wrapper" title="A talk"> <div[^>]*x-data="liteVideo"/')
        ->and($out)->toContain('aria-label="Play video: A talk"')
        ->and($out)->not->toContain('itemscope');
});

it('leaves Vimeo and Box videos without the Lyte frame', function (string $url): void {
    $out = renderMediaPartial('sets/video', ['video_url' => $url, 'title' => 'A talk']);

    expect($out)->not->toContain('lyte-')
        ->not->toContain('is-provider-youtube')
        ->not->toContain('wp-block-embed-youtube');
})->with([
    'Vimeo' => 'https://vimeo.com/76979871',
    'Box' => 'https://app.box.com/shared/static/abc123.mp4',
]);
