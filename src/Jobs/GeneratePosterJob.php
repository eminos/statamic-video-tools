<?php

namespace Eminos\StatamicVideoTools\Jobs;

use Eminos\StatamicVideoTools\Support\FiresVideoAssetProcessed;
use Eminos\StatamicVideoTools\Support\NormalizesDiskUrls;
use Eminos\StatamicVideoTools\Support\VideoToolsLogger;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Storage;
use ProtoneMedia\LaravelFFMpeg\Support\FFMpeg;
use Statamic\Facades\Asset as AssetFacade;

class GeneratePosterJob implements ShouldQueue
{
    use FiresVideoAssetProcessed, NormalizesDiskUrls, Queueable, VideoToolsLogger;

    /**
     * The number of times the job may be attempted.
     */

    /**
     * The number of seconds the job can run before timing out.
     */
    public int $timeout = 120;

    /**
     * The ID of the asset instance.
     */
    public string $assetId;

    public bool $force;

    /**
     * Create a new job instance.
     */
    public function __construct(string $assetId, bool $force = false)
    {
        $this->assetId = $assetId;
        $this->force = $force;
    }

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        try {
            $this->doHandle();
        } finally {
            $this->checkAndFireIfComplete($this->assetId);
        }
    }

    private function doHandle(): void
    {
        $asset = AssetFacade::find($this->assetId);

        if (! $asset) {
            $this->logError("[VideoTools Poster] Asset with ID '{$this->assetId}' not found. Skipping poster generation.");

            return;
        }

        $config = config('video-tools.poster', []);

        if (empty($config) || ($config['enabled'] ?? true) === false) {
            $this->logDebug('[VideoTools Poster] Poster generation is disabled.');

            return;
        }

        // Check if poster already exists (skip unless force)
        $existingPoster = $asset->get('video_poster');
        if ($existingPoster && ! $this->force) {
            $this->logDebug("[VideoTools Poster] Poster already exists for asset '{$asset->id()}'. Skipping.");

            return;
        }

        $sourcePath = $asset->path();
        $sourceDiskName = $asset->containerHandle();
        $sourceFilesystem = Storage::disk($sourceDiskName);

        if (! $sourceFilesystem || ! $sourcePath) {
            $this->logError('[VideoTools Poster] Could not get source filesystem or path. Skipping.');

            return;
        }

        $storageFilesystem = config('video-tools.storage_filesystem', 'public');
        $targetDisk = Storage::disk($storageFilesystem);

        $originalBasename = pathinfo($sourcePath, PATHINFO_FILENAME);
        $targetRelativeDir = "conversions/{$originalBasename}";
        $posterFilename = "{$originalBasename}_poster.jpg";
        $posterRelativePath = "{$targetRelativeDir}/{$posterFilename}";

        $atSecond = $this->parseTimeToSeconds($config['at'] ?? 1);
        $quality = (int) ($config['quality'] ?? 90);

        $this->logDebug("[VideoTools Poster] Generating poster for '{$sourcePath}'.", [
            'asset_id' => $asset->id(),
            'at_second' => $atSecond,
            'quality' => $quality,
        ]);

        try {
            // Ensure the target directory exists
            if (! $targetDisk->exists($targetRelativeDir)) {
                $targetDisk->makeDirectory($targetRelativeDir);
            }

            // Get the frame from the video at full resolution (no scale filter)
            $media = FFMpeg::fromFilesystem($sourceFilesystem)
                ->open($sourcePath)
                ->getFrameFromSeconds($atSecond);

            $media->export()
                ->toDisk($storageFilesystem)
                ->save($posterRelativePath);

            // Re-compress with desired quality (skip only when quality is already maximum)
            if ($quality !== 100) {
                $this->recompressJpegWithQuality($targetDisk, $posterRelativePath, $quality);
            }

            // Store poster data on the asset
            $posterData = [
                'path' => $posterRelativePath,
                'disk' => $storageFilesystem,
                'url' => $this->diskUrl($targetDisk, $posterRelativePath),
            ];

            // Re-fetch the asset before saving to avoid overwriting concurrent job writes
            $asset = AssetFacade::find($this->assetId);
            if (! $asset || ! $asset->exists()) {
                $this->logDebug("[VideoTools Poster] Asset '{$this->assetId}' no longer exists. Skipping meta save.");

                return;
            }
            $asset->set('video_poster', $posterData);
            $asset->save();

            $this->logInfo("[VideoTools Poster] Generated poster for '{$sourcePath}': {$posterRelativePath}");
        } catch (\Throwable $e) {
            $this->logError("[VideoTools Poster] Failed to generate poster for '{$sourcePath}'.", [
                'error' => $e->getMessage(),
            ]);

            // Write a failure status so the completion check knows this job is done.
            // Without this, video_poster would remain null and VideoAssetProcessed
            // would never fire for this asset.
            $failed = AssetFacade::find($this->assetId);
            if ($failed && $failed->exists()) {
                $failed->set('video_poster', ['status' => 'failed', 'error' => $e->getMessage()]);
                $failed->save();
            }
        }
    }

    /**
     * Parse time value to seconds.
     *
     * Supports:
     * - Numeric values (int/float) as seconds
     * - Timecode strings like '00:00:01' or '00:01:30.5'
     */
    private function parseTimeToSeconds(mixed $time): float
    {
        if (is_numeric($time)) {
            return (float) $time;
        }

        if (is_string($time) && preg_match('/^(\d+):(\d+):(\d+(?:\.\d+)?)$/', $time, $matches)) {
            $hours = (int) $matches[1];
            $minutes = (int) $matches[2];
            $seconds = (float) $matches[3];

            return ($hours * 3600) + ($minutes * 60) + $seconds;
        }

        // Default fallback
        return 1.0;
    }

    /**
     * Re-compress a JPEG file with the specified quality using GD.
     */
    private function recompressJpegWithQuality(
        \Illuminate\Filesystem\FilesystemAdapter $disk,
        string $path,
        int $quality
    ): void {
        if (! function_exists('imagecreatefromjpeg')) {
            $this->logDebug('[VideoTools Poster] GD extension not available, skipping JPEG quality adjustment.');

            return;
        }

        try {
            $contents = $disk->get($path);
            $image = imagecreatefromstring($contents);

            if ($image === false) {
                return;
            }

            $tempPath = sys_get_temp_dir().'/video-tools-poster-'.uniqid().'.jpg';
            imagejpeg($image, $tempPath, $quality);
            imagedestroy($image);

            $disk->put($path, file_get_contents($tempPath));
            @unlink($tempPath);
        } catch (\Throwable $e) {
            $this->logDebug('[VideoTools Poster] JPEG quality adjustment failed, keeping original.', [
                'error' => $e->getMessage(),
            ]);
        }
    }
}
