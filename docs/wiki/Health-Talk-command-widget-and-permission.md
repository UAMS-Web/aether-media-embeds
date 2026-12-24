How the UAMS Health Talk sync is started, and who may start it from the Control Panel. Every name here is the one the UAMS site used before the add-on, so role grants and the dashboard configuration carry over.

## Console command

| Name | Effect | Exit status |
| --- | --- | --- |
| `podcasts:sync-health-talk` | Runs one sync in the foreground and prints its summary. | `0` when the run completed; `1` when it stopped and changed nothing, with the reason printed. |

Only one sync runs at a time: a second run started while one holds its lock stops with *Another UAMS Health Talk sync is already running.*

## Schedule

The add-on schedules the `SyncHealthTalkEpisodes` job at `schedule.cron` (`30 4 * * *` by default) while `schedule.enabled` is true and `source.feed_url` is set. See [Health Talk configuration](Health-Talk-configuration.md).

## Dashboard widget

| Handle | Shows | Shown to |
| --- | --- | --- |
| `health_talk_sync` | The number of episodes the last completed run deferred, the speaker names waiting on a mapping, a **Map speakers** link, a **Run sync now** button, and the reason the latest run stopped, if it did. | Users holding the permission below. |

Add it to `widgets` in the site's `config/statamic/cp.php`. Its title is *UAMS Health Talk*; a `title` in its configuration replaces it:

```php
'widgets' => [
    ['type' => 'health_talk_sync', 'title' => 'Podcast backlog'],
],
```

The site can override the widget's view at `resources/views/vendor/aether-media-embeds/widgets/health_talk_sync.blade.php`.

## Control Panel route

| Name | Method and path | Effect |
| --- | --- | --- |
| `statamic.cp.health-talk.sync` | `POST cp/podcasts/health-talk/sync` | Starts the sync after the response, then returns to the page with *The UAMS Health Talk sync has started. Reload the dashboard in a minute to see its result.* |

The path starts with the site's Control Panel route, `cp` by default.

## Permission

| Handle | Group | Label | Grants |
| --- | --- | --- | --- |
| `run uams health talk sync` | Podcasts | Run the UAMS Health Talk sync | Seeing the widget and starting the sync from it. Without it, the route refuses the request: a JSON request answers `403`, and a page request returns with *This action is unauthorized.* |
