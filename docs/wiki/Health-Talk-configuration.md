The UAMS Health Talk sync reads its settings from the `uams_health_talk` configuration, the handle the UAMS site already used. The add-on merges its own defaults under that handle, so a site file at `config/uams_health_talk.php` overrides them. A site file replaces a top-level key whole: a site `source` array is used as it stands, not merged with the add-on's.

## Schedule

| Key | Environment variable | Default | Effect |
| --- | --- | --- | --- |
| `schedule.enabled` | `HEALTH_TALK_SYNC_ENABLED` | `true` | Schedules the sync. The schedule is also left off while `source.feed_url` is empty. |
| `schedule.cron` | `HEALTH_TALK_SYNC_CRON` | `30 4 * * *` | When the scheduled sync runs. |

## Source

| Key | Environment variable | Default | Effect |
| --- | --- | --- | --- |
| `source.feed_url` | `HEALTH_TALK_FEED_URL` | empty | The podcast's RSS feed. A run stops before any request while it is empty. |
| `source.item_url` | `HEALTH_TALK_ITEM_URL` | empty | An episode page's URL, with `%s` where the episode id goes. A run stops before any request while it is empty. |
| `source.timeout` | `HEALTH_TALK_TIMEOUT` | `30` | Seconds before a request is abandoned. |
| `source.pause_ms` | `HEALTH_TALK_PAUSE_MS` | `500` | Milliseconds between episode requests: between episodes, and between an episode's page and its JSON form. |
| `source.audio_url_prefix` | `HEALTH_TALK_AUDIO_URL_PREFIX` | empty | Only an audio file URL starting with this prefix is stored. While it is empty, no audio URL is stored. |

## Revisiting episode pages

A transcript can be published, and a speaker added or removed, on an episode's page with no change to the feed. So each run takes one seventh of the feed and also fetches the pages of its episodes the feed left unchanged, and seven completed runs cover them all. On the daily schedule, a change on a page reaches the entry within about a week.

- **Request budget:** one request for the feed, and two for each episode a run reads (its page, then its JSON form for the player guest list's names; one where the page names no speaker). A run reads each new or changed episode and at most a seventh of the existing ones, rounded up. With the 119 episodes in the feed on 2026-12-26, that is 17 revisits and so up to 34 requests a run, spaced by `source.pause_ms`.
- **What a revisit writes:** a transcript or speaker list that differs from the stored one. A page with no transcript or no speakers, or one that cannot be fetched, leaves the stored values as they are, and a speaker the page no longer links keeps the stored provider slug.
- **A withdrawn episode:** when an episode leaves the feed, the ones after it move to another seventh, so one of them can wait one extra rotation.
- **Manual runs:** a run from the dashboard or the command line revisits the next seventh too, and counts as one of the seven.

The slice the next run takes is kept in the site's cache. When the cache has none, the date picks it.

## Destination

| Key | Default | Effect |
| --- | --- | --- |
| `destination.collection` | `clinical_resources` | The collection episodes are stored in. |
| `destination.blueprint` | `audio` | The blueprint of each episode entry. |
| `destination.site` | `health` | The site the entries are on. |
| `destination.series` | `uams-health-talk` | The series term every episode is filed under. |

The add-on creates none of them.

## Speakers and safety

| Key | Environment variable | Default | Effect |
| --- | --- | --- | --- |
| `speaker_mappings.global` | none | `podcast_speaker_mappings` | The global set that maps a speaker name to a person. |
| `speaker_mappings.site` | none | `default` | The site the global set's values are read on. |
| `max_unpublish_per_run` | `HEALTH_TALK_MAX_UNPUBLISH` | `5` | A run that would unpublish more episodes than this stops and changes nothing. |

Speakers are resolved to entries of the collection the site's `people.collection` setting names, or `people` when it is unset.

## Example

```php
// config/uams_health_talk.php in the site
return [
    'schedule' => [
        'enabled' => true,
        'cron' => '0 5 * * *',
    ],
    'max_unpublish_per_run' => 3,
];
```

A site file that sets `schedule` must set both of its keys, because it replaces the add-on's `schedule` array whole.
