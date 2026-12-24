The rules a blueprint field's **Validation** setting can name, and the Antlers modifier for Box.com direct links. The names are the ones the UAMS site registered before the add-on.

## Validation rules

| Rule | Accepts | Message key |
| --- | --- | --- |
| `youtube_url` | A YouTube watch or short link (`https://www.youtube.com/watch?v=VIDEO_ID`, `https://youtu.be/VIDEO_ID`). | `validation.url_video.youtube` |
| `vimeo_url` | A Vimeo link (`https://vimeo.com/VIDEO_ID`). | `validation.url_video.vimeo` |
| `uams_video_url` | Any of the above, or a Box.com direct link to a video file. | `validation.url_video.uams` |
| `box_shared_static_url` | A Box.com HTTPS direct link under `/shared/static/` whose extension maps to a known MIME type. | `validation.url_box_shared_static.base` |
| `box_shared_static_video_url` | The same, with a video extension. | `validation.url_box_shared_static.video` |
| `box_shared_static_audio_url` | The same, with an audio extension. | `validation.url_box_shared_static.audio` |

Each message key is in the `statamic` namespace. A site that defines the key in its own language files keeps its message; the add-on's is used only where the site has none.

## The `box_mime` modifier

Returns the MIME type of a Box.com direct link from its file extension, or an empty string for any other value.

```antlers
<source src="{{ audio_url }}" type="{{ audio_url | box_mime }}">
```

For `https://app.box.com/shared/static/example.mp4` it returns `video/mp4`.
