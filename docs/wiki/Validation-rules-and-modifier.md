The rules a blueprint field's **Validation** setting can name, the Antlers modifier for Box.com direct links, and the `rss_feed` tag. The names are the ones the UAMS site registered before the add-on.

## Validation rules

| Rule | Accepts | Message key |
| --- | --- | --- |
| `youtube_url` | A YouTube watch or short link (`https://www.youtube.com/watch?v=VIDEO_ID`, `https://youtu.be/VIDEO_ID`). | `validation.url_video.youtube` |
| `vimeo_url` | A Vimeo link (`https://vimeo.com/VIDEO_ID`). | `validation.url_video.vimeo` |
| `uams_video_url` | Any of the above, or a Box.com direct link to a video file. | `validation.url_video.uams` |
| `box_shared_static_url` | A Box.com HTTPS direct link under `/shared/static/` whose extension maps to a known MIME type. | `validation.url_box_shared_static.base` |
| `box_shared_static_video_url` | The same, with a video extension. | `validation.url_box_shared_static.video` |
| `box_shared_static_audio_url` | The same, with an audio extension. | `validation.url_box_shared_static.audio` |
| `atom_feed_url` | A URL that serves an Atom feed: a `<feed>` root in the Atom namespace with `<title>`, `<id>` and `<updated>`. | `validation.url_feed.atom.*` |
| `rss_feed_url` | A URL that serves an RSS feed: RSS 2.0 with a `<channel>` holding `<title>` and `<link>`, or RSS 1.0 with a `<channel>` or an `<item>`. | `validation.url_feed.rss.*` |
| `feed_url` | A URL that passes either of the two rules above. | `validation.url_feed.valid` |

Each message key is in the `statamic` namespace. A site that defines the key in its own language files keeps its message; the add-on's is used only where the site has none.

The three feed rules fetch the URL when the entry is saved. They refuse a private, loopback or link-local address before any request, through the outbound guard of `uams-web/aether-shared`. A body that is not XML fails with `validation.xml_valid`, and a value that is not a URL with `validation.url`.

## The `box_mime` modifier

Returns the MIME type of a Box.com direct link from its file extension, or an empty string for any other value.

```antlers
<source src="{{ audio_url }}" type="{{ audio_url | box_mime }}">
```

For `https://app.box.com/shared/static/example.mp4` it returns `video/mp4`.

## The `rss_feed` tag

Reads an RSS or Atom feed and lists its items.

```antlers
{{ rss_feed url="https://example.com/feed.xml" limit="5" }}
    {{ items }}
        <li>{{ title | sanitize }}, {{ date }}</li>
    {{ /items }}
{{ /rss_feed }}
```

Each item has `title`, `permalink`, `date`, `author` and `description`. The values come from the remote feed as written, so escape them where they are output; `permalink` can carry any scheme, `javascript:` included, so check its scheme before using it as a link. `limit` (or `items_to_show`) caps the items at 10 by default, and `excerpt_limit` (or `excerpt_char_limit`) shortens `description`. The tag only fetches `http` and `https` URLs, through the same outbound guard as the rules, and returns no items when the fetch fails.

The parsed items are cached for `rss_feed.cache_ttl_seconds`, set by `RSS_FEED_CACHE_TTL` (default 300). Zero or a negative value turns the cache off, so each render fetches the feed.
