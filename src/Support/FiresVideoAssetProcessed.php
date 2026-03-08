<?php

namespace Eminos\StatamicVideoTools\Support;

use Eminos\StatamicVideoTools\Events\VideoAssetProcessed;
use Illuminate\Support\Facades\Cache;
use Statamic\Assets\Asset;
use Statamic\Facades\Asset as AssetFacade;

trait FiresVideoAssetProcessed
{
    /**
     * Check whether all tracked jobs for this asset have reached a terminal
     * state, and fire VideoAssetProcessed exactly once if they have.
     *
     * "Tracked" means: every preset configured for this asset's container,
     * plus the poster job (if enabled), plus the transcription job (if enabled).
     * The animated CP thumbnail job is intentionally excluded — it is CP-internal
     * and should not gate the event.
     *
     * Rather than maintaining an external counter, this reads the asset metadata
     * directly. Each job writes its terminal status before calling this method,
     * so the asset is always the authoritative source of truth.
     */
    protected function checkAndFireIfComplete(string $assetId): void
    {
        Cache::lock("video_tools_complete_{$assetId}", 30)->block(5, function () use ($assetId) {
            $firedKey = "video_tools_fired_{$assetId}";

            if (Cache::has($firedKey)) {
                return;
            }

            $asset = AssetFacade::find($assetId);

            if (! $asset || ! $asset->exists()) {
                return;
            }

            if (! $this->allJobsDone($asset)) {
                return;
            }

            Cache::put($firedKey, true, now()->addMinutes(10));

            event(new VideoAssetProcessed($asset));
        });
    }

    /**
     * Return true when every expected job for this asset has a terminal status.
     */
    private function allJobsDone(Asset $asset): bool
    {
        $terminalStates = ['completed', 'failed', 'skipped'];
        $containerHandle = $asset->containerHandle();
        $containerConfig = config('video-tools.containers.'.$containerHandle, []);
        $presetNames = $containerConfig['presets'] ?? [];

        // All configured presets must have a terminal status.
        // A null/missing status means the job hasn't started or hasn't written yet.
        $conversions = $asset->get('video_conversions', []);

        foreach ($presetNames as $presetName) {
            $status = $conversions[$presetName]['status'] ?? null;

            if (! in_array($status, $terminalStates, true)) {
                return false;
            }
        }

        // Poster must be set (any non-null value = done, whether success or failure).
        $posterConfig = config('video-tools.poster', []);
        $posterEnabled = ! empty($posterConfig) && ($posterConfig['enabled'] ?? true) !== false;

        if ($posterEnabled && $asset->get('video_poster') === null) {
            return false;
        }

        // Transcription must have a terminal status if enabled for this container.
        $globalTranscription = config('video-tools.transcription.enabled', false);
        $containerTranscription = $containerConfig['transcription'] ?? null;
        $transcriptionEnabled = is_bool($containerTranscription)
            ? $containerTranscription
            : $globalTranscription;

        if ($transcriptionEnabled) {
            $transcription = $asset->get('video_transcription');

            if (! in_array($transcription['status'] ?? null, $terminalStates, true)) {
                return false;
            }
        }

        return true;
    }
}
