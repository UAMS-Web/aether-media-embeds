By the end of this page the UAMS Health Talk episodes will be `audio` entries on the site, the sync will run every night, and the dashboard will show what it could not import yet.

It assumes the add-on is installed (see [Installation (README)](https://github.com/UAMS-Web/aether-media-embeds#installation)) in a site that already has the destination the sync writes to: by default the `clinical_resources` collection with its `audio` blueprint on the `health` site, the `uams-health-talk` term of the `audio_series` taxonomy, a `people` collection, and a `podcast_speaker_mappings` global set. The add-on creates none of these; it serves the global set's blueprint until the site keeps its own.

## 1. Point the sync at the feed

Set the feed's addresses in the environment:

```bash
HEALTH_TALK_FEED_URL=<the podcast's RSS feed URL>
HEALTH_TALK_ITEM_URL=<an episode page URL, with %s where the episode id goes>
HEALTH_TALK_AUDIO_URL_PREFIX=<the URL prefix every episode's audio file starts with>
```

Until `HEALTH_TALK_FEED_URL` and `HEALTH_TALK_ITEM_URL` are set, a run stops before making a request and says which one is missing. An episode whose audio file is outside `HEALTH_TALK_AUDIO_URL_PREFIX` is stored without one.

## 2. Run the sync once

```bash
php artisan podcasts:sync-health-talk
```

A first run fetches one episode page per episode, half a second apart by default, so it takes minutes. It ends with one line:

```text
120 feed items: 117 created, 0 updated, 0 unpublished, 0 re-published, 3 deferred on 2 unmapped speakers, 0 item pages failed.
```

The created episodes are `audio` entries now. A deferred episode has a speaker the sync could not match to a `people` entry, so it is held back rather than published with a missing credit.

## 3. Add the widget to the dashboard

List the widget in the site's `config/statamic/cp.php`:

```php
'widgets' => [
    'health_talk_sync',
],
```

The dashboard now shows how many episodes the last run deferred, the speaker names still waiting on a mapping, a link to the mapping global set and a **Run sync now** button.

**Note:** the widget shows only to users who hold the `run uams health talk sync` permission. Super users hold it; grant it to a role under *Podcasts* in the Control Panel's roles screen.

## 4. Leave it to the schedule

The add-on schedules the same sync daily at `30 4 * * *`, on the site's own scheduler (`php artisan schedule:run` every minute, as Laravel expects). Nothing else is needed.

## Go further

- [Mapping Health Talk speakers](Mapping-Health-Talk-speakers.md): release the deferred episodes.
- [Health Talk configuration](Health-Talk-configuration.md): change the time, the destination or the unpublish limit.
