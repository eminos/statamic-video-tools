<?php

namespace Eminos\StatamicVideoTools\Listeners;

use Eminos\StatamicVideoTools\Jobs\ConvertVideoJob;
use Eminos\StatamicVideoTools\Jobs\GenerateAnimatedThumbnailJob;
use Eminos\StatamicVideoTools\Jobs\GeneratePosterJob;
use Eminos\StatamicVideoTools\Jobs\GenerateTranscriptionJob;
use Eminos\StatamicVideoTools\Support\VideoToolsLogger;
use Illuminate\Support\Str;
use Statamic\Events\AssetUploaded;

class ListenForVideoUploads
{
    use VideoToolsLogger;

    /**
     * Handle the AssetUploaded event.
     */
    public function handle(AssetUploaded $event): void
    {
        $asset = $event->asset;
        $containers = config('video-tools.containers', []);

        if (empty($containers)) {
            $this->logDebug('[VideoTools] No containers configured. Skipping.');

            return;
        }

        $containerHandle = $asset->containerHandle();
        $containerConfig = $containers[$containerHandle] ?? null;

        if ($containerConfig === null) {
            $this->logDebug("[VideoTools] Container '{$containerHandle}' is not configured for video encoding. Skipping.");

            return;
        }

        if (! Str::startsWith($asset->mimeType(), 'video/')) {
            $this->logDebug("[VideoTools] Asset '{$asset->path()}' is not a video ({$asset->mimeType()}). Skipping.");

            return;
        }

        $containerPresetNames = $containerConfig['presets'] ?? [];

        if (empty($containerPresetNames)) {
            $this->logDebug("[VideoTools] Container '{$containerHandle}' has no presets configured. Skipping.");

            return;
        }

        // Index all globally-defined presets by name for O(1) lookup.
        $presetsByName = collect(config('video-tools.presets', []))->keyBy('name');

        // Resolve which jobs will actually be dispatched so we can prime the
        // VideoAssetProcessed counter before any job has a chance to decrement it.
        $posterConfig = config('video-tools.poster', []);
        $posterEnabled = ! empty($posterConfig) && ($posterConfig['enabled'] ?? true) !== false;

        $cpThumbnailConfig = config('video-tools.cp_thumbnail', []);
        $thumbnailEnabled = ! empty($cpThumbnailConfig)
            && ($cpThumbnailConfig['enabled'] ?? true) !== false
            && ($cpThumbnailConfig['animated'] ?? false) === true;

        $globalTranscriptionEnabled = config('video-tools.transcription.enabled', false);
        $containerTranscription = $containerConfig['transcription'] ?? null;
        $transcriptionEnabled = is_bool($containerTranscription) ? $containerTranscription : $globalTranscriptionEnabled;

        // Collect valid presets that will be dispatched.
        $validPresets = [];
        foreach ($containerPresetNames as $presetName) {
            $preset = $presetsByName->get($presetName);
            if ($preset !== null && $this->isValidPreset($preset)) {
                $validPresets[] = $preset;
            }
        }

        // Clear any stale "already fired" flag from a previous upload of the same asset
        // so VideoAssetProcessed can fire fresh for this upload.
        if (count($validPresets) > 0 || $posterEnabled || $transcriptionEnabled) {
            \Illuminate\Support\Facades\Cache::forget("video_tools_fired_{$asset->id()}");
        }

        // Dispatch poster generation job (once per video, not per preset)
        if ($posterEnabled) {
            GeneratePosterJob::dispatch($asset->id());
            $this->logDebug("[VideoTools] Dispatched GeneratePosterJob for asset '{$asset->id()}'.");
        }

        // Dispatch animated CP thumbnail job if enabled
        if ($thumbnailEnabled) {
            GenerateAnimatedThumbnailJob::dispatch($asset->id());
            $this->logDebug("[VideoTools] Dispatched GenerateAnimatedThumbnailJob for asset '{$asset->id()}'.");
        }

        // Dispatch transcription job
        if ($transcriptionEnabled) {
            GenerateTranscriptionJob::dispatch($asset->id());
            $this->logDebug("[VideoTools] Dispatched GenerateTranscriptionJob for asset '{$asset->id()}'.");
        }

        $this->logInfo(
            "[VideoTools] Video '{$asset->path()}' uploaded to '{$containerHandle}'. Dispatching ".count($validPresets).' conversion job(s).'
        );

        foreach ($validPresets as $preset) {
            ConvertVideoJob::dispatch($asset->id(), $preset);

            $this->logDebug(
                "[VideoTools] Dispatched ConvertVideoJob for preset '{$preset['name']}'.",
                ['asset' => $asset->id(), 'preset' => $preset['name']]
            );
        }

        // Log skipped/invalid presets from the original list.
        foreach ($containerPresetNames as $presetName) {
            $preset = $presetsByName->get($presetName);
            if ($preset === null) {
                $this->logError(
                    "[VideoTools] Preset '{$presetName}' is listed for container '{$containerHandle}' but is not defined in the presets config. Skipping.",
                    ['container' => $containerHandle, 'preset' => $presetName]
                );
            } elseif (! $this->isValidPreset($preset)) {
                $this->logError(
                    "[VideoTools] Preset '{$presetName}' has an invalid configuration and cannot be dispatched. Skipping.",
                    ['preset' => $preset]
                );
            }
        }
    }

    /**
     * Validate that a preset has the required configuration keys.
     *
     * HLS presets (type = hls) require a non-empty 'streams' array.
     * Regular presets require an 'extension' and either 'options' or 'handler'.
     */
    private function isValidPreset(array $preset): bool
    {
        if (empty($preset['name'])) {
            return false;
        }

        if (($preset['type'] ?? null) === 'hls') {
            return ! empty($preset['streams']);
        }

        return ! empty($preset['extension']) && (isset($preset['options']) || isset($preset['handler']));
    }
}
