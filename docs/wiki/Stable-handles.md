The names a site may depend on: blueprints, templates, roles, configuration and schedules refer to the add-on by these. Each is the name the UAMS site used before the code moved here, and a release that changes one says so as a breaking change.

`tests/Integration/StableHandlesPageTest.php` compares each table below with what the add-on registers, so this page cannot drift from the code.

## Validation rules

| Handle | Display name |
| --- | --- |
| `atom_feed_url` | Atom Feed URL |
| `box_shared_static_audio_url` | Box.com shared static audio URL |
| `box_shared_static_url` | Box.com shared static URL |
| `box_shared_static_video_url` | Box.com shared static video URL |
| `feed_url` | Feed URL (Atom or RSS) |
| `rss_feed_url` | RSS Feed URL |
| `uams_video_url` | UAMS Video URL (YouTube, Vimeo, or Box) |
| `vimeo_url` | Vimeo URL |
| `youtube_url` | YouTube URL |

See [Validation rules and modifier](Validation-rules-and-modifier.md).

## Modifiers

| Handle | Use |
| --- | --- |
| `box_mime` | `{{ url \| box_mime }}`: the MIME type of a Box.com direct link. |

## Tags

| Handle | Use |
| --- | --- |
| `rss_feed` | `{{ rss_feed url="..." }}`: the items of an RSS or Atom feed. See [the `rss_feed` tag](RSS-feed-tag.md). |

## Dashboard widgets

| Handle | Use |
| --- | --- |
| `health_talk_sync` | The Health Talk sync's last result and its "Run sync now" button. |

## Permissions

| Handle | Group |
| --- | --- |
| `run uams health talk sync` | Podcasts |

## Control Panel routes

| Handle | Method and path |
| --- | --- |
| `statamic.cp.health-talk.sync` | `POST cp/podcasts/health-talk/sync` |

## Console commands

| Handle | Use |
| --- | --- |
| `podcasts:sync-health-talk` | Runs the Health Talk sync once. |

## Configuration keys

| Handle | Environment variable |
| --- | --- |
| `rss_feed.cache_ttl_seconds` | `RSS_FEED_CACHE_TTL` |
| `uams_health_talk.schedule.enabled` | `HEALTH_TALK_SYNC_ENABLED` |
| `uams_health_talk.schedule.cron` | `HEALTH_TALK_SYNC_CRON` |
| `uams_health_talk.source.feed_url` | `HEALTH_TALK_FEED_URL` |
| `uams_health_talk.source.item_url` | `HEALTH_TALK_ITEM_URL` |
| `uams_health_talk.source.timeout` | `HEALTH_TALK_TIMEOUT` |
| `uams_health_talk.source.pause_ms` | `HEALTH_TALK_PAUSE_MS` |
| `uams_health_talk.source.audio_url_prefix` | `HEALTH_TALK_AUDIO_URL_PREFIX` |
| `uams_health_talk.destination.collection` | |
| `uams_health_talk.destination.blueprint` | |
| `uams_health_talk.destination.site` | |
| `uams_health_talk.destination.taxonomy` | |
| `uams_health_talk.destination.series` | |
| `uams_health_talk.speaker_mappings.global` | |
| `uams_health_talk.speaker_mappings.site` | |
| `uams_health_talk.max_unpublish_per_run` | `HEALTH_TALK_MAX_UNPUBLISH` |

See [Health Talk configuration](Health-Talk-configuration.md) for each key's default.

## Global sets

| Handle | Use |
| --- | --- |
| `podcast_speaker_mappings` | The speaker mappings the Health Talk sync reads, by default. The site creates the set; the add-on serves its blueprint until the site keeps its own. |

## Page builder sets

| Handle | Fieldset |
| --- | --- |
| `audio` | `aether-media-embeds::uamsweb_set_audio` |
| `youtube` | `aether-media-embeds::uamsweb_set_video_youtube` |
| `vimeo` | `aether-media-embeds::uamsweb_set_video_vimeo` |
| `box` | `aether-media-embeds::uamsweb_set_video_box` |

Each set is registered on the page builder's registry under the handle stored Bard content already uses, so the page builder must be at v0.11.0 or later, which no longer registers them itself.

## Page builder blocks

| Handle | Fieldset |
| --- | --- |
| `uamsweb_block_rss` | `aether-media-embeds::uamsweb_block_rss` |

## Fieldsets

| Handle | Use |
| --- | --- |
| `aether-media-embeds::uamsweb_set_audio` | The `audio` set's fields. |
| `aether-media-embeds::uamsweb_set_video_youtube` | The `youtube` set's fields. |
| `aether-media-embeds::uamsweb_set_video_vimeo` | The `vimeo` set's fields. |
| `aether-media-embeds::uamsweb_set_video_box` | The `box` set's fields. |
| `aether-media-embeds::uamsweb_block_rss` | The RSS block's fields. |
| `aether-media-embeds::uamsweb_video_caption` | A Box video's caption track fields. Moved from `aether-shared`. |
| `aether-media-embeds::uamsweb_post_video_segment` | A video segment's summary, transcript and metadata fields. Moved from `aether-shared`. |
| `aether-media-embeds::uamsweb_post_creator_video` | A video segment's creators. Moved from `aether-shared`. |
| `aether-media-embeds::uamsweb_post_creator_roles_video` | The creator roles a video segment offers. Moved from `aether-shared`. |

A blueprint that imported one of the last four as `aether-shared::<handle>` imports it as `aether-media-embeds::<handle>`.

## Views

| Handle | Use |
| --- | --- |
| `sets/audio` | The `audio` set. |
| `sets/youtube` | The `youtube` set. |
| `sets/vimeo` | The `vimeo` set. |
| `sets/box` | The `box` set. |
| `sets/video` | The video player the three video sets share. |
| `sets/video_segment_full` | A video set's summary, creators, transcript and VideoObject data, in full mode. |
| `page_builder/uamsweb_block_rss` | The RSS block. |

The add-on serves these after the site's own views, so a view of the same name in the site's `resources/views` wins.

## Front-end components

| Handle | Use |
| --- | --- |
| `liteVideo` | The Alpine component `registerLiteVideo(Alpine)` registers. See [Lite video facade](Lite-video-facade.md). |
