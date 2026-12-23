# Aether Media Embeds

A Statamic add-on for the video and audio embed support of UAMS sites: URL validation rules for video and audio links, RSS feed reading, the lite-YouTube facade, and the UAMS Health Talk podcast episode sync.

That code is moving here from the UAMS site in slices, tracked by the issues in this repository. So far the add-on holds only its service provider and a placeholder configuration file.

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
