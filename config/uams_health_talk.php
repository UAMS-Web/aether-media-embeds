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
| as it stands, not merged with this one.
|
*/

return [

    /*
    |--------------------------------------------------------------------------
    | Scheduled sync
    |--------------------------------------------------------------------------
    |
    | `podcasts:sync-health-talk` reconciles the `audio` entries with the feed:
    | new episodes are created, changed ones updated, withdrawn ones unpublished
    | and returned ones re-published. The add-on schedules the same sync as a
    | job, daily by default, because a withdrawn clinician's episode should come
    | down within a day and the series publishes roughly monthly.
    |
    | - `enabled` (`HEALTH_TALK_SYNC_ENABLED`): lets an environment carry the
    |   code without the schedule. The schedule is also left off while
    |   `source.feed_url` is unset, since every run would fail.
    | - `cron` (`HEALTH_TALK_SYNC_CRON`): when it runs.
    |
    */

    'schedule' => [
        'enabled' => (bool) env('HEALTH_TALK_SYNC_ENABLED', true),
        'cron' => (string) env('HEALTH_TALK_SYNC_CRON', '30 4 * * *'),
    ],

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

    /*
    |--------------------------------------------------------------------------
    | Destination
    |--------------------------------------------------------------------------
    |
    | Where episodes are stored: entries of this collection and blueprint, on
    | this site, in this term of this taxonomy. The defaults are the UAMS
    | site's `clinical_resources` `audio` entries on the `health` site, in the
    | `uams-health-talk` `audio_series` term. The add-on creates none of them.
    |
    */

    'destination' => [
        'collection' => 'clinical_resources',
        'blueprint' => 'audio',
        'site' => 'health',
        'taxonomy' => 'audio_series',
        'series' => 'uams-health-talk',
    ],

    /*
    |--------------------------------------------------------------------------
    | Speaker mapping
    |--------------------------------------------------------------------------
    |
    | The global set whose replicator maps a raw feed speaker string to a
    | `people` entry, or to "no entry expected". The sync adds a row for every
    | speaker it cannot resolve, so the backlog maintains itself. The add-on
    | serves the set's blueprint while the host has none of its own.
    |
    */

    'speaker_mappings' => [
        'global' => 'podcast_speaker_mappings',
        'site' => 'default',
    ],

    /*
    |--------------------------------------------------------------------------
    | Reconciliation safety
    |--------------------------------------------------------------------------
    |
    | A run that would unpublish more than this many entries aborts and reports
    | rather than proceeding. Withdrawals happen one clinician at a time, so a
    | larger drop is far more likely a truncated or broken feed.
    |
    */

    'max_unpublish_per_run' => (int) env('HEALTH_TALK_MAX_UNPUBLISH', 5),

];
