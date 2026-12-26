# Specification: UAMS Health Talk podcast source and mapping

This document records what the UAMS Health Talk feed and its item pages supply, how the add-on reads them, and how an episode maps onto the Statamic `audio` content model. It holds the source and mapping sections of the UAMS site's specification (`docs/specs/uams-health-talk-podcast.md` in `UAMS-Web/uams-statamic`), with the endpoint addresses replaced by the settings that hold them and the people's names in its examples replaced by made-up ones.

The figures below were measured against the live source on 2026-07-31. They are dated because the catalog grows by roughly one episode a month.

## The two endpoints

Two public, unauthenticated endpoints carry everything. The add-on ships neither address. Each is set in the environment, or in a host `config/uams_health_talk.php`:

| Source | Setting | Variable | Verified |
| --- | --- | --- | --- |
| RSS feed | `uams_health_talk.source.feed_url` | `HEALTH_TALK_FEED_URL` | 200, 251,958 bytes, 114 items |
| Per-episode page | `uams_health_talk.source.item_url`, with `%s` for the item's `<customid>` | `HEALTH_TALK_ITEM_URL` | 200 on all 114 |

The per-episode page is the one the public site's player widget loads, which is why it needs no credentials. `HealthTalkClient` raises `HealthTalkSourceException` naming the variable while either is unset, and makes no request.

Two more settings govern the reads. `HEALTH_TALK_TIMEOUT` (`source.timeout`, default 30) is the seconds before a request is abandoned. `HEALTH_TALK_PAUSE_MS` (`source.pause_ms`, default 500) spaces item-page requests, since a first run fetches one page per episode. `HEALTH_TALK_AUDIO_URL_PREFIX` (`source.audio_url_prefix`) is the only prefix an enclosure URL may start with to be stored, because the URL is later rendered as a player source. While it is unset, no enclosure is stored.

## The feed

The complete per-item element vocabulary:

`title` · `link` · `guid` · `customid` · `k2_itemid` · `pubDate` · `itunes:author` · `description` · `itunes:summary` · `category` · `itunes:keywords` · `itunes:duration` · `podcast:transcript` · `enclosure`

Notes that matter to a consumer:

- **`customid` and `k2_itemid` are the same value** (for example `69184`): the vendor's item id. It is the only stable primary key, and it joins the feed to the item page, the player embed, and the site's `?segitem=` deep links. `HealthTalkFeedParser` skips an item without one, since it could never be matched to its entry again, and keeps the first of a repeated id.
- **`guid`** is a `…/uams/item/<id>-<slug>` address with `isPermaLink="false"`: an identifier, not a resolvable URL.
- **`link`** is the live page on the public site, which makes existing site links to episodes resolvable against the feed.
- **`description` and `itunes:summary` are byte-identical**, both HTML: a leading `<a><img>` thumbnail anchor followed by the show-notes paragraphs. The parser strips the leading anchor to obtain clean show notes.
- **`category` carries the client name**, not a topic: a tenancy marker in a multi-client system, useless as taxonomy. Topics live in `itunes:keywords`, hyphenated when multi-word.
- **`enclosure`** is always `type="audio/mpeg"`, pointing at `…/download/<customid>/<client folder>/uams<N>.mp3`.
- **`pubDate`** is RFC 2822. The parser reads that form only, so an empty or relative value reads as no date rather than as now or a future date.

**Absent, and deliberately noted:** `itunes:episode`, `itunes:season`, `itunes:episodeType`, per-item `itunes:image`, `podcast:medium`, `podcast:person`, `podcast:alternateEnclosure`, and `content:encoded`. The `content` namespace is declared on the root element and never used.

The parser reads the XML with network access disabled and without entity substitution, so a hostile feed cannot make it read local files or reach other hosts.

### Transcripts in the feed

Ten episodes, `109` to `118` (everything published since 2026-01-05), carry three `podcast:transcript` elements each, correctly typed:

```xml
<podcast:transcript url=".../uams118_captions.vtt"          type="text/vtt"         language="en-US" rel="captions" />
<podcast:transcript url=".../uams118_transcription.txt"     type="text/plain"       language="en-US" />
<podcast:transcript url=".../uams118_transcription.json"    type="application/json" language="en-US" />
```

This is a platform feature with a clean start date, not a partial backfill. The add-on does not read these yet; the item page's rendered transcript covers every episode.

## The public item pages

Each item page carries, for all 114 episodes:

- **`Featured Speaker(s)`**: 105 distinct people, each with a biography paragraph. Six episodes are panels, using the plural label with `|`-delimited names in an `<h6>` (for example `Morgan Reyes, MD | Casey Holt, M.D`). Name strings are dirty; note the missing trailing period. `HealthTalkItemPageParser` keeps each name exactly as the page spells it, because it is the key a speaker mapping row matches on.
- **A rendered `Transcription:` section**: full text with `(Host)` and `(Guest)` speaker labels, median about 10,900 characters (min 4,848, max 22,844). Present on 111 of 114; eps `037` and `038` have none and ep `004` has a 237-character stub. The parser returns it without its own heading and the repeated episode title.
- **A `uamshealth.com/provider/<slug>/` link on 45 of 114** episodes (40 distinct providers), which is a slug-level join key into the migrated `people` collection. On a panel, the link text names its speaker (`Learn more about Morgan Reyes, MD`), so the parser credits a slug only to the speaker its link text names, never to the panel as a whole. A provider link inside the transcript is ignored.

Host identity is unreliable in the transcript speaker labels: one episode names the host in full, another by first name only.

## Field mapping onto the `audio` blueprint

Target fields are the episode group on the [`posts/audio.yaml`](https://github.com/UAMS-Web/aether-posts/blob/2595e36707965f35d95bb66902b5111823a82668/resources/collection-blueprints/posts/audio.yaml) blueprint (`aether-posts`) and the [`clinical_resources/audio.yaml`](https://github.com/UAMS-Web/aether-clinical/blob/3d8ab2e1a349a6b0c41a0e9d92c2c7750bece43a/resources/collection-blueprints/clinical_resources/audio.yaml) blueprint (`aether-clinical`), which the site served itself when its specification was written, gated on the `series` term's `subtype` containing `podcast` (UAMS-Web/uams-statamic-archive#1611).

| Field | Source | Coverage |
| --- | --- | --- |
| `show_notes` | feed `<description>`, leading `<a><img>` stripped | 114/114 |
| `episode_duration` | feed `<itunes:duration>` (`HH:MM:SS`) | 114/114 |
| `episode_number` | **derived** from `<enclosure url>`: `uams118.mp3` | 113/114 |
| `podcast_credits` | item page `Featured Speaker(s)`, `href` → `people` | 114/114 |
| `episode_transcript` | item page `Transcription:` | 111/114 |
| `season_number` | none | **cannot be mapped** |

- **`season_number` cannot be mapped, and is not missing.** The channel is `episodic`, no item carries `<itunes:season>`, and numbering is flat 001 to 118. It is left empty by design, not tracked as a gap.
- **`episode_number` has no field in the source.** It is parsed from the enclosure filename. One item yields nothing: `uams016bpd.mp3` (item `41530`), a Physician BioPod variant.
- Durations range 81 s to 1,298 s, mean 706 s.

### Resolving credits to `people`

`podcast_credits` resolves through `uamsweb_post_creator_roles_audio` to `creator_person`, an **entries relationship into `people`**, not free text. A guest who cannot be resolved to an entry therefore cannot be stored at all, and the episode is created with empty credits.

| Group | Episodes | Resolution |
| --- | --- | --- |
| Carries a `provider/<slug>/` link | 45 | Slug join, reliable |
| No link, speaker is a physician | part of 69 | A speaker mapping row; the profile almost certainly exists |
| No link, speaker is non-physician staff | part of 69 | A speaker mapping row; a `people` entry may never exist |

The 69 link-less episodes carry 66 distinct speakers. The resolution is tracked on UAMS-Web/uams-statamic-archive#1803.

## Reconciling with the feed

An episode leaves the published set only by disappearing from the feed, with no tombstone and no notification. So the episode sync reconciles on a schedule: it creates new episodes, updates changed ones, unpublishes entries whose id has left the feed, and re-publishes those that return. Episodes are read from the feed, never from any other inventory of the catalog.

An item page can change with no change to its feed item, so each run also fetches again the pages of the unchanged episodes in one seventh of the feed: every seventh id in id order, the next seventh on each completed run. A transcript or speaker list that differs replaces the stored one; an empty or failed page replaces nothing (UAMS-Web/aether-media-embeds#49, decided on UAMS-Web/uams-statamic#221).

## References

- UAMS-Web/uams-statamic-archive#1803: the episode sync; UAMS-Web/uams-statamic-archive#1611: the `audio_series` `subtype` model; UAMS-Web/uams-statamic-archive#1487: `PodcastEpisode` and `PodcastSeries` JSON-LD.
- Podcast Namespace 1.0: [`alternate-enclosure`](https://github.com/Podcastindex-org/podcast-namespace/blob/main/docs/tags/alternate-enclosure.md), [`source`](https://github.com/Podcastindex-org/podcast-namespace/blob/main/docs/tags/source.md), [`person`](https://github.com/Podcastindex-org/podcast-namespace/blob/main/docs/tags/person.md), [`episode`](https://github.com/Podcastindex-org/podcast-namespace/blob/main/docs/tags/episode.md), [`transcript`](https://github.com/Podcastindex-org/podcast-namespace/blob/main/docs/tags/transcript.md), [`medium`](https://github.com/Podcastindex-org/podcast-namespace/blob/main/docs/tags/medium.md).
