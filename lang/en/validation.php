<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Validation messages for the video and audio URL rules
|--------------------------------------------------------------------------
|
| The rules fail with `statamic::validation.<key>`, the keys the UAMS site's
| own language file already defines. The provider adds each line below under
| the `statamic` namespace unless the host defines that key, so a host message
| keeps winning.
|
*/

return [
    'url_box_shared_static' => [
        'audio' => 'The value must be a valid Box.com HTTPS direct link under \'/shared/static/\' with an audio file extension that maps to a known MIME type (e.g., \'https://app.box.com/shared/static/example.wav\').',
        'base' => 'The value must be a valid Box.com HTTPS direct link under \'/shared/static/\' with a file extension that maps to a known MIME type (e.g., \'https://app.box.com/shared/static/example.mp4\').',
        'video' => 'The value must be a valid Box.com HTTPS direct link under \'/shared/static/\' with a video file extension that maps to a known MIME type (e.g., \'https://app.box.com/shared/static/example.mp4\').',
    ],
    'url_video' => [
        'uams' => 'The value must be a valid YouTube or Vimeo video URL, or a Box.com HTTPS direct link under \'/shared/static/\' with a video extension. Examples: \'https://www.youtube.com/watch?v=dQw4w9WgXcQ\', \'https://youtu.be/dQw4w9WgXcQ\', \'https://vimeo.com/123456789\', or \'https://app.box.com/shared/static/yourfile.mp4\'.',
        'vimeo' => 'The value must be a valid Vimeo video URL in the format \'https://vimeo.com/VIDEO_ID\' (e.g., \'https://vimeo.com/123456789\').',
        'youtube' => 'The value must be a valid YouTube video URL in the format \'https://www.youtube.com/watch?v=VIDEO_ID\' or \'https://youtu.be/VIDEO_ID\' (e.g., \'https://www.youtube.com/watch?v=dQw4w9WgXcQ\').',
    ],
];
