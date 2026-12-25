<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Validation messages for the video, audio and feed URL rules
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
    'url_feed' => [
        'valid' => 'The value must be a valid Atom or RSS feed URL (e.g., \'https://example.com/feed.atom\' or \'https://example.com/feed.xml\').',
        'atom' => [
            'not_accessible' => 'The URL must be accessible and return a valid Atom feed.',
            'root_feed' => 'The URL must point to a valid Atom feed with a root `<feed>` element.',
            'atom_namespace' => 'The URL must point to a valid Atom feed in the Atom namespace (http://www.w3.org/2005/Atom).',
            'required_elements' => 'The Atom feed must contain the required elements: `<title>`, `<id>`, and `<updated>`.',
        ],
        'rss' => [
            'not_accessible' => 'The URL must be accessible and return a valid RSS feed.',
            'channel_elements' => 'The RSS feed must contain a `<channel>` element with `<title>` and `<link>` elements.',
            'rss_1_0_elements' => 'The RSS 1.0 feed must contain either a `<channel>` or `<item>` element.',
            'root_rss' => 'The URL must point to a valid RSS feed with a root `<rss>` element (RSS 2.0) or `<rdf:RDF>` element (RSS 1.0).',
        ],
    ],
    'url_video' => [
        'uams' => 'The value must be a valid YouTube or Vimeo video URL, or a Box.com HTTPS direct link under \'/shared/static/\' with a video extension. Examples: \'https://www.youtube.com/watch?v=dQw4w9WgXcQ\', \'https://youtu.be/dQw4w9WgXcQ\', \'https://vimeo.com/123456789\', or \'https://app.box.com/shared/static/yourfile.mp4\'.',
        'vimeo' => 'The value must be a valid Vimeo video URL in the format \'https://vimeo.com/VIDEO_ID\' (e.g., \'https://vimeo.com/123456789\').',
        'youtube' => 'The value must be a valid YouTube video URL in the format \'https://www.youtube.com/watch?v=VIDEO_ID\' or \'https://youtu.be/VIDEO_ID\' (e.g., \'https://www.youtube.com/watch?v=dQw4w9WgXcQ\').',
    ],
    'xml_valid' => 'The URL must return valid XML content.',
];
