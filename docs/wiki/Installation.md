Add the add-on to a Statamic site and turn on the parts the site uses. Each part works on its own, so do only the steps for the parts you need.

## Requirements

- PHP 8.4 or later
- Statamic 6.43.2 or later

## 1. Require the package

```bash
composer require uams-web/aether-media-embeds
```

Statamic finds the service provider through `extra.laravel.providers` in the package's `composer.json`, so nothing is registered by hand. The validation rules, the `box_mime` modifier, the `rss_feed` tag, the Health Talk command, the dashboard widget, and the page builder's `youtube`, `vimeo`, `box` and `audio` sets and RSS block are available as soon as the package is installed.

The add-on requires `uams-web/aether-page-builder` v0.11.0 or later, the release that stopped registering those sets and the block itself. A site that updates the page builder to v0.11.0 keeps its video, audio and RSS content only with this add-on installed. A blueprint that imports `uamsweb_video_caption`, `uamsweb_post_video_segment`, `uamsweb_post_creator_video` or `uamsweb_post_creator_roles_video` imports them from `aether-media-embeds::` rather than `aether-shared::`. The full list is on [Stable handles](Stable-handles.md).

## 2. Publish the configuration (optional)

The add-on reads three configuration files: its own (`aether-media-embeds`), `rss_feed` and `uams_health_talk`. Each works from its defaults and environment variables. To keep a copy in the site, publish the add-on's own file:

```bash
php artisan vendor:publish --tag=aether-media-embeds-config
```

A site file at `config/rss_feed.php` or `config/uams_health_talk.php` overrides the add-on's values key by key. The settings are listed in [Health Talk configuration](Health-Talk-configuration.md) and on the [`rss_feed` tag](RSS-feed-tag.md) page.

## 3. Register the lite video facade (only for YouTube embeds)

Import `registerLiteVideo` into the site's front-end script and call it before `Alpine.start()`. See [Lite video facade](Lite-video-facade.md).

## 4. Allow the embed origins

Add the origins each embed needs to the site's Content-Security-Policy. See [Content-Security-Policy origins](Content-Security-Policy-origins.md).

## 5. Set up the Health Talk sync (only for the podcast)

Set the feed's environment variables, give editors the `run uams health talk sync` permission, and add the `health_talk_sync` widget to the dashboard. [Your first Health Talk sync](Your-first-Health-Talk-sync.md) walks through it.

## Next steps

- [Validating video and audio links](Validating-video-and-audio-links.md)
- [Stable handles](Stable-handles.md): the names a site may depend on.
