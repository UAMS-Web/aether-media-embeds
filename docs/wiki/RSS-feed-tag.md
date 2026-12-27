Reads an RSS or Atom feed and lists its items.

```antlers
{{ rss_feed url="https://example.com/feed.xml" limit="5" as="items" }}
    {{ items }}
        <li>{{ title | sanitize }}, {{ date }}</li>
    {{ /items }}
{{ /rss_feed }}
```

`as` names the variable that holds the items. Without it the tag loops over the items itself, so the fields go directly inside the tag pair, with no inner pair. Each item has `title`, `permalink`, `date`, `author` and `description`. The values come from the remote feed as written, so escape them where they are output; `permalink` can carry any scheme, `javascript:` included, so check its scheme before using it as a link. `limit` (or `items_to_show`) caps the items at 10 by default, and `excerpt_limit` (or `excerpt_char_limit`) shortens `description`. The tag only fetches `http` and `https` URLs, through the same outbound guard as the rules, and returns no items when the fetch fails.

The parsed items are cached for `rss_feed.cache_ttl_seconds`, set by `RSS_FEED_CACHE_TTL` (default 300). Zero or a negative value turns the cache off, so each render fetches the feed.

The `feed_url`, `rss_feed_url` and `atom_feed_url` rules check a feed address an editor enters before the tag reads it: see [Validation rules and modifier](Validation-rules-and-modifier.md). Neither the tag nor the rules need a Content-Security-Policy entry, because the server fetches the feed, not the browser: see [Content-Security-Policy origins](Content-Security-Policy-origins.md).
