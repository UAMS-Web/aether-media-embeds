The site's Content-Security-Policy decides whether an embed renders. The add-on sets no policy and adds no header; the site lists these origins itself. A missing origin shows as a blank frame or a missing image, with a CSP violation in the browser console.

## By embed

| Embed | Directive | Origin | Why |
| --- | --- | --- | --- |
| YouTube video | `frame-src` | `https://www.youtube-nocookie.com` | The player frame. Statamic's `embed_url` modifier gives a YouTube link this host. |
| YouTube video, lite facade | `img-src` | `https://i.ytimg.com` | The thumbnail the [lite video facade](Lite-video-facade.md) shows before the player loads. |
| Vimeo video | `frame-src` | `https://player.vimeo.com` | The player frame. Statamic's `embed_url` modifier gives a Vimeo link this host. |
| Box.com video or audio file | `media-src` | `https://app.box.com` | The direct link (`/shared/static/...`) that the Box rules accept, played by a `<video>` or `<audio>` element. |
| Box.com video or audio file | `media-src` | `https://*.boxcloud.com` | Box normally answers a direct link with a redirect to a download host under `boxcloud.com`, and the policy checks the host each redirect lands on. Confirm the host with the check below: the add-on does not control where Box redirects. |

## Directives the add-on needs nothing in

- `script-src`: the lite video facade is bundled by the site's own build, so it loads from the site's origin. The players run their scripts inside their own frames, under their own policy.
- `connect-src`: the `rss_feed` tag, the three feed rules and the Health Talk sync fetch on the server, not in the browser.

## Checking a policy

Open a page with each kind of embed, with the browser's developer tools open, and play each one. A blocked origin is reported in the console with the directive that refused it. Add only the origin the report names, in the directive it names.
