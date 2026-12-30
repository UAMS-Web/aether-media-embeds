<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\MediaEmbeds\Podcasts\HealthTalk;

use Illuminate\Http\Client\Factory as HttpFactory;
use Throwable;

/**
 * Fetches the UAMS Health Talk feed and item pages (UAMS-Web/uams-statamic-archive#1803).
 *
 * Both URLs come from `config/uams_health_talk.php` and are never editor
 * supplied, so they need no outbound-URL guard. An unset URL is raised before
 * any request is made, naming the environment variable that sets it, and
 * {@see HealthTalkClient::assertConfigured()} checks both at once. A failure of any kind -- a
 * transport error, a timeout or a non-200 -- is raised as one exception type,
 * because the sync's only safe response to any of them is to change nothing.
 */
final readonly class HealthTalkClient
{
    /**
     * @param  HttpFactory  $http  Laravel HTTP client factory
     * @param  string  $feedUrl  The RSS feed URL
     * @param  string  $itemUrlPattern  The item page URL, with `%s` for the item id
     * @param  int  $timeout  Seconds before a request is abandoned
     */
    public function __construct(
        private HttpFactory $http,
        private string $feedUrl,
        private string $itemUrlPattern,
        private int $timeout
    ) {}

    /**
     * Check that both addresses are set, before a run relies on either.
     *
     * @throws HealthTalkSourceException When the feed URL or the item page URL is unset
     */
    public function assertConfigured(): void
    {
        $this->configured($this->feedUrl, 'HEALTH_TALK_FEED_URL');
        $this->configured($this->itemUrlPattern, 'HEALTH_TALK_ITEM_URL');
    }

    /**
     * The feed body.
     *
     * @throws HealthTalkSourceException When the feed cannot be fetched
     */
    public function feed(): string
    {
        return $this->get($this->configured($this->feedUrl, 'HEALTH_TALK_FEED_URL'));
    }

    /**
     * One episode's item page body.
     *
     * @param  string  $sourceId  The item's `<customid>`
     *
     * @throws HealthTalkSourceException When the page cannot be fetched
     */
    public function itemPage(
        string $sourceId
    ): string {
        return $this->get(\sprintf($this->configured($this->itemUrlPattern, 'HEALTH_TALK_ITEM_URL'), \rawurlencode($sourceId)));
    }

    /**
     * One episode's item page in its JSON form, which carries the guest-list
     * names (UAMS-Web/aether-media-embeds#70).
     *
     * @param  string  $sourceId  The item's `<customid>`
     *
     * @throws HealthTalkSourceException When it cannot be fetched
     */
    public function itemJson(
        string $sourceId
    ): string {
        $url = \sprintf($this->configured($this->itemUrlPattern, 'HEALTH_TALK_ITEM_URL'), \rawurlencode($sourceId));

        return $this->get($url.(\str_contains($url, '?') ? '&' : '?').'format=json');
    }

    /**
     * A configured URL, or a source exception naming its variable when it is unset.
     *
     * @param  string  $url  The configured value
     * @param  string  $variable  The environment variable that sets it
     *
     * @throws HealthTalkSourceException When the value is empty
     */
    private function configured(
        string $url,
        string $variable
    ): string {
        if (\trim($url) === '') {
            throw new HealthTalkSourceException(\sprintf('The UAMS Health Talk source is not configured: set %s.', $variable));
        }

        return $url;
    }

    /**
     * GET a URL and return its body, or raise on anything but a 200.
     *
     * @throws HealthTalkSourceException
     */
    private function get(
        string $url
    ): string {
        try {
            $response = $this->http
                ->timeout($this->timeout)
                ->withHeaders(['User-Agent' => 'UAMS Health Talk sync (uams-statamic)'])
                ->get($url);
        } catch (Throwable $throwable) {
            throw new HealthTalkSourceException(\sprintf('Fetching %s failed: %s', $url, $throwable->getMessage()), 0, $throwable);
        }

        if ($response->status() !== 200) {
            throw new HealthTalkSourceException(\sprintf('Fetching %s returned HTTP %d.', $url, $response->status()));
        }

        return $response->body();
    }
}
