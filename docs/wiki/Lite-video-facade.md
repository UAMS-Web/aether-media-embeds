The lite video facade shows a YouTube video's thumbnail and an accessible play button instead of the player, and swaps the player in when a visitor activates it. A page with several videos then loads no player until one is played.

## Register the component

The add-on ships `resources/frontend/lite-video.js`, which exports `registerLiteVideo(Alpine)`. It registers the Alpine component `liteVideo`. Import it in the site's front-end script and call it before `Alpine.start()`:

```js
import { registerLiteVideo } from '../../vendor/uams-web/aether-media-embeds/resources/frontend/lite-video.js';

registerLiteVideo(Alpine);
```

The path is relative to a script in the site's `resources/js/`. The site's build bundles the file, so no script loads from another origin.

## The markup it expects

The component runs on a wrapper with `x-data="liteVideo"` and a `data-video-url` attribute holding the video's link. It reads the video id from YouTube watch, short and embed URLs, and derives no id and no thumbnail from a link it does not recognize.

The component never sets the player's `src`. The site's template renders the player `iframe` (class `lite-video__player`) with its `src` already set, and the component only reveals it. That is what lets the component work under `@alpinejs/csp`, which cannot touch an `iframe`. Give the template a `<noscript>` player too, so a page without JavaScript still plays the video.

## Where the player's name comes from

A screen reader announces the player and the play button by name. The add-on's own video view takes that name from the video's title, then from its caption, and otherwise names the player `Video` and the button `Play video`. **Simple Embed** has no title field, so give the video a caption that says which video it is. The view names Vimeo and Box players the same way.

## The frame around a YouTube video

The add-on's video view puts a YouTube video in the frame the WordPress Lyte player printed: a `figure` with the classes `wp-block-embed-youtube`, `wp-block-embed`, `is-type-video`, `is-provider-youtube` and `lyte-align` (plus the alignment class), and a `lyte-wrapper` element whose `title` is the video's title around the facade. Only the outer shape matches: the facade, its script and its play button are the add-on's own, and no VideoObject data is printed. Vimeo and Box videos keep their own markup.

## What it loads

- The thumbnail, from `https://i.ytimg.com/vi/<id>/hqdefault.jpg`.
- The player, from the `src` the template renders. Statamic's `embed_url` modifier gives a YouTube link as `https://www.youtube-nocookie.com/embed/<id>`.

Both origins must be allowed by the site's Content-Security-Policy: see [Content-Security-Policy origins](Content-Security-Policy-origins.md).
