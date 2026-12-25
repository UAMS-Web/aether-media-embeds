Aether Media Embeds is a Statamic add-on for the video and audio embed support of UAMS sites. It validates video and audio links in blueprints, gives templates the MIME type of a Box.com direct link, ships the lite-YouTube facade, and keeps the UAMS Health Talk podcast's episodes in step with the podcast's feed.

This wiki holds the walkthrough, the task guides, the reference and troubleshooting. The [README](https://github.com/UAMS-Web/aether-media-embeds#readme) keeps the overview.

## Getting started

- [Installation](Installation.md): add the package to a Statamic site and turn on the parts it uses.
- [Your first Health Talk sync](Your-first-Health-Talk-sync.md): configure the feed, run the sync and read its result on the dashboard.

## Guides

- [Mapping Health Talk speakers](Mapping-Health-Talk-speakers.md): release the episodes a sync deferred by mapping their speakers.
- [Validating video and audio links](Validating-video-and-audio-links.md): add a rule to a blueprint field and render a Box.com link.
- [Lite video facade](Lite-video-facade.md): register the YouTube thumbnail-and-play-button component.
- [Content-Security-Policy origins](Content-Security-Policy-origins.md): the origins a site's policy must allow for each embed.

## Troubleshooting

- [Troubleshooting](Troubleshooting.md): one entry per symptom, with its cause and fix.

## Reference

- [Health Talk configuration](Health-Talk-configuration.md): every `uams_health_talk` setting and its environment variable.
- [Health Talk command, widget and permission](Health-Talk-command-widget-and-permission.md): the console command, the schedule, the dashboard widget, its route and its permission.
- [Validation rules and modifier](Validation-rules-and-modifier.md): the nine URL rules, their messages, and `box_mime`.
- [The `rss_feed` tag](RSS-feed-tag.md): its parameters, its items, and its cache.
- [Stable handles](Stable-handles.md): every name a site may depend on, checked against the code by a test.

## Project

- [Project](Project.md): where the add-on is developed and how to report a problem.
