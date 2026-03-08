<?php

namespace Eminos\StatamicVideoTools\Jobs;

use Eminos\StatamicVideoTools\Support\NormalizesDiskUrls;
use Eminos\StatamicVideoTools\Support\VideoToolsLogger;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Storage;
use ProtoneMedia\LaravelFFMpeg\Support\FFMpeg;
use Statamic\Facades\Asset as AssetFacade;

/**
 * Generate an animated WebP thumbnail for the Control Panel asset browser.
 *
 * This job extracts ~10 evenly-spaced frames from the video and encodes them
 * as an animated WebP at 400x400 pixels. The result is stored in the asset's
 * `video_cp_thumbnail` metadata and used by the CP for video previews.
 *
 * The animated WebP is generated entirely by FFmpeg, so it works on any server
 * regardless of PHP image driver (GD/Imagick/libvips).
 */
class GenerateAnimatedThumbnailJob implements ShouldQueue
{
    use NormalizesDiskUrls, Queueable, VideoToolsLogger;

    /**
     * The number of times the job may be attempted.
     */

    /**
     * The number of seconds the job can run before timing out.
     */
    public int $timeout = 180;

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
        $asset = AssetFacade::find($this->assetId);

        if (! $asset) {
            $this->logError("[VideoTools AnimatedThumb] Asset with ID '{$this->assetId}' not found. Skipping.");

            return;
        }

        $cpConfig = config('video-tools.cp_thumbnail', []);

        // Only run if cp_thumbnail is enabled AND animated is true
        if (empty($cpConfig) || ($cpConfig['enabled'] ?? true) === false) {
            $this->logDebug('[VideoTools AnimatedThumb] CP thumbnail is disabled.');

            return;
        }

        if (($cpConfig['animated'] ?? false) !== true) {
            $this->logDebug('[VideoTools AnimatedThumb] Animated CP thumbnail is not enabled.');

            return;
        }

        // Check if animated thumbnail already exists (skip unless force)
        $existingThumb = $asset->get('video_cp_thumbnail');
        if ($existingThumb && ! $this->force) {
            $this->logDebug("[VideoTools AnimatedThumb] Animated thumbnail already exists for asset '{$asset->id()}'. Skipping.");

            return;
        }

        $sourcePath = $asset->path();
        $sourceDiskName = $asset->containerHandle();
        $sourceFilesystem = Storage::disk($sourceDiskName);

        if (! $sourceFilesystem || ! $sourcePath) {
            $this->logError('[VideoTools AnimatedThumb] Could not get source filesystem or path. Skipping.');

            return;
        }

        $storageFilesystem = config('video-tools.storage_filesystem', 'public');
        $targetDisk = Storage::disk($storageFilesystem);

        $originalBasename = pathinfo($sourcePath, PATHINFO_FILENAME);
        $targetRelativeDir = "conversions/{$originalBasename}";
        $thumbFilename = "{$originalBasename}_cp_thumb.webp";
        $thumbRelativePath = "{$targetRelativeDir}/{$thumbFilename}";

        $this->logDebug("[VideoTools AnimatedThumb] Generating animated thumbnail for '{$sourcePath}'.", [
            'asset_id' => $asset->id(),
        ]);

        try {
            // Ensure the target directory exists
            if (! $targetDisk->exists($targetRelativeDir)) {
                $targetDisk->makeDirectory($targetRelativeDir);
            }

            // Get video info to calculate frame interval
            $video = FFMpeg::fromFilesystem($sourceFilesystem)->open($sourcePath);
            $format = $video->getFormat();
            $streams = $video->getStreams();

            // Get video stream for frame rate
            $videoStream = null;
            foreach ($streams as $stream) {
                if ($stream->isVideo()) {
                    $videoStream = $stream;
                    break;
                }
            }

            if (! $videoStream) {
                $this->logError("[VideoTools AnimatedThumb] No video stream found in '{$sourcePath}'. Skipping.");

                return;
            }

            // Calculate total frames and interval for ~10 frames
            $duration = (float) ($format->get('duration') ?? 0);
            $frameRateStr = $videoStream->get('avg_frame_rate') ?? '30/1';

            // Parse frame rate (can be "30/1" or "29.97")
            $frameRate = $this->parseFrameRate($frameRateStr);
            $totalFrames = max(1, (int) ($duration * $frameRate));

            // We want ~10 evenly-spaced frames
            $targetFrameCount = 10;
            $interval = max(1, (int) floor($totalFrames / $targetFrameCount));

            $this->logDebug("[VideoTools AnimatedThumb] Video info: duration={$duration}s, fps={$frameRate}, total_frames={$totalFrames}, interval={$interval}");

            // Build the complex filter for animated WebP:
            // 1. Select every Nth frame
            // 2. Scale to 400x400 with aspect ratio preserved
            // 3. Pad to 400x400 centered (for non-square videos)
            // 4. Set output frame rate to ~2fps for slow cycling
            $filterComplex = "select='not(mod(n\\,{$interval}))',scale=400:400:force_original_aspect_ratio=decrease,pad=400:400:(ow-iw)/2:(oh-ih)/2,setpts=N/2/TB";

            // Use raw FFmpeg command via the exporter's addFilter
            $video->export()
                ->addFilter([
                    '-vf', $filterComplex,
                    '-loop', '0',           // Infinite loop
                    '-c:v', 'libwebp',      // WebP codec
                    '-quality', '80',       // Quality 0-100
                    '-preset', 'default',   // Encoding preset
                    '-an',                  // No audio
                    '-fps_mode', 'vfr',     // Variable frame rate
                ])
                ->toDisk($storageFilesystem)
                ->save($thumbRelativePath);

            // Store thumbnail data on the asset
            $thumbData = [
                'path' => $thumbRelativePath,
                'disk' => $storageFilesystem,
                'url' => $this->diskUrl($targetDisk, $thumbRelativePath),
            ];

            // Re-fetch the asset before saving to avoid overwriting concurrent job writes
            $asset = AssetFacade::find($this->assetId);
            if (! $asset || ! $asset->exists()) {
                $this->logDebug("[VideoTools AnimatedThumb] Asset '{$this->assetId}' no longer exists. Skipping meta save.");

                return;
            }
            $asset->set('video_cp_thumbnail', $thumbData);
            $asset->save();

            $this->logInfo("[VideoTools AnimatedThumb] Generated animated thumbnail for '{$sourcePath}': {$thumbRelativePath}");
        } catch (\Throwable $e) {
            $this->logError("[VideoTools AnimatedThumb] Failed to generate animated thumbnail for '{$sourcePath}'.", [
                'error' => $e->getMessage(),
            ]);
            // Animated thumbnail failure is non-fatal - don't rethrow
        }
    }

    /**
     * Parse frame rate string to float.
     *
     * Handles formats like "30/1", "30000/1001", "29.97"
     */
    private function parseFrameRate(string $frameRateStr): float
    {
        if (str_contains($frameRateStr, '/')) {
            $parts = explode('/', $frameRateStr);
            $numerator = (float) ($parts[0] ?? 30);
            $denominator = (float) ($parts[1] ?? 1);

            return $denominator > 0 ? $numerator / $denominator : 30.0;
        }

        $rate = (float) $frameRateStr;

        return $rate > 0 ? $rate : 30.0;
    }
}
