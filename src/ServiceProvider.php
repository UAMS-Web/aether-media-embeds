<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\MediaEmbeds;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\View;
use Psr\Log\LoggerInterface;
use Statamic\Facades\Permission;
use Statamic\Facades\YAML;
use Statamic\Fields\Blueprint;
use Statamic\Fields\BlueprintRepository;
use Statamic\Providers\AddonServiceProvider;
use UAMSWeb\Aether\MediaEmbeds\Jobs\SyncHealthTalkEpisodes;
use UAMSWeb\Aether\MediaEmbeds\Podcasts\HealthTalk\HealthTalkClient;
use UAMSWeb\Aether\MediaEmbeds\Podcasts\HealthTalk\HealthTalkEpisodeSync;
use UAMSWeb\Aether\MediaEmbeds\Podcasts\HealthTalk\HealthTalkFeedParser;
use UAMSWeb\Aether\MediaEmbeds\Podcasts\HealthTalk\HealthTalkItemPageParser;
use UAMSWeb\Aether\MediaEmbeds\Podcasts\HealthTalk\HealthTalkSpeakerMappings;
use UAMSWeb\Aether\MediaEmbeds\Rules\AtomFeedUrl;
use UAMSWeb\Aether\MediaEmbeds\Rules\BoxSharedStaticAudioUrl;
use UAMSWeb\Aether\MediaEmbeds\Rules\BoxSharedStaticUrl;
use UAMSWeb\Aether\MediaEmbeds\Rules\BoxSharedStaticVideoUrl;
use UAMSWeb\Aether\MediaEmbeds\Rules\FeedUrl;
use UAMSWeb\Aether\MediaEmbeds\Rules\RssFeedUrl;
use UAMSWeb\Aether\MediaEmbeds\Rules\UamsVideoUrl;
use UAMSWeb\Aether\MediaEmbeds\Rules\VimeoUrl;
use UAMSWeb\Aether\MediaEmbeds\Rules\YouTubeUrl;
use UAMSWeb\Aether\PageBuilder\BlockRegistry;
use UAMSWeb\Aether\Shared\Validation\ValidationRuleRegistry;

/**
 * Service provider for the add-on.
 *
 * The host application discovers it through `extra.laravel.providers` in
 * `composer.json`. The UAMS Health Talk sync and its collaborators are bound in
 * `register()` from `config/uams_health_talk.php`, its command is loaded from
 * `src/Console/Commands` by `AddonServiceProvider`, and its job is scheduled and
 * the speaker mappings' global blueprint served in `bootAddon()`, where the
 * permission to run the sync from the Control Panel is registered too. Its
 * dashboard widget is loaded from `src/Widgets`, its view from `resources/views`
 * and its Control Panel route from `routes/cp.php`, all by `AddonServiceProvider`.
 * The validation rules are registered in `boot()`. The `box_mime` modifier is
 * loaded from `src/Modifiers` and the `rss_feed` tag from `src/Tags`, both by
 * `AddonServiceProvider`; the tag reads `config/rss_feed.php`. The page
 * builder's video, audio and RSS sets are registered on its `BlockRegistry` in
 * `bootAddon()`, their fieldsets served from `resources/fieldsets` by
 * `AddonServiceProvider` and their views from `resources/views` after the host's.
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
        'atom_feed_url' => [AtomFeedUrl::class, 'Atom Feed URL'],
        'box_shared_static_audio_url' => [BoxSharedStaticAudioUrl::class, 'Box.com shared static audio URL'],
        'box_shared_static_url' => [BoxSharedStaticUrl::class, 'Box.com shared static URL'],
        'box_shared_static_video_url' => [BoxSharedStaticVideoUrl::class, 'Box.com shared static video URL'],
        'feed_url' => [FeedUrl::class, 'Feed URL (Atom or RSS)'],
        'rss_feed_url' => [RssFeedUrl::class, 'RSS Feed URL'],
        'uams_video_url' => [UamsVideoUrl::class, 'UAMS Video URL (YouTube, Vimeo, or Box)'],
        'vimeo_url' => [VimeoUrl::class, 'Vimeo URL'],
        'youtube_url' => [YouTubeUrl::class, 'YouTube URL'],
    ];

    /**
     * The permission required to run the UAMS Health Talk sync from the Control
     * Panel. It is the handle the UAMS site registered, so a role that already
     * grants it keeps the grant.
     */
    public const string HEALTH_TALK_SYNC_PERMISSION = 'run uams health talk sync';

    /**
     * The Bard sets the add-on registers on the page builder's registry, by the
     * handles stored content already uses, each with its fieldset and how the
     * picker lists it. They moved here from `aether-page-builder` v0.10.0 with
     * their handles and picker entries unchanged (UAMS-Web/aether-media-embeds#11).
     *
     * @var array<string, array{fieldset: string, options: array{display: string, instructions: string, icon: string, group: string, order: int}}>
     */
    public const array PAGE_BUILDER_SETS = [
        'audio' => [
            'fieldset' => 'aether-media-embeds::uamsweb_set_audio',
            // A constant expression never executes, so coverage maps no test to it and its mutants are never run; PageBuilderEntriesTest pins every value
            // @pest-mutate-ignore: DecrementInteger, IncrementInteger, RemoveArrayItem
            'options' => ['display' => 'Audio', 'instructions' => 'Embed a hosted audio file (MP3, optional OGG) with the Audio Post segment fields.', 'icon' => 'media-music-notes', 'group' => 'interactive', 'order' => 10],
        ],
        'youtube' => [
            'fieldset' => 'aether-media-embeds::uamsweb_set_video_youtube',
            // A constant expression never executes, so coverage maps no test to it and its mutants are never run; PageBuilderEntriesTest pins every value
            // @pest-mutate-ignore: DecrementInteger, IncrementInteger
            'options' => ['display' => 'YouTube Video', 'instructions' => 'Add a YouTube video as a simple embed, or as a full segment with transcript, creators, and transparency metadata.', 'icon' => 'movie-video-clip', 'group' => 'image_video', 'order' => 50],
        ],
        'vimeo' => [
            'fieldset' => 'aether-media-embeds::uamsweb_set_video_vimeo',
            // A constant expression never executes, so coverage maps no test to it and its mutants are never run; PageBuilderEntriesTest pins every value
            // @pest-mutate-ignore: DecrementInteger, IncrementInteger
            'options' => ['display' => 'Vimeo Video', 'instructions' => 'Add a Vimeo video as a simple embed, or as a full segment with transcript, creators, and transparency metadata.', 'icon' => 'movie-video-clip', 'group' => 'image_video', 'order' => 60],
        ],
        'box' => [
            'fieldset' => 'aether-media-embeds::uamsweb_set_video_box',
            // A constant expression never executes, so coverage maps no test to it and its mutants are never run; PageBuilderEntriesTest pins every value
            // @pest-mutate-ignore: DecrementInteger, IncrementInteger, RemoveArrayItem
            'options' => ['display' => 'Box.com Video', 'instructions' => 'Add a Box.com direct-link video as a simple embed, or as a full segment with transcript, creators, and transparency metadata.', 'icon' => 'movie-video-clip', 'group' => 'image_video', 'order' => 70],
        ],
    ];

    /**
     * The page builder blocks the add-on registers, in the same shape as
     * `PAGE_BUILDER_SETS`.
     *
     * @var array<string, array{fieldset: string, options: array{display: string, instructions: string, icon: string, group: string, order: int}}>
     */
    public const array PAGE_BUILDER_BLOCKS = [
        'uamsweb_block_rss' => [
            'fieldset' => 'aether-media-embeds::uamsweb_block_rss',
            // A constant expression never executes, so coverage maps no test to it and its mutants are never run; PageBuilderEntriesTest pins every value
            // @pest-mutate-ignore: DecrementInteger, IncrementInteger, RemoveArrayItem
            'options' => ['display' => 'RSS Feed', 'instructions' => 'Display entries from any RSS or Atom feed.', 'icon' => 'programming-rss-feed', 'group' => 'interactive', 'order' => 130],
        ],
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
     * Bind the UAMS Health Talk sync and its collaborators to their configuration.
     *
     * Each binding reads `uams_health_talk` when it is resolved, so it sees the
     * host's merged values. `HealthTalkItemPageParser` takes no settings and
     * resolves without a binding.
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

        $this->app->bind(HealthTalkSpeakerMappings::class, static fn (): HealthTalkSpeakerMappings => new HealthTalkSpeakerMappings(
            config()->string('uams_health_talk.speaker_mappings.global'),
            config()->string('uams_health_talk.speaker_mappings.site')
        ));

        $this->app->bind(HealthTalkEpisodeSync::class, static fn (Application $app): HealthTalkEpisodeSync => new HealthTalkEpisodeSync(
            $app->make(HealthTalkClient::class),
            $app->make(HealthTalkFeedParser::class),
            $app->make(HealthTalkItemPageParser::class),
            $app->make(HealthTalkSpeakerMappings::class),
            $app->make(LoggerInterface::class),
            [
                'collection' => config()->string('uams_health_talk.destination.collection'),
                'blueprint' => config()->string('uams_health_talk.destination.blueprint'),
                'site' => config()->string('uams_health_talk.destination.site'),
                'series' => config()->string('uams_health_talk.destination.series'),
            ],
            config()->integer('uams_health_talk.max_unpublish_per_run'),
            config()->integer('uams_health_talk.source.pause_ms')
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
        $this->provideSpeakerMappingsBlueprint();
        self::registerSyncPermission();
        $this->registerPageBuilderEntries();

        // The schedule is only built for the console, as AddonServiceProvider's own schedule() is
        if ($this->app->runningInConsole()) {
            $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
                self::scheduleSync($schedule);
            });
        }
    }

    /**
     * Schedule the UAMS Health Talk sync job.
     *
     * It is scheduled here rather than in `schedule()`, which `AddonServiceProvider`
     * calls before it merges the add-on's config, so `uams_health_talk` would not
     * be readable yet. It is scheduled only while `uams_health_talk.schedule.enabled`
     * is true and the feed address is set, at `uams_health_talk.schedule.cron`.
     *
     * @param  Schedule  $schedule  The application's schedule.
     */
    public static function scheduleSync(Schedule $schedule): void
    {
        // An unset feed would fail every run, so it schedules nothing
        if (! config()->boolean('uams_health_talk.schedule.enabled') || \trim(config()->string('uams_health_talk.source.feed_url')) === '') {
            return;
        }

        $schedule->job(new SyncHealthTalkEpisodes)->cron(config()->string('uams_health_talk.schedule.cron'));
    }

    /**
     * Register the video, audio and RSS sets on the page builder's registry and
     * serve their views.
     *
     * The views are added as the last place a view is looked for, so a host copy
     * of any of them wins, as the page builder serves its own. The registry
     * refuses a handle already registered with another fieldset, which is why
     * `composer.json` requires the page builder release that stopped registering
     * these handles.
     */
    private function registerPageBuilderEntries(): void
    {
        // Serve `partial:sets/<handle>` and `partial:page_builder/<handle>` after the host's views
        View::addLocation(__DIR__.'/../resources/views');

        // Register each block and set on the registry the page builder binds
        $registry = $this->app->make(BlockRegistry::class);
        foreach (self::PAGE_BUILDER_BLOCKS as $handle => $entry) {
            $registry->registerBlock($handle, $entry['fieldset'], $entry['options']);
        }

        foreach (self::PAGE_BUILDER_SETS as $handle => $entry) {
            $registry->registerSet($handle, $entry['fieldset'], $entry['options']);
        }
    }

    /**
     * Register the permission to run the UAMS Health Talk sync, in the `podcasts`
     * group, under the handle and group the UAMS site used.
     *
     * It is registered through `Permission::extend()`, which Statamic runs when it
     * builds its permission list, so the group and the permission are added with
     * Statamic's own rather than before them.
     */
    private static function registerSyncPermission(): void
    {
        Permission::extend(static function (): void {
            Permission::group('podcasts', 'Podcasts', static function (): void {
                Permission::register(self::HEALTH_TALK_SYNC_PERMISSION)
                    ->label(__('Run the UAMS Health Talk sync'));
            });
        });
    }

    /**
     * Serve the speaker mappings global set's blueprint from this package when the
     * host has none of its own.
     *
     * Statamic looks a global set's blueprint up only in the host's blueprint
     * directory, as `globals/<handle>.yaml`, so an add-on namespace cannot serve it.
     * A fallback can: Statamic uses it only when that file is absent, so a host
     * that keeps or saves its own copy, as the Control Panel's blueprint editor
     * does, overrides this one. It is registered under the configured handle.
     */
    private function provideSpeakerMappingsBlueprint(): void
    {
        $path = __DIR__.'/../resources/blueprints/globals/podcast_speaker_mappings.yaml';

        // Resolved as the concrete repository, whose setFallback() declares its Closure parameter
        $this->app->make(BlueprintRepository::class)->setFallback(
            'globals.'.config()->string('uams_health_talk.speaker_mappings.global'),
            static function () use ($path): Blueprint {
                $blueprint = new Blueprint;
                $blueprint->setContents(YAML::file($path)->parse());

                return $blueprint;
            },
        );
    }

    /**
     * Add the rules' failure messages under the `statamic` namespace.
     *
     * The rules fail with `statamic::validation.url_video.*`,
     * `statamic::validation.url_box_shared_static.*`,
     * `statamic::validation.url_feed.*` and `statamic::validation.xml_valid`, the
     * keys the UAMS site's own language file defines. Each line from
     * `lang/en/validation.php`, at any depth, is added only
     * where the host does not define that key, so a host message keeps winning.
     * This runs once Statamic has booted: looking a key up loads the group, and
     * loading it before Statamic registers its own translations would hide them.
     */
    private function loadValidationMessages(): void
    {
        $translator = $this->app->make('translator');

        /** @var array<string, mixed> $lines */
        $lines = require __DIR__.'/../lang/en/validation.php';

        // Add each line, flattened to its dotted key, that the host does not already define
        foreach (Arr::dot($lines) as $key => $message) {
            if (! $translator->has("statamic::validation.{$key}", 'en', false)) {
                $translator->addLines(["validation.{$key}" => $message], 'en', 'statamic');
            }
        }
    }
}
