<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;
use UAMSWeb\Aether\MediaEmbeds\ServiceProvider;
use UAMSWeb\Aether\Shared\Validation\ValidationRuleRegistry;

/**
 * The provider registers each rule under the name the UAMS site uses, with the
 * site's display name and failure messages, and leaves a host's own registration
 * and messages in place.
 *
 * @command  vendor/bin/pest tests/Integration/Rules/RuleRegistrationTest.php
 */
const REGISTRATION_BOX_MP4 = 'https://app.box.com/shared/static/1mmqmafq8s8mmnlml2h6c0z5yqm67ara.mp4';
const REGISTRATION_BOX_MP3 = 'https://app.box.com/shared/static/1mmqmafq8s8mmnlml2h6c0z5yqm67ara.mp3';
const REGISTRATION_RSS = '<rss version="2.0"><channel><title>News</title><link>https://example.com/</link></channel></rss>';
const REGISTRATION_ATOM = '<feed xmlns="http://www.w3.org/2005/Atom"><title>News</title><id>urn:uuid:1</id><updated>2024-01-01T00:00:00Z</updated></feed>';

it("validates through each rule name with the rule's translated message", function (string $rule, string $accepted, string $rejected, string $key): void {
    // Validate one accepted and one rejected value under the rule's name
    $passes = Validator::make(['url' => $accepted], ['url' => $rule]);
    $fails = Validator::make(['url' => $rejected], ['url' => $rule]);

    // Expect the accepted value to pass, and the rejected one to fail with the translated message
    expect($passes->passes())->toBeTrue()
        ->and($fails->fails())->toBeTrue()
        ->and(__($key))->not->toBe($key)
        ->and($fails->errors()->get('url'))->toBe([__($key)]);
})->with([
    'box_shared_static_audio_url' => ['box_shared_static_audio_url', REGISTRATION_BOX_MP3, REGISTRATION_BOX_MP4, 'statamic::validation.url_box_shared_static.audio'],
    'box_shared_static_url' => ['box_shared_static_url', REGISTRATION_BOX_MP4, 'https://example.com/file.mp4', 'statamic::validation.url_box_shared_static.base'],
    'box_shared_static_video_url' => ['box_shared_static_video_url', REGISTRATION_BOX_MP4, REGISTRATION_BOX_MP3, 'statamic::validation.url_box_shared_static.video'],
    'uams_video_url' => ['uams_video_url', 'https://vimeo.com/123456789', REGISTRATION_BOX_MP3, 'statamic::validation.url_video.uams'],
    'vimeo_url' => ['vimeo_url', 'https://vimeo.com/123456789', 'https://www.vimeo.com/123456789', 'statamic::validation.url_video.vimeo'],
    'youtube_url' => ['youtube_url', 'https://youtu.be/dQw4w9WgXcQ', 'https://m.youtube.com/watch?v=dQw4w9WgXcQ', 'statamic::validation.url_video.youtube'],
]);

it("validates through each feed rule name with the rule's translated message", function (string $rule, string $acceptedBody, string $rejectedBody, string $key): void {
    // Serve one feed document that passes and one that fails, at public IP literals, so no lookup or real request is made
    Http::fake([
        'https://93.184.216.34/*' => Http::response($acceptedBody),
        'https://93.184.216.35/*' => Http::response($rejectedBody),
    ]);

    // Validate the two addresses under the rule's name
    $passes = Validator::make(['url' => 'https://93.184.216.34/feed'], ['url' => $rule]);
    $fails = Validator::make(['url' => 'https://93.184.216.35/feed'], ['url' => $rule]);

    // Expect the first to pass, and the second to fail with the translated message
    expect($passes->passes())->toBeTrue()
        ->and($fails->fails())->toBeTrue()
        ->and(__($key))->not->toBe($key)
        ->and($fails->errors()->get('url'))->toBe([__($key)]);
})->with([
    'atom_feed_url' => ['atom_feed_url', REGISTRATION_ATOM, REGISTRATION_RSS, 'statamic::validation.url_feed.atom.root_feed'],
    'feed_url' => ['feed_url', REGISTRATION_RSS, '<html></html>', 'statamic::validation.url_feed.valid'],
    'rss_feed_url' => ['rss_feed_url', REGISTRATION_RSS, REGISTRATION_ATOM, 'statamic::validation.url_feed.rss.root_rss'],
]);

it("loads the feed rules' nested messages and the XML message", function (): void {
    // Expect a line two levels deep, and the top-level line, to be the add-on's
    expect(__('statamic::validation.url_feed.atom.not_accessible'))->toBe('The URL must be accessible and return a valid Atom feed.')
        ->and(__('statamic::validation.url_feed.rss.root_rss'))->toStartWith('The URL must point to a valid RSS feed')
        ->and(__('statamic::validation.xml_valid'))->toBe('The URL must return valid XML content.');
});

it("lists each rule by the site's display name", function (): void {
    // Read the display names the shared registry holds
    $names = app(ValidationRuleRegistry::class)->displayNames();

    // Expect every rule the provider declares, under its display name
    foreach (ServiceProvider::VALIDATION_RULES as $rule => [, $displayName]) {
        expect($names)->toHaveKey($rule, $displayName);
    }

    expect(ServiceProvider::VALIDATION_RULES)->toHaveCount(9);
});

it("loads the add-on's message under the key the site uses", function (): void {
    // Expect the add-on's line for the YouTube rule
    expect(__('statamic::validation.url_video.youtube'))->toStartWith('The value must be a valid YouTube video URL');
});

it('keeps a message the host already defines', function (): void {
    // Define a host message for one key, then load the add-on's messages again
    app('translator')->addLines(['validation.url_video.vimeo' => 'Host message.'], 'en', 'statamic');
    $provider = app()->getProvider(ServiceProvider::class);
    if (! $provider instanceof ServiceProvider) {
        throw new LogicException('The add-on provider is not registered.');
    }

    (fn () => $this->loadValidationMessages())->call($provider);

    // Expect the host's message to survive
    expect(__('statamic::validation.url_video.vimeo'))->toBe('Host message.');
});

it('adds the English message when the host defines the key only in its fallback locale', function (): void {
    // Forget the loaded lines, and give the host a fallback locale that alone defines the key
    $translator = app('translator');
    $translator->setLoaded([]);
    $translator->setFallback('xx');
    $translator->addLines(['validation.url_video.vimeo' => 'Fallback message.'], 'xx', 'statamic');

    // Load the add-on's messages again
    $provider = app()->getProvider(ServiceProvider::class);
    if (! $provider instanceof ServiceProvider) {
        throw new LogicException('The add-on provider is not registered.');
    }

    (fn () => $this->loadValidationMessages())->call($provider);

    // Expect the English line to be the add-on's, not the fallback locale's
    expect(__('statamic::validation.url_video.vimeo', [], 'en'))->toStartWith('The value must be a valid Vimeo video URL');
});

it("lets a host registration of the same name replace the add-on's without an error", function (): void {
    // Register a host rule under a name the add-on registered
    Validator::extend('youtube_url', fn (): bool => false);

    // Expect the host's rule to decide a value the add-on's rule accepts
    expect(Validator::make(['url' => 'https://youtu.be/dQw4w9WgXcQ'], ['url' => 'youtube_url'])->fails())->toBeTrue();
});
