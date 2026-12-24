<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\MediaEmbeds;

use Statamic\Providers\AddonServiceProvider;

/**
 * Service provider for the add-on.
 *
 * The host application discovers it through `extra.laravel.providers` in
 * `composer.json`. Later slices register their work through the hooks
 * `AddonServiceProvider` already provides: the `$tags`, `$modifiers` and
 * `$commands` properties, `schedule()` for the episode sync, `$routes` for the
 * Control Panel route, and `bootAddon()` for the validation rules and the
 * permission, which need Statamic booted first.
 */
class ServiceProvider extends AddonServiceProvider
{
    /**
     * The Vite build of the Control Panel assets. `input` and `publicDirectory`
     * must match `vite.config.js`; the built files are committed under
     * `resources/dist`.
     *
     * @var array{input: list<string>, publicDirectory: string}
     */
    // A property default holds no executable line, so coverage reports each item as uncovered
    // although tests/Unit/ViteBuildTest.php pins the whole array against vite.config.js.
    // The one marker below removes all four item mutants, for that one reason.
    // check-mutate-ignore-breadth reports a marker that removes more than one, so it is recorded
    // in tests/mutate-ignore-breadth.baseline.json; remove that entry when the marker goes.
    // @pest-mutate-ignore: RemoveArrayItem
    protected $vite = [
        'input' => [
            'resources/js/cp.js',
            'resources/css/cp.css',
        ],
        'publicDirectory' => 'resources/dist',
    ];

    /**
     * The config handles merged from this package's `config/` directory besides
     * the add-on's own, kept under the names the UAMS site already uses so a
     * host config file of the same name keeps overriding them.
     *
     * @var list<string>
     */
    private const array MERGED_CONFIG = ['rss_feed', 'uams_health_talk'];

    /**
     * Merge the add-on's own config, then each handle in `MERGED_CONFIG`.
     *
     * `mergeConfigFrom()` keeps a value the host already set, so a host file at
     * `config/rss_feed.php` wins over the package's defaults key by key.
     *
     * @return $this
     */
    #[\Override]
    protected function bootConfig()
    {
        // Merge and publish the add-on's own config file
        parent::bootConfig();

        // Merge each handle the site already uses under its existing name
        foreach (self::MERGED_CONFIG as $handle) {
            $this->mergeConfigFrom(__DIR__.'/../config/'.$handle.'.php', $handle);
        }

        return $this;
    }

    /**
     * Boot the add-on once Statamic has booted.
     */
    public function bootAddon(): void
    {
        // Register the add-on's behavior here
    }
}
