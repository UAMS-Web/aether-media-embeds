An editor pastes a video or audio link into a blueprint field, and the field should refuse anything the site's player cannot play.

## Steps

1. In the blueprint editor, open the field and add one of the add-on's rules to its **Validation** rules, for example `uams_video_url` for a field that takes YouTube, Vimeo or a Box.com video. In a blueprint file:

   ```yaml
   handle: video_url
   field:
     type: text
     validate:
       - uams_video_url
   ```

2. Save a value that does not fit. The field shows the rule's message, for example *The value must be a valid Vimeo video URL in the format 'https://vimeo.com/VIDEO_ID'* for `vimeo_url`.
3. Where the template renders a Box.com direct link, give the player the file's type with the `box_mime` modifier:

   ```antlers
   <video controls>
       <source src="{{ video_url }}" type="{{ video_url | box_mime }}">
   </video>
   ```

   For a link that is not a Box.com direct link, `box_mime` returns an empty string.

## Reference

- [Validation rules and modifier](Validation-rules-and-modifier.md): every rule, what it accepts, its message key, and `box_mime`.
