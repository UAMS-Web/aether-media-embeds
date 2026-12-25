# Decision log

The canonical record of **why** this repository is the way it is: the reasoning and the **rejected alternatives** behind decisions that have closed. It is the guard against silently relitigating a settled decision.

**Consult it before acting.** Before proposing a change, reopening a question, or picking an approach, check here first: the path under consideration may already be a decided-and-recorded one, or an explicitly rejected one. If it is, follow the record (or make the case to revisit it); do not quietly re-decide.

**When a seam closes, record the verdict in both places.** Capture the *what*, *why* and rejected alternatives **here** (the cross-ticket index) **and** in the GitHub issue's `## Decision` section (the per-ticket record), keeping the two in sync. This file does not replace the issue tracker, which stays the system of record for a single ticket's status.

See the [`design-decision-forks`](../.claude/rules/design-decision-forks.md) rule for how a fork is surfaced and driven to resolution before its verdict lands here.

## How to add an entry

Oldest first, one entry per closed decision, so **a new entry is appended to the end of the file**. Keep it terse; the issue carries the depth. Each entry is preceded by exactly one blank line, which `.claude/skills/decision-log/scripts/check-decision-log-order.mjs` enforces along with the date order. The file is marked `merge=union` in `.gitattributes`, so two branches that each append an entry merge without a conflict.

```markdown
## YYYY-MM-DD: <short decision title> (<#issue or area>)

**Decision.** <what was decided, in a sentence or two>

**Why.** <the reasoning that settled it>

**Rejected.** <the alternatives considered, and why each lost>

**Companion.** <link to the GitHub issue holding the full reasoning>
```

---

## 2026-10-14: Started from the add-on template (repository setup)

**Decision.** This repository started from `UAMS-Web/statamic-addon-template`. It starts with the template's copy of the synced files, which gets no updates until the repository is added to the sync in `UAMS-Web/uams-claude-skills`. It has no `LICENSE`, and `composer.json` has no `license` field.

**Why.** The template is itself a sync target (`UAMS-Web/uams-claude-skills#466`), so "Use this template" copies what its last sync left, and the first sync of the new repository brings those copies up to date. The license waits on the general decision from UAMS legal in `UAMS-Web/uams-statamic#261`.

**Rejected.** Copying a license from an existing add-on: legal has not decided which license applies.

**Companion.** `UAMS-Web/uams-statamic#261`.

## 2026-12-05: A template repository skips the wiki currency check (#134)

**Decision.** `publish-wiki.yml` runs `check-wiki-current.mjs` before publishing, except where `github.event.repository.is_template` is true.

**Why.** The template's `docs/wiki/` pages are skeletons that hold placeholder text on purpose, so the check would fail every publish there. A generated repository is not a template, so its copy of the workflow runs the check with no edit. If the field were ever absent from the event, the check would run, which fails the publish and leaves the wiki as it was.

**Rejected.** A condition on the repository name: a rename of the template's name through a generated repository's files could carry the skip into it. Filling in the skeletons so that they pass: the placeholder text is what an add-on replaces. Removing the step from the template's copy: the add-ons would not inherit it.

**Companion.** `UAMS-Web/statamic-addon-template#134`.

## 2026-12-14: The `statamic/cms` floor is `^6.43.2` (#197)

**Decision.** `composer.json` requires `statamic/cms` `^6.43.2`, as every repository of the organization does.

**Why.** `uams-web/patches-statamic-cms` pins an exact 6.43 release and the version in use is 6.43 or later. Under `^6.35`, only the `Compatibility (lowest statamic/cms)` job installed the older releases, resolving to the oldest one the constraint allowed; every other job and `composer.lock` ran 6.43.

**Rejected.** Keeping `^6.35`: it promised compatibility with 6.35 through 6.42, which only the lowest-version job installed and no site of the organization runs, while the patched and deployed releases are 6.43 or later.

**Companion.** `UAMS-Web/statamic-addon-template#197`.

## 2026-12-14: Pest also runs on Windows (#201)

**Decision.** The chain's `pest` job runs on `windows-latest` as well as `ubuntu-latest` (`windows-jobs: pest`). No job runs on macOS, and every other job stays on Linux. Add-ons already generated from the template keep their own workflow.

**Why.** Two failures of parallel Pest workers happen only on Windows (`UAMS-Web/aether-logo-list#89`, `UAMS-Web/aether-multisite-forms#126`), and Ubuntu cannot reproduce either.

**Rejected.** Linux only, which leaves both guards untested where they matter. Windows and macOS legs: no failure that only macOS shows is on record.

**Companion.** `UAMS-Web/statamic-addon-template#201`.

## 2026-12-23: The video and audio embed work is its own add-on, `aether-media-embeds` (UAMS-Web/aether-media-embeds#1)

**Decision.** This repository is the home of the video and audio embed support the UAMS site holds today: the video and audio URL rules, RSS feed reading, the lite-YouTube facade and the UAMS Health Talk podcast episode sync, which move here from the site in slices. It started from `UAMS-Web/statamic-addon-template` at `1c96701`, with no `LICENSE` yet. Its namespace is `UAMSWeb\Aether\MediaEmbeds` and its package `uams-web/aether-media-embeds`.

**Why.** The code is not specific to one site, and an add-on gives it a home that a site requires rather than carries.

**Rejected.** Keeping the code in the site, which leaves it unavailable to any other site.

**Companion.** `UAMS-Web/aether-media-embeds#1`.

## 2026-12-23: The add-on is MIT licensed, ahead of UAMS legal's decision

**Decision.** `aether-media-embeds` is MIT licensed: a `LICENSE` file with the MIT text, copyright 2026 UAMS Web Services (the `authors` entry in `composer.json`), and `"license": "MIT"` in `composer.json`. The README's License section names it and links the file, and `tests/Unit/ReadmeTest.php` and `tests/Unit/SubmissionReadinessTest.php` pin both.

**Why.** Josh ruled on 2026-12-23 that the Aether add-ons are MIT licensed, and a public package needs a declared license. The file can change if UAMS legal decides otherwise in `UAMS-Web/uams-statamic#261`, which no longer gates this.

**Rejected.** Waiting for UAMS legal before declaring a license.

**Companion.** `UAMS-Web/aether-media-embeds#22`.

## 2026-12-23: The video, audio and RSS page-builder sets move into this add-on (#11)

**Decision.** The YouTube, Vimeo, Box and audio Bard sets, their views and the full-segment transcript partial, and the RSS block move here from `UAMS-Web/aether-page-builder`, registered through its `BlockRegistry` under the set and block handles they have today (`youtube`, `vimeo`, `box`, `audio`, `uamsweb_block_rss`), so no stored content changes. Of the six media fieldsets in `UAMS-Web/aether-shared`, the four only the media sets use move here too: `uamsweb_video_caption`, `uamsweb_post_video_segment`, `uamsweb_post_creator_video` and `uamsweb_post_creator_roles_video`. `uamsweb_common_video` and `uamsweb_audio_segment_local_file` stay in `aether-shared`. The four fieldsets land here before `aether-shared` removes its copies. The sets cannot land ahead of their removal from `aether-page-builder`, because its `BlockRegistry` throws when a handle is registered again with a different fieldset, so the two releases reach a site together.

**Why.** The sets render through the rules, modifier, tag and facade this add-on already holds, so the feature lives in one repository. A fieldset is referenced with its package's prefix (`aether-shared::uamsweb_video_caption`), and Statamic maps each prefix to one directory, so a moved fieldset's references change in every blueprint that imports it. The four that move are imported only by the media sets and by the site's own video-segment fieldsets. The two that stay are also imported by `aether-posts`, `aether-clinical` and `aether-people`, which would otherwise have to require this add-on for a common video field.

**Rejected.** Leaving the sets in `aether-page-builder` (option A), which keeps one feature split across repositories. Moving only the RSS block (option C), which leaves the video and audio sets apart from the code they call. Moving all six `aether-shared` fieldsets, which makes three unrelated add-ons depend on this one. Moving none of them, which leaves the caption and segment fieldsets apart from their only users.

**Companion.** `UAMS-Web/aether-media-embeds#11`.
