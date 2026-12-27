# Aether Media Embeds

A Statamic add-on for the video and audio embed support of UAMS sites: URL validation rules for video and audio links, RSS feed reading, the lite-YouTube facade, and the UAMS Health Talk podcast episode sync.

That code is moving here from the UAMS site in slices, tracked by the issues in this repository. So far the add-on holds:

- Nine validation rules for a blueprint's Rules field: `youtube_url`, `vimeo_url`, `uams_video_url` (YouTube, Vimeo or a Box video), `box_shared_static_url`, `box_shared_static_video_url` and `box_shared_static_audio_url` for Box.com direct links under `/shared/static/`, and `atom_feed_url`, `rss_feed_url` and `feed_url` (either), which fetch the URL through the shared outbound guard and check that it serves that kind of feed. Each fails with a message under the key the site already uses, and a host message for that key wins.
- The `box_mime` Antlers modifier, which returns the MIME type of a Box.com direct link (`{{ video_url | box_mime }}`), or an empty string for anything else.
- The `rss_feed` Antlers tag, which reads an external RSS or Atom feed through the shared outbound guard and loops over its items (`title`, `permalink`, `date`, `author`, `description`), or with `as="items"` puts them in that variable, caching the parsed items for `RSS_FEED_CACHE_TTL` seconds (default 300; zero or less turns the cache off).
- The UAMS Health Talk feed client and parsers, which read the podcast's RSS feed and episode pages into value objects. The add-on ships no feed address: set `HEALTH_TALK_FEED_URL`, `HEALTH_TALK_ITEM_URL` and `HEALTH_TALK_AUDIO_URL_PREFIX`, and optionally `HEALTH_TALK_TIMEOUT` and `HEALTH_TALK_PAUSE_MS`. [`docs/specs/uams-health-talk-podcast.md`](docs/specs/uams-health-talk-podcast.md) describes the source and how an episode maps onto the `audio` blueprint.
- The UAMS Health Talk episode sync, which reconciles the destination's `audio` entries with the feed: new episodes are created, changed ones updated, withdrawn ones unpublished and returned ones re-published, each credited through the speaker mappings. Run it with `php artisan podcasts:sync-health-talk`; the add-on also schedules it as a job, daily at `30 4 * * *`, while `HEALTH_TALK_SYNC_ENABLED` is true (the default) and `HEALTH_TALK_FEED_URL` is set (`HEALTH_TALK_SYNC_CRON` changes the time). The destination, the speaker mappings global set and the unpublish limit (`HEALTH_TALK_MAX_UNPUBLISH`, default 5) are configuration; the defaults name the UAMS site's `clinical_resources` `audio` entries on the `health` site and the `podcast_speaker_mappings` global set, which the add-on does not create. The add-on serves that set's blueprint until the host keeps its own, and resolves speakers to entries of the collection `people.collection` names, or `people`.
- The UAMS Health Talk dashboard widget (`health_talk_sync`), which shows how many episodes the last completed sync deferred, the speakers still waiting on a mapping, a link to the mapping global set and a "Run sync now" button. The button posts to the Control Panel route `health-talk.sync` (`podcasts/health-talk/sync`), which starts the sync after the response. The widget and the route need the `run uams health talk sync` permission, in the Podcasts group; add the widget to the dashboard in `config/statamic/cp.php`.
- The page builder's video, audio and RSS entries, which moved here from `uams-web/aether-page-builder` in its v0.11.0: the `youtube`, `vimeo`, `box` and `audio` Bard sets and the `uamsweb_block_rss` block, registered on the page builder's registry under the handles stored content already uses, with their fieldsets and views. The views are served after the site's own, so a site copy wins. Four media fieldsets moved from `uams-web/aether-shared` with them and are imported as `aether-media-embeds::uamsweb_video_caption`, `uamsweb_post_video_segment`, `uamsweb_post_creator_video` and `uamsweb_post_creator_roles_video`. The add-on requires the page builder at v0.11.0 or later, which no longer registers these handles itself.
- The lite-YouTube facade, an Alpine component (`liteVideo`) that shows a YouTube video's thumbnail and an accessible play button, and swaps in the player on activation. See [The lite-YouTube facade](#the-lite-youtube-facade).
- Its configuration files: its own, and the `rss_feed` and `uams_health_talk` files merged under the handles the site already uses, so a host config file of the same name keeps overriding them.

## What this add-on does not cover

- Playing the recorded pronunciation of a name: [`UAMS-Web/aether-audio-pronunciation-playback`](https://github.com/UAMS-Web/aether-audio-pronunciation-playback).
- Posts, post categories and post tags: [`UAMS-Web/aether-posts`](https://github.com/UAMS-Web/aether-posts).
- schema.org structured data: [`UAMS-Web/aether-schema`](https://github.com/UAMS-Web/aether-schema).
- Courses, lessons and the Articulate package set: [`UAMS-Web/aether-lms`](https://github.com/UAMS-Web/aether-lms).

## Requirements

- PHP 8.4 or later
- Statamic 6.43.2 or later

## Installation

```bash
composer require uams-web/aether-media-embeds
```

Statamic discovers the service provider through `extra.laravel.providers` in `composer.json`, so there is nothing to register by hand. To change the add-on's settings, publish its configuration to the host's `config/` directory:

```bash
php artisan vendor:publish --tag=aether-media-embeds-config
```

## The lite-YouTube facade

`resources/frontend/lite-video.js` exports `registerLiteVideo(Alpine)`, which registers the `liteVideo` component that the video set's markup names (`x-data="liteVideo"` on a wrapper carrying `data-video-url`). The host imports it from the package path in its front-end script and registers it before `Alpine.start()`:

```js
import { registerLiteVideo } from '../../vendor/uams-web/aether-media-embeds/resources/frontend/lite-video.js';

registerLiteVideo(Alpine);
```

The path is relative to a script in the host's `resources/js/`. The component reads the video id from YouTube watch, short and embed URLs, and derives no id and no thumbnail from a URL it does not recognize. It does not set the player's `src`: the partial renders it, which is what lets the component work under `@alpinejs/csp`. A page without JavaScript uses the partial's `<noscript>` player.

The host's Content-Security-Policy must allow the player frame and the thumbnail:

- `frame-src https://www.youtube-nocookie.com`, the host Statamic's `embed_url` modifier gives a YouTube link;
- `img-src https://i.ytimg.com`, where the thumbnail is loaded from.

## License

MIT. See [`LICENSE`](LICENSE).

## Development

- [Development guide](docs/DEVELOPMENT.md): the host application the add-on is exercised in, and the commands to run.
- [Submission checklist](docs/SUBMISSION.md): the Packagist and Marketplace steps.
- `composer ci` runs the gate: repository guards, Pint, Rector, Larastan and Pest. `npm run test:scripts` runs the Vitest tests of the guards in `scripts/` and of the scripts in `resources/frontend/`.
