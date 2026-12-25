<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use UAMSWeb\Aether\MediaEmbeds\Rules\AtomFeedUrl;
use UAMSWeb\Aether\MediaEmbeds\Rules\RssFeedUrl;
use UAMSWeb\Aether\Shared\Http\OutboundUrlGuard;

covers(AtomFeedUrl::class, RssFeedUrl::class);

/**
 * Wiring tests proving the SSRF egress guard (UAMSWeb\Aether\Shared\Http\OutboundUrlGuard)
 * is applied at each editor-controlled outbound fetch: the RSS/Atom feed-URL
 * validation rules short-circuit
 * internal/loopback/link-local/private targets BEFORE any HTTP request, and a
 * DNS name that resolves only to an internal address (including an IPv6 AAAA-only
 * record — UAMS-Web/uams-statamic-archive#1013 F1) is likewise refused before connecting.
 *
 * Scope: this is a focused SSRF-wiring test for the two rules. The site's
 * `remote_file_meta` modifier, which this file also covered in the site, stays
 * there with its own cases. The guard's own allow/deny + pinning logic is covered by the
 * aether-shared add-on's tests/Integration/Http/OutboundUrlGuard*Test. Resolution is injected
 * (OutboundUrlGuard::setResolver) so the DNS-name cases stay offline.
 *
 * @command  vendor/bin/pest tests/Integration/Rules/FeedUrlSsrfTest.php
 */
beforeEach(function (): void {
    // Any request a test did not fake fails it, so no test reaches a real host
    Http::preventStrayRequests();
});

afterEach(function (): void {
    // Restore the real A + AAAA resolver so injected state never leaks.
    OutboundUrlGuard::setResolver(null);
});

it('rejects an internal host for the RSS feed rule without fetching', function (): void {
    Http::fake();

    expect((new RssFeedUrl)->isValid('http://169.254.169.254/latest/meta-data/'))->toBeFalse();

    // The guard short-circuits before any HTTP request is attempted.
    Http::assertNothingSent();
});

it('rejects an internal host for the Atom feed rule without fetching', function (): void {
    Http::fake();

    expect((new AtomFeedUrl)->isValid('http://127.0.0.1:6379/'))->toBeFalse();

    Http::assertNothingSent();
});

it('rejects an AAAA-only internal DNS name for the RSS feed rule without fetching (F1)', function (): void {
    // gethostbynamel (A-only) would have seen no record and wrongly allowed this;
    // the dual-family resolver sees the internal AAAA and refuses it.
    OutboundUrlGuard::setResolver(fn (string $host): array => ['fd00::1']);
    Http::fake();

    expect((new RssFeedUrl)->isValid('http://aaaa-only.internal/feed'))->toBeFalse();

    Http::assertNothingSent();
});

// UAMS-Web/uams-statamic-archive#1768. The link checker may reach a configured intranet host in private space. These rules
// must not: with `inside.uams.edu` listed in config and resolving to its on-network address,
// each still refuses it before any request.
it('keeps refusing a configured intranet host for every editor-facing fetch', function (Closure $check): void {
    config(['link_health.intranet_hosts' => ['inside.uams.edu']]);
    OutboundUrlGuard::setResolver(fn (string $host): array => ['10.1.2.3']);
    Http::fake(['*' => Http::response('<rss><channel></channel></rss>', 200)]);

    $check();

    Http::assertNothingSent();
})->with([
    'RSS feed rule' => [function (): void {
        expect((new RssFeedUrl)->isValid('https://inside.uams.edu/feed'))->toBeFalse();
    }],
    'Atom feed rule' => [function (): void {
        expect((new AtomFeedUrl)->isValid('https://inside.uams.edu/feed'))->toBeFalse();
    }],
]);
