<?php

namespace Eminos\StatamicVideoTools\Commands;

use Eminos\StatamicVideoTools\Jobs\ConvertVideoJob;
use Eminos\StatamicVideoTools\Jobs\GenerateAnimatedThumbnailJob;
use Eminos\StatamicVideoTools\Jobs\GeneratePosterJob;
use Eminos\StatamicVideoTools\Jobs\GenerateTranscriptionJob;
use Eminos\StatamicVideoTools\Support\VideoToolsLogger;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Statamic\Console\RunsInPlease;
use Statamic\Facades\Asset;
use Statamic\Facades\AssetContainer;

class ProcessVideosCommand extends Command
{
    use RunsInPlease, VideoToolsLogger;

    protected $signature = 'video-tools:process
                            {--container= : Limit to a specific asset container handle}
                            {--preset= : Limit to a specific preset name}
                            {--force : Re-dispatch all jobs regardless of existing conversion status}
                            {--dry-run : Preview what would be dispatched without actually dispatching}';

    protected $description = 'Dispatch conversion jobs for existing video assets. By default, only processes presets that haven\'t completed yet.';

    /**
     * Counters for summary output.
     */
    protected int $jobsDispatched = 0;

    protected int $postersDispatched = 0;

    protected int $animatedThumbsDispatched = 0;

    protected int $transcriptionsDispatched = 0;

    protected int $assetsProcessed = 0;

    protected int $assetsSkipped = 0;

    public function handle(): int
    {
        $containers = config('video-tools.containers', []);

        if (empty($containers)) {
            $this->error('No containers configured in video-tools.containers. Nothing to process.');

            return Command::SUCCESS;
        }

        $presetsByName = collect(config('video-tools.presets', []))->keyBy('name');
        $targetContainer = $this->option('container');
        $targetPreset = $this->option('preset');
        $force = $this->option('force');
        $dryRun = $this->option('dry-run');

        if ($dryRun) {
            $this->info('DRY RUN MODE - No jobs will be dispatched');
            $this->newLine();
        }

        // Filter containers if --container is specified
        if ($targetContainer) {
            if (! isset($containers[$targetContainer])) {
                $this->error("Container '{$targetContainer}' is not configured in video-tools.containers.");

                return Command::FAILURE;
            }
            $containers = [$targetContainer => $containers[$targetContainer]];
        }

        // Validate --preset if specified
        if ($targetPreset && ! $presetsByName->has($targetPreset)) {
            $this->error("Preset '{$targetPreset}' is not defined in video-tools.presets.");

            return Command::FAILURE;
        }

        // Collect all video assets from configured containers
        $allAssets = $this->collectVideoAssets(array_keys($containers));

        if ($allAssets->isEmpty()) {
            $this->info('No video assets found in the configured containers.');

            return Command::SUCCESS;
        }

        $this->info("Found {$allAssets->count()} video asset(s) to process.");
        $this->newLine();

        // Process each asset with progress bar
        $this->withProgressBar($allAssets, function ($asset) use ($containers, $presetsByName, $targetPreset, $force, $dryRun) {
            $this->processAsset($asset, $containers, $presetsByName, $targetPreset, $force, $dryRun);
        });

        $this->newLine(2);

        // Summary
        $this->displaySummary($dryRun);

        return Command::SUCCESS;
    }

    /**
     * Collect all video assets from the specified containers.
     */
    protected function collectVideoAssets(array $containerHandles): \Illuminate\Support\Collection
    {
        $assets = collect();

        foreach ($containerHandles as $handle) {
            $container = AssetContainer::find($handle);

            if (! $container) {
                $this->warn("Asset container '{$handle}' not found. Skipping.");

                continue;
            }

            $containerAssets = $container->assets()->filter(function ($asset) {
                return Str::startsWith($asset->mimeType(), 'video/');
            });

            $assets = $assets->merge($containerAssets);
        }

        return $assets;
    }

    /**
     * Process a single asset, dispatching jobs for missing/incomplete conversions.
     */
    protected function processAsset(
        \Statamic\Assets\Asset $asset,
        array $containers,
        \Illuminate\Support\Collection $presetsByName,
        ?string $targetPreset,
        bool $force,
        bool $dryRun
    ): void {
        $containerHandle = $asset->containerHandle();
        $containerConfig = $containers[$containerHandle] ?? null;

        if (! $containerConfig) {
            $this->assetsSkipped++;

            return;
        }

        $containerPresetNames = $containerConfig['presets'] ?? [];

        if (empty($containerPresetNames)) {
            $this->assetsSkipped++;

            return;
        }

        // Filter to target preset if specified
        if ($targetPreset) {
            if (! in_array($targetPreset, $containerPresetNames)) {
                $this->assetsSkipped++;

                return;
            }
            $containerPresetNames = [$targetPreset];
        }

        $conversions = $asset->get('video_conversions') ?? [];
        $dispatchedForThisAsset = false;

        // Dispatch poster generation if enabled and poster doesn't exist
        $posterConfig = config('video-tools.poster', []);
        if (! empty($posterConfig) && ($posterConfig['enabled'] ?? true) !== false) {
            // Check both current key and legacy key from before the poster/thumbnail rename
            $existingPoster = $asset->get('video_poster') ?? $asset->get('video_thumbnail');
            if (! $existingPoster || $force) {
                if (! $dryRun) {
                    GeneratePosterJob::dispatch($asset->id(), $force);
                }
                $this->postersDispatched++;
            }
        }

        // Dispatch animated CP thumbnail generation if enabled and doesn't exist
        $cpThumbnailConfig = config('video-tools.cp_thumbnail', []);
        if (! empty($cpThumbnailConfig) && ($cpThumbnailConfig['enabled'] ?? true) !== false && ($cpThumbnailConfig['animated'] ?? false) === true) {
            $existingAnimatedThumb = $asset->get('video_cp_thumbnail');
            if (! $existingAnimatedThumb || $force) {
                if (! $dryRun) {
                    GenerateAnimatedThumbnailJob::dispatch($asset->id(), $force);
                }
                $this->animatedThumbsDispatched++;
            }
        }

        // Dispatch transcription generation — respects per-container override.
        $globalTranscriptionEnabled = config('video-tools.transcription.enabled', false);
        $containerTranscription = $containerConfig['transcription'] ?? null;
        $transcriptionEnabled = is_bool($containerTranscription) ? $containerTranscription : $globalTranscriptionEnabled;

        if ($transcriptionEnabled) {
            $existingTranscription = $asset->get('video_transcription');
            $transcriptionStatus = $existingTranscription['status'] ?? null;
            if (! $existingTranscription || $transcriptionStatus !== 'completed' || $force) {
                if (! $dryRun) {
                    GenerateTranscriptionJob::dispatch($asset->id(), $force);
                }
                $this->transcriptionsDispatched++;
            }
        }

        foreach ($containerPresetNames as $presetName) {
            $preset = $presetsByName->get($presetName);

            if (! $preset || ! $this->isValidPreset($preset)) {
                continue;
            }

            $conversionStatus = $conversions[$presetName]['status'] ?? null;

            // Determine if we should dispatch a conversion job
            $shouldDispatch = $this->shouldDispatchJob($conversionStatus, $force);

            if ($shouldDispatch) {
                if (! $dryRun) {
                    ConvertVideoJob::dispatch($asset->id(), $preset);
                }
                $this->jobsDispatched++;
                $dispatchedForThisAsset = true;
            }
        }

        if ($dispatchedForThisAsset) {
            $this->assetsProcessed++;
        } else {
            $this->assetsSkipped++;
        }
    }

    /**
     * Determine if a conversion job should be dispatched based on current status.
     */
    protected function shouldDispatchJob(?string $currentStatus, bool $force): bool
    {
        // Force mode: always dispatch
        if ($force) {
            return true;
        }

        // Only dispatch if the conversion has never been attempted.
        // - completed: already done
        // - skipped: conditions weren't met and won't change without --force
        // - failed: don't auto-retry without --force
        // - pending/processing: already in the queue
        return $currentStatus === null;
    }

    /**
     * Validate that a preset has the required configuration keys.
     */
    protected function isValidPreset(array $preset): bool
    {
        if (empty($preset['name'])) {
            return false;
        }

        if (($preset['type'] ?? null) === 'hls') {
            return ! empty($preset['streams']);
        }

        return ! empty($preset['extension']) && (isset($preset['options']) || isset($preset['handler']));
    }

    /**
     * Display the summary after processing.
     */
    protected function displaySummary(bool $dryRun): void
    {
        $action = $dryRun ? 'Would dispatch' : 'Dispatched';

        $this->info("$action {$this->jobsDispatched} conversion job(s) across {$this->assetsProcessed} asset(s).");

        if ($this->postersDispatched > 0) {
            $this->info("$action {$this->postersDispatched} poster generation job(s).");
        }

        if ($this->animatedThumbsDispatched > 0) {
            $this->info("$action {$this->animatedThumbsDispatched} animated thumbnail job(s).");
        }

        if ($this->transcriptionsDispatched > 0) {
            $this->info("$action {$this->transcriptionsDispatched} transcription job(s).");
        }

        if ($this->assetsSkipped > 0) {
            $this->line("<fg=gray>Skipped {$this->assetsSkipped} asset(s) (already complete or not matching filters).</>");
        }

        if ($dryRun) {
            $this->newLine();
            $this->warn('This was a dry run. No jobs were actually dispatched.');
            $this->line('Run without --dry-run to dispatch the jobs.');
        }
    }
}
