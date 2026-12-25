<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| `rss_feed` configuration
|--------------------------------------------------------------------------
|
| The add-on merges this file into the application's config under the
| `rss_feed` handle, the handle the UAMS site already uses, so
| `config('rss_feed.some_key')` reads it. A host file at `config/rss_feed.php`
| keeps overriding it key by key, because the host's values win the merge.
|
| Give every setting a comment saying what it does and which values it
| takes, and a default that is safe to leave unset.
|
*/

return [

    /*
    |--------------------------------------------------------------------------
    | RSS feed tag cache TTL
    |--------------------------------------------------------------------------
    |
    | Parsed feed items for the Statamic rss_feed tag are cached for this many
    | seconds to avoid fetching external feeds on every page request. Set
    | RSS_FEED_CACHE_TTL in the environment to override the default. Zero or a
    | negative value turns the cache off, so every render fetches the feed.
    |
    */

    'cache_ttl_seconds' => (int) env('RSS_FEED_CACHE_TTL', 300),

];
