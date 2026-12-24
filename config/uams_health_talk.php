<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| `uams_health_talk` configuration
|--------------------------------------------------------------------------
|
| The add-on merges this file into the application's config under the
| `uams_health_talk` handle, the handle the UAMS site already uses, so
| `config('uams_health_talk.some_key')` reads it. A host file at `config/uams_health_talk.php`
| keeps overriding it, because the host's values win the merge.
|
| A host file replaces a top-level key whole: a host `source` array is used
| as it stands, not merged with this one. Settings for the later slices
| arrive with the code that reads them.
|
*/

return [

    /*
    |--------------------------------------------------------------------------
    | Source
    |--------------------------------------------------------------------------
    |
    | Where the episode sync reads the vendor's RSS feed and item pages. Both
    | endpoints are public and unauthenticated. No address is shipped:
    | set them in the environment, or in a host `config/uams_health_talk.php`.
    | While one is unset, the client raises `HealthTalkSourceException` naming
    | it rather than making a request.
    |
    | - `feed_url` (`HEALTH_TALK_FEED_URL`): the feed URL.
    | - `item_url` (`HEALTH_TALK_ITEM_URL`): an item page URL with `%s` where
    |   the feed item's `<customid>` goes, the key joining feed and page.
    | - `timeout` (`HEALTH_TALK_TIMEOUT`): seconds before a request is abandoned.
    | - `pause_ms` (`HEALTH_TALK_PAUSE_MS`): milliseconds between item-page
    |   requests, since a first run fetches one page per episode.
    | - `audio_url_prefix` (`HEALTH_TALK_AUDIO_URL_PREFIX`): an enclosure URL
    |   outside this prefix is not stored, because it is rendered as a player
    |   source, so only the vendor's own download host is trusted. While it is
    |   unset, no enclosure is stored.
    |
    */

    'source' => [
        'feed_url' => (string) env('HEALTH_TALK_FEED_URL', ''),
        'item_url' => (string) env('HEALTH_TALK_ITEM_URL', ''),
        'timeout' => (int) env('HEALTH_TALK_TIMEOUT', 30),
        'pause_ms' => (int) env('HEALTH_TALK_PAUSE_MS', 500),
        'audio_url_prefix' => (string) env('HEALTH_TALK_AUDIO_URL_PREFIX', ''),
    ],

];
