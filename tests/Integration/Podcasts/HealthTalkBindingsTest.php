<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use UAMSWeb\Aether\MediaEmbeds\Podcasts\HealthTalk\HealthTalkClient;
use UAMSWeb\Aether\MediaEmbeds\Podcasts\HealthTalk\HealthTalkFeedParser;
use UAMSWeb\Aether\MediaEmbeds\Podcasts\HealthTalk\HealthTalkItemPageParser;
use UAMSWeb\Aether\MediaEmbeds\Podcasts\HealthTalk\HealthTalkSourceException;

/**
 * The provider binds the UAMS Health Talk client and feed parser from
 * `uams_health_talk.source`, and the config file reads the environment
 * variables the UAMS site already uses. No request leaves the test: every
 * request is answered by `Http::fake()`.
 *
 * @command  vendor/bin/pest tests/Integration/Podcasts/HealthTalkBindingsTest.php
 */
const HEALTH_TALK_BINDING_VARIABLES = ['HEALTH_TALK_FEED_URL', 'HEALTH_TALK_ITEM_URL', 'HEALTH_TALK_TIMEOUT', 'HEALTH_TALK_PAUSE_MS', 'HEALTH_TALK_AUDIO_URL_PREFIX'];

afterEach(function (): void {
    // Unset every variable a test set
    foreach (HEALTH_TALK_BINDING_VARIABLES as $variable) {
        putenv($variable);
    }
});

it('ships no address and safe numeric defaults', function (): void {
    // Expect the merged defaults
    expect(config('uams_health_talk.source'))->toBe([
        'feed_url' => '',
        'item_url' => '',
        'timeout' => 30,
        'pause_ms' => 500,
        'audio_url_prefix' => '',
    ]);
});

it('reads each source setting from the environment variable the site uses', function (): void {
    // Set every variable, then read the config file again
    putenv('HEALTH_TALK_FEED_URL=https://feeds.example.test/rss');
    putenv('HEALTH_TALK_ITEM_URL=https://pages.example.test/item/%s');
    putenv('HEALTH_TALK_TIMEOUT=12');
    putenv('HEALTH_TALK_PAUSE_MS=250');
    putenv('HEALTH_TALK_AUDIO_URL_PREFIX=https://audio.example.test/');

    /** @var array{source: array<string, mixed>} $config */
    $config = require __DIR__.'/../../../config/uams_health_talk.php';

    // Expect each value from its variable, cast as the site casts it
    expect($config['source'])->toMatchArray([
        'feed_url' => 'https://feeds.example.test/rss',
        'item_url' => 'https://pages.example.test/item/%s',
        'timeout' => 12,
        'pause_ms' => 250,
        'audio_url_prefix' => 'https://audio.example.test/',
    ]);
});

it('builds the client from the configured URLs and timeout', function (): void {
    // Configure the source, and answer every request with a fake
    config()->set('uams_health_talk.source.feed_url', 'https://feeds.example.test/rss');
    config()->set('uams_health_talk.source.item_url', 'https://pages.example.test/item/%s');
    config()->set('uams_health_talk.source.timeout', 9);
    Http::fake(fn (Request $request): mixed => Http::response('body of '.$request->url(), 200));
    Http::preventStrayRequests();

    $client = app(HealthTalkClient::class);

    // Expect the feed and an item page from the configured addresses, with the configured timeout
    expect($client->feed())->toBe('body of https://feeds.example.test/rss')
        ->and($client->itemPage('69402'))->toBe('body of https://pages.example.test/item/69402');

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://feeds.example.test/rss');
    Http::assertSentCount(2);
});

it('passes the configured timeout to each request', function (): void {
    // Configure a timeout, and record the options of each request
    config()->set('uams_health_talk.source.feed_url', 'https://feeds.example.test/rss');
    config()->set('uams_health_talk.source.timeout', 9);

    $timeouts = [];
    Http::fake(function (Request $request, array $options) use (&$timeouts): mixed {
        $timeouts[] = $options['timeout'] ?? null;

        return Http::response('ok', 200);
    });
    Http::preventStrayRequests();

    app(HealthTalkClient::class)->feed();

    // Expect the configured timeout on the request
    expect($timeouts)->toBe([9]);
});

it('raises before any request while the feed address is unset', function (): void {
    // Leave the shipped default, and fail any request that is made
    Http::fake();
    Http::preventStrayRequests();

    // Expect the source exception naming the variable, and no request
    expect(fn (): string => app(HealthTalkClient::class)->feed())
        ->toThrow(HealthTalkSourceException::class, 'The UAMS Health Talk source is not configured: set HEALTH_TALK_FEED_URL.');

    Http::assertNothingSent();
});

it('builds the feed parser with the configured audio prefix', function (string $prefix, ?string $expected): void {
    // Configure the trusted prefix
    config()->set('uams_health_talk.source.audio_url_prefix', $prefix);
    $feed = '<?xml version="1.0"?><rss><channel><title>t</title><item><customid>1</customid><title>One</title>'
        .'<enclosure url="https://media.example.test/a/uams001.mp3" type="audio/mpeg"/></item></channel></rss>';

    // Expect the enclosure kept only under the configured prefix
    expect(app(HealthTalkFeedParser::class)->parse($feed)[0]->audioUrl)->toBe($expected);
})->with([
    'enclosure under the prefix' => ['https://media.example.test/', 'https://media.example.test/a/uams001.mp3'],
    'enclosure outside the prefix' => ['https://audio.example.test/', null],
    'no prefix configured' => ['', null],
]);

it('resolves the item page parser without a binding', function (): void {
    // Resolve the parser from the container and read a page with one speaker
    $page = app(HealthTalkItemPageParser::class)->parse('<span class="featured_speaker">Featured Speaker:</span><h6>A Person</h6>');

    // Expect the speaker read
    expect($page->speakers)->toHaveCount(1)
        ->and($page->speakers[0]->name)->toBe('A Person');
});
