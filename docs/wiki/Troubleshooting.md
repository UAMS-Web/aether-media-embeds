One entry per symptom, as you meet it: the message or behavior, its cause, and the fix.

- [The sync stops with "The UAMS Health Talk source is not configured"](#the-sync-stops-with-the-uams-health-talk-source-is-not-configured)
- [The sync never runs on its own](#the-sync-never-runs-on-its-own)
- [The sync stops with "The run would unpublish ... over the limit"](#the-sync-stops-with-the-run-would-unpublish--over-the-limit)
- [The sync stops with "The speaker mapping global set does not exist"](#the-sync-stops-with-the-speaker-mapping-global-set-does-not-exist)
- [Episodes are missing although the feed lists them](#episodes-are-missing-although-the-feed-lists-them)
- [The dashboard widget is empty](#the-dashboard-widget-is-empty)
- [Fixed](#fixed)

## The sync stops with "The UAMS Health Talk source is not configured"

`php artisan podcasts:sync-health-talk` exits with an error, the widget names the failure, and the log holds:

```text
local.ERROR: UAMS Health Talk sync aborted; no entries were changed. {"reason":"The UAMS Health Talk source is not configured: set HEALTH_TALK_FEED_URL."}
```

**Cause:** the add-on ships no feed address, and the variable the message names is unset.

**Fix:** set it in the environment, as in [Your first Health Talk sync](Your-first-Health-Talk-sync.md), and run the sync again. Nothing was changed by the failed run.

## The sync never runs on its own

Running the command by hand works, but no nightly run happens.

**Cause:** the add-on schedules the sync only while `HEALTH_TALK_SYNC_ENABLED` is true and `HEALTH_TALK_FEED_URL` is set, and only on a site whose scheduler runs.

**Fix:** check both variables, and that `php artisan schedule:list` lists the `SyncHealthTalkEpisodes` job. If it is listed, make sure `php artisan schedule:run` runs every minute on the server.

## The sync stops with "The run would unpublish ... over the limit"

The command exits with an error such as:

```text
The run would unpublish 12 UAMS Health Talk episodes, over the limit of 5; nothing was changed.
```

**Cause:** more published episodes disappeared from the feed than `max_unpublish_per_run` allows. Episodes are withdrawn one clinician at a time, so a larger drop usually means the feed came back truncated or broken.

**Fix:** open the feed and compare it with the site. If the feed is broken, wait for it to recover; the next run proceeds on its own. If the withdrawals are real, raise `HEALTH_TALK_MAX_UNPUBLISH` for one run and set it back afterward.

## The sync stops with "The speaker mapping global set does not exist"

**Cause:** the global set named by `speaker_mappings.global` (by default `podcast_speaker_mappings`) does not exist, so the sync has nowhere to record a speaker it cannot resolve.

**Fix:** create the global set with that handle in the Control Panel. The add-on serves its blueprint, so the set has its fields as soon as it exists.

## Episodes are missing although the feed lists them

The command's summary reports episodes deferred, for example `3 deferred on 2 unmapped speakers`.

**Cause:** each of those episodes has a speaker the sync could not match to a person, and an episode is never published with a missing credit.

**Fix:** map the speakers, as in [Mapping Health Talk speakers](Mapping-Health-Talk-speakers.md), and run the sync again.

## The command says guest-list names could not be paired

The command prints `Guest-list names could not be paired with the speakers of: <episode ids>.`

**Cause:** for each of those episodes, the player guest list's names and the speakers on the episode page differ in number, or a pair does not share a last name. Only the page's spelling matches a mapping row there.

**Fix:** map the speaker in the page's spelling, as in [Mapping Health Talk speakers](Mapping-Health-Talk-speakers.md), or have the episode's names corrected at the podcast provider.

## The dashboard widget is empty

The UAMS Health Talk widget is on the dashboard but shows nothing: no backlog and no **Run sync now** button.

**Cause:** the signed-in user does not hold the `run uams health talk sync` permission.

**Fix:** grant it to the user's role, under *Podcasts* in the Control Panel's roles screen.

## Fixed

Problems fixed in a release stay here, with the release that fixed them, instead of being deleted. None yet.
