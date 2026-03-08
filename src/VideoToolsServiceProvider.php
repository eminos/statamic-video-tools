<?php

namespace Eminos\StatamicVideoTools;

use Eminos\StatamicVideoTools\Commands\DownloadFFmpegCommand;
use Eminos\StatamicVideoTools\Commands\DownloadWhisperCommand;
use Eminos\StatamicVideoTools\Commands\ProcessVideosCommand;
use Eminos\StatamicVideoTools\FFMpeg\VideoToolsPHPFFMpeg;
use Eminos\StatamicVideoTools\Fieldtypes\VideoToolsStatus;
use Eminos\StatamicVideoTools\Fieldtypes\VideoToolsAssetsFieldtype;
use Eminos\StatamicVideoTools\Listeners\CleanupVideoConversions;
use Eminos\StatamicVideoTools\Listeners\ListenForVideoUploads;
use Eminos\StatamicVideoTools\Tags\VideoTag;
use Eminos\StatamicVideoTools\View\Components\Video as VideoComponent;
use FFMpeg\FFMpeg;
use Illuminate\Support\Facades\Blade;
use ProtoneMedia\LaravelFFMpeg\Drivers\PHPFFMpeg;
use Statamic\Events\AssetDeleting;
use Statamic\Events\AssetUploaded;
use Statamic\Http\Resources\CP\Assets\Asset as AssetResource;
use Statamic\Http\Resources\CP\Assets\FolderAsset as FolderAssetResource;
use Statamic\Providers\AddonServiceProvider;

class VideoToolsServiceProvider extends AddonServiceProvider
{
    protected $listen = [
        AssetUploaded::class => [
            ListenForVideoUploads::class,
        ],
        AssetDeleting::class => [
            CleanupVideoConversions::class,
        ],
    ];

    protected $commands = [
        DownloadFFmpegCommand::class,
        DownloadWhisperCommand::class,
        ProcessVideosCommand::class,
    ];

    protected $fieldtypes = [
        VideoToolsStatus::class,
    ];

    protected $tags = [
        VideoTag::class,
    ];

    protected $routes = [
        'cp' => __DIR__.'/../routes/cp.php',
    ];

    protected $vite = [
        'hotFile' => __DIR__.'/../dist/vite.hot',
        'publicDirectory' => 'dist',
        'input' => [
            'resources/js/statamic-video-tools.js',
            'resources/css/statamic-video-tools.css',
        ],
    ];

    public function boot(): void
    {
        parent::boot();

        // Rebind PHPFFMpeg to use our custom driver that handles
        // FFmpeg git version strings (e.g., "N-119342-g37bd915042-20250423").
        // Must be in boot() — not register() — so it runs after pbmedia's
        // LaravelFFMpegServiceProvider has registered its own singleton binding.
        $this->app->singleton(PHPFFMpeg::class, function () {
            return new VideoToolsPHPFFMpeg($this->app->make(FFMpeg::class));
        });

        // Load views: published location first (override), then addon default
        $this->loadViewsFrom([
            resource_path('views/vendor/statamic-video-tools'),
            __DIR__.'/../resources/views',
        ], 'statamic-video-tools');

        // Register Blade component — configurable name, defaults to <x-video>.
        // Set 'blade_component' => false in config to disable.
        $componentName = config('video-tools.blade_component', 'video');
        if ($componentName) {
            Blade::component((string) $componentName, VideoComponent::class);
        }
    }

    public function bootAddon()
    {
        $this->mergeConfigFrom(
            __DIR__.'/../config/video-tools.php', 'video-tools'
        );

        $this->publishes([
            __DIR__.'/../config/video-tools.php' => config_path('video-tools.php'),
        ], 'statamic-video-tools-config');

        // Publish the assets
        $this->publishes([
            __DIR__.'/../dist' => public_path('vendor/statamic-video-tools'),
        ], 'statamic-video-tools-assets');

        // Publish views for customization
        $this->publishes([
            __DIR__.'/../resources/views/video.antlers.html'          => resource_path('views/vendor/statamic-video-tools/video.antlers.html'),
            __DIR__.'/../resources/views/components/video.blade.php'  => resource_path('views/vendor/statamic-video-tools/components/video.blade.php'),
        ], 'statamic-video-tools-views');

        $this->registerAssetsFieldtypeConfigFields();
        $this->registerThumbnailHooks();
    }

    /**
     * Hook into Statamic's asset resource payloads to inject the video poster
     * as the thumbnail/preview shown in the CP asset browser and editor.
     *
     * When cp_thumbnail.animated is true, uses the pre-generated animated WebP
     * directly (no Glide - FFmpeg already sizes it to 400x400).
     *
     * When animated is false, the static poster is served through Glide at CP
     * thumbnail size to avoid loading full-resolution images.
     */
    protected function registerThumbnailHooks(): void
    {
        // Check if CP thumbnail injection is enabled
        if (! config('video-tools.cp_thumbnail.enabled', true)) {
            return;
        }

        $useAnimated = config('video-tools.cp_thumbnail.animated', false);

        // Get the CP thumbnail URL - either animated WebP or static poster via Glide
        $getThumbnailUrl = function (\Statamic\Assets\Asset $asset) use ($useAnimated): ?string {
            // When animated is enabled, try animated thumbnail first
            if ($useAnimated) {
                $animatedThumb = $asset->get('video_cp_thumbnail');
                if ($animatedThumb && ! empty($animatedThumb['url'])) {
                    // Return directly - FFmpeg already sized to 400x400
                    return $animatedThumb['url'];
                }
            }

            // Fall back to static poster via Glide
            $poster = $asset->get('video_poster');

            if (! $poster || empty($poster['url'])) {
                return null;
            }

            // Generate Glide URL at CP thumbnail size
            // Uses the same preset pattern as Statamic's built-in CP thumbnails
            $preset = 'cp_thumbnail_small_landscape';

            try {
                return \Statamic\Facades\Image::manipulate($poster['url'])
                    ->preset($preset)
                    ->build();
            } catch (\Throwable $e) {
                // Fall back to raw URL if Glide fails
                return $poster['url'];
            }
        };

        // Asset editor (single asset detail view)
        AssetResource::hook('asset', function ($payload, $next) use ($getThumbnailUrl) {
            if ($url = $getThumbnailUrl($this->resource)) {
                $payload->data->thumbnail = $url;
                // Use the full-res poster for preview (shown in modal)
                $poster = $this->resource->get('video_poster');
                $payload->data->preview = $poster['url'] ?? $url;
            }

            return $next($payload);
        });

        // Asset browser / listing grid
        FolderAssetResource::hook('asset', function ($payload, $next) use ($getThumbnailUrl) {
            if ($url = $getThumbnailUrl($this->resource)) {
                $payload->data->thumbnail = $url;
            }

            return $next($payload);
        });
    }

    /**
     * Append video output config fields to the Assets fieldtype blueprint editor.
     * These control which <source> tags the {{ video }} tag renders for a given field.
     * They do NOT affect which conversions run — all presets always run on upload.
     */
    private function registerAssetsFieldtypeConfigFields(): void
    {
        // Register our Assets subclass under the same 'assets' handle.
        // This replaces the built-in fieldtype and adds a proper "Video Tools"
        // section — identical in styling to Statamic's own "Boundaries & Limits"
        // and "Advanced" sections — rather than the deprecated type:section approach.
        VideoToolsAssetsFieldtype::register();
    }

    public function register()
    {
        // Bind listener for potential mocking in tests
        $this->app->singleton(ListenForVideoUploads::class);
    }
}
