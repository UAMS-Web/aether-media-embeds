The dashboard widget lists speaker names the sync could not resolve, and their episodes are held back until each name is mapped.

## Steps

1. On the dashboard, select **Map speakers** in the UAMS Health Talk widget. It opens the `podcast_speaker_mappings` global set, which has one row for every name the sync could not resolve, set to *Not yet mapped*.
2. In a row, set **Resolution** to *People entry* and choose the person, or to *No entry expected* for a speaker who has no profile on the site. The name in the row is matched exactly, credentials and punctuation included, so two spellings of one person each keep their own row.
3. Save the global set.
4. Select **Run sync now** on the dashboard, or wait for the nightly run. The button starts the sync after the page answers; reload the dashboard in a minute to see the result.

An episode is imported once every one of its speakers is mapped or marked *No entry expected*. A speaker marked *No entry expected* is left uncredited. Changing a mapping later updates the credits of the episodes already imported, on the next run.

A person's public visibility level (the `visibility_level` field `uams-web/aether-people` adds to people entries) decides how they are credited. A person at *Withheld* is never credited, whether a row maps them or the episode page links their profile: the episode imports with that speaker left uncredited, as if the row said *No entry expected*. A person who chooses *Withheld* later loses the credit on the next run. At *Listed* and *References only* the person is credited, and their name shows without a link because they have no profile page.

## Reference

- [Health Talk configuration](Health-Talk-configuration.md): `speaker_mappings.global` and `speaker_mappings.site`, and the `people.collection` setting speakers are resolved in.
- [Health Talk command, widget and permission](Health-Talk-command-widget-and-permission.md): the **Run sync now** button's route and the permission it checks.
