# Aether Media Embeds

A Statamic add-on for the video and audio embed support of UAMS sites: URL validation rules for video and audio links, RSS feed reading, the lite-YouTube facade, and the UAMS Health Talk podcast episode sync.

That code is moving here from the UAMS site in slices, tracked by the issues in this repository. So far the add-on holds its service provider and its configuration files: its own, and the `rss_feed` and `uams_health_talk` files merged under the handles the site already uses, so a host config file of the same name keeps overriding them.

## What this add-on does not cover

- Playing the recorded pronunciation of a name: [`UAMS-Web/aether-audio-pronunciation-playback`](https://github.com/UAMS-Web/aether-audio-pronunciation-playback).
- Posts, post categories and post tags: [`UAMS-Web/aether-posts`](https://github.com/UAMS-Web/aether-posts).
- schema.org structured data: [`UAMS-Web/aether-schema`](https://github.com/UAMS-Web/aether-schema).
- Courses, lessons and the Articulate package set: [`UAMS-Web/aether-lms`](https://github.com/UAMS-Web/aether-lms).

## Requirements

- PHP 8.4 or later
- Statamic 6.43.2 or later

## Installation

```bash
composer require uams-web/aether-media-embeds
```

Statamic discovers the service provider through `extra.laravel.providers` in `composer.json`, so there is nothing to register by hand. To change the add-on's settings, publish its configuration to the host's `config/` directory:

```bash
php artisan vendor:publish --tag=aether-media-embeds-config
```

## License

None yet. The choice waits on the general decision from UAMS legal in [`UAMS-Web/uams-statamic#261`](https://github.com/UAMS-Web/uams-statamic/issues/261).

## Development

- [Development guide](docs/DEVELOPMENT.md): the host application the add-on is exercised in, and the commands to run.
- [Submission checklist](docs/SUBMISSION.md): the Packagist and Marketplace steps.
- `composer ci` runs the gate: repository guards, Pint, Rector, Larastan and Pest. `npm run test:scripts` runs the tests of the guards in `scripts/`.
