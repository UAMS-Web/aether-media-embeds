<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\MediaEmbeds;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Client\Factory as HttpFactory;
use Statamic\Providers\AddonServiceProvider;
use UAMSWeb\Aether\MediaEmbeds\Podcasts\HealthTalk\HealthTalkClient;
use UAMSWeb\Aether\MediaEmbeds\Podcasts\HealthTalk\HealthTalkFeedParser;
use UAMSWeb\Aether\MediaEmbeds\Rules\BoxSharedStaticAudioUrl;
use UAMSWeb\Aether\MediaEmbeds\Rules\BoxSharedStaticUrl;
use UAMSWeb\Aether\MediaEmbeds\Rules\BoxSharedStaticVideoUrl;
use UAMSWeb\Aether\MediaEmbeds\Rules\UamsVideoUrl;
use UAMSWeb\Aether\MediaEmbeds\Rules\VimeoUrl;
use UAMSWeb\Aether\MediaEmbeds\Rules\YouTubeUrl;
use UAMSWeb\Aether\Shared\Validation\ValidationRuleRegistry;

/**
 * Service provider for the add-on.
 *
 * The host application discovers it through `extra.laravel.providers` in
 * `composer.json`. The UAMS Health Talk feed client and parser are bound in
 * `register()` from `config/uams_health_talk.php`, the validation rules are
 * registered in `boot()`, and the `box_mime` modifier is loaded from
 * `src/Modifiers` by `AddonServiceProvider`.
 * Later slices register their work through the hooks `AddonServiceProvider`
 * already provides: the `$tags` and `$commands` properties, `schedule()` for the
 * episode sync, `$routes` for the Control Panel route, and `bootAddon()` for the
 * permission, which needs Statamic booted first.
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
     * The validation rules the add-on registers, by the names a blueprint's Rules
     * field uses, each with its class and the name the Control Panel lists it by.
     * The names and display names are the ones the UAMS site registers.
     *
     * @var array<string, array{class-string, string}>
     */
    public const array VALIDATION_RULES = [
        'box_shared_static_audio_url' => [BoxSharedStaticAudioUrl::class, 'Box.com shared static audio URL'],
        'box_shared_static_url' => [BoxSharedStaticUrl::class, 'Box.com shared static URL'],
        'box_shared_static_video_url' => [BoxSharedStaticVideoUrl::class, 'Box.com shared static video URL'],
        'uams_video_url' => [UamsVideoUrl::class, 'UAMS Video URL (YouTube, Vimeo, or Box)'],
        'vimeo_url' => [VimeoUrl::class, 'Vimeo URL'],
        'youtube_url' => [YouTubeUrl::class, 'YouTube URL'],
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
     * Bind the UAMS Health Talk feed client and parser to their configuration.
     *
     * Each binding reads `uams_health_talk.source` when it is resolved, so it
     * sees the host's merged values. `HealthTalkItemPageParser` takes no
     * settings and resolves without a binding.
     */
    #[\Override]
    public function register(): void
    {
        // The parent register() is empty, so there is nothing to call before binding
        $this->app->bind(HealthTalkClient::class, static fn (Application $app): HealthTalkClient => new HealthTalkClient(
            $app->make(HttpFactory::class),
            config()->string('uams_health_talk.source.feed_url'),
            config()->string('uams_health_talk.source.item_url'),
            config()->integer('uams_health_talk.source.timeout')
        ));

        $this->app->bind(HealthTalkFeedParser::class, static fn (): HealthTalkFeedParser => new HealthTalkFeedParser(
            config()->string('uams_health_talk.source.audio_url_prefix')
        ));
    }

    /**
     * Register the validation rules, then boot the rest of the add-on.
     *
     * The rules are registered here, during the providers' own boot, rather than in
     * `bootAddon()`, which runs after every provider has booted. A host provider
     * that registers a rule of the same name boots after this one, so its
     * registration replaces the add-on's, and the host keeps its own copy until it
     * removes it.
     */
    #[\Override]
    public function boot(): void
    {
        // Register each rule under the name the site already uses
        $registry = $this->app->make(ValidationRuleRegistry::class);
        foreach (self::VALIDATION_RULES as $name => [$class, $displayName]) {
            $registry->register($name, $class, $displayName);
        }

        // Let Statamic boot the add-on's other parts once it has booted
        parent::boot();
    }

    /**
     * Boot the add-on once Statamic has booted.
     */
    #[\Override]
    public function bootAddon(): void
    {
        $this->loadValidationMessages();
    }

    /**
     * Add the rules' failure messages under the `statamic` namespace.
     *
     * The rules fail with `statamic::validation.url_video.*` and
     * `statamic::validation.url_box_shared_static.*`, the keys the UAMS site's own
     * language file defines. Each line from `lang/en/validation.php` is added only
     * where the host does not define that key, so a host message keeps winning.
     * This runs once Statamic has booted: looking a key up loads the group, and
     * loading it before Statamic registers its own translations would hide them.
     */
    private function loadValidationMessages(): void
    {
        $translator = $this->app->make('translator');

        /** @var array<string, array<string, string>> $groups */
        $groups = require __DIR__.'/../lang/en/validation.php';

        // Add each line the host does not already define
        foreach ($groups as $group => $lines) {
            foreach ($lines as $key => $message) {
                if (! $translator->has("statamic::validation.{$group}.{$key}", 'en', false)) {
                    $translator->addLines(["validation.{$group}.{$key}" => $message], 'en', 'statamic');
                }
            }
        }
    }
}
