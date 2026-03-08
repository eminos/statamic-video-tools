<?php

namespace Eminos\StatamicVideoTools\Jobs;

use Carbon\Carbon;
use Eminos\StatamicVideoTools\Conditions\ConditionEvaluator;
use Eminos\StatamicVideoTools\Contracts\ConditionHandler;
use Eminos\StatamicVideoTools\Contracts\PresetHandler;
use Eminos\StatamicVideoTools\Events\VideoConversionCompleted;
use Eminos\StatamicVideoTools\Support\FiresVideoAssetProcessed;
use Eminos\StatamicVideoTools\Support\NormalizesDiskUrls;
use Eminos\StatamicVideoTools\Support\VideoToolsLogger;
use FFMpeg\Exception\ExceptionInterface;
use FFMpeg\Format\Video\X264;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use ProtoneMedia\LaravelFFMpeg\MediaOpener;
use ProtoneMedia\LaravelFFMpeg\Support\FFMpeg;
use Statamic\Facades\Asset as AssetFacade;

class ConvertVideoJob implements ShouldQueue
{
    use FiresVideoAssetProcessed, NormalizesDiskUrls, Queueable, VideoToolsLogger;

    /**
     * Stores details about the failed condition if any.
     *
     * @var array|null
     */
    protected $failedConditionDetails = null;

    /**
     * The number of times the job may be attempted.
     *
     * @var int
     */

    /**
     * The number of seconds the job can run before timing out.
     *
     * @var int
     */
    public $timeout = 3600; // 1 hour timeout, adjust as needed

    /**
     * The ID of the asset instance.
     *
     * @var string
     */
    public $assetId;

    /**
     * The conversion preset configuration.
     *
     * @var array
     */
    public $preset;

    /**
     * Create a new job instance.
     *
     * @param  string  $assetId  The ID of the asset to convert.
     * @param  array  $preset  The conversion preset configuration.
     * @return void
     */
    public function __construct(string $assetId, array $preset)
    {
        $this->assetId = $assetId;
        $this->preset = $preset;
    }

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        /** @var \Statamic\Assets\Asset $asset */
        $asset = AssetFacade::find($this->assetId);

        if (! $asset) {
            $this->logError("[VideoTools Job] Asset with ID '{$this->assetId}' not found. Skipping conversion.");

            return;
        }

        $presetName = $this->preset['name'];

        // Check if conditions are met before proceeding
        $conditionResult = $this->checkConditions($asset, $presetName);

        if (! $conditionResult['passed']) {
            $logMessage = "[VideoTools Job] Conditions not met for asset '{$asset->id()}' with preset '{$presetName}'. Skipping preset.";

            if (isset($this->failedConditionDetails)) {
                $logMessage .= " Failed condition: '{$this->failedConditionDetails['failed_condition']}' (Asset Value: ".json_encode($this->failedConditionDetails['asset_value']).', Expected Value: '.json_encode($this->failedConditionDetails['casted_condition_value']).').';
            } elseif (isset($conditionResult['failed_condition'])) {
                $logMessage .= " Reason: {$conditionResult['failed_condition']}";
            }

            $this->logInfo($logMessage);

            $this->updateAssetConversionStatus($asset, $presetName, 'skipped', [
                'reason' => $conditionResult['failed_condition'] ?? 'Conditions not met',
                'checked_at' => Carbon::now()->toIso8601String(),
            ]);

            return; // Stop processing this preset
        }

        // Acquire a distributed lock to prevent concurrent encodes of the same preset
        $lockKey = 'video_tools_convert_'.md5($this->assetId.'_'.$presetName);
        $lock = Cache::lock($lockKey, $this->timeout);

        if (! $lock->get()) {
            $this->logDebug("[VideoTools Job] Another worker is already encoding '{$presetName}' for '{$this->assetId}'. Skipping duplicate.", [
                'lock_key' => $lockKey,
            ]);

            return;
        }

        // Mark status as 'processing' before the actual conversion begins
        $this->updateAssetConversionStatus($asset, $presetName, 'processing', [
            'started_at' => Carbon::now()->toIso8601String(),
        ]);

        // Route HLS presets to a dedicated handler.
        if (($this->preset['type'] ?? null) === 'hls') {
            try {
                $this->handleHlsConversion($asset);
            } finally {
                $lock->release();
            }

            return;
        }

        $presetOptions = $this->preset['options'] ?? '';
        $presetExtension = $this->preset['extension'];
        $storageFilesystem = config('video-tools.storage_filesystem', 'public');

        // Source asset information
        $sourcePath = $asset->path();
        // Get the source disk name (handle) from the asset's container
        $sourceDiskName = $asset->containerHandle();

        // Get the Laravel Filesystem instance for the source disk
        $sourceFilesystem = Storage::disk($sourceDiskName);

        if (! $sourceFilesystem || ! $sourcePath) {
            $this->logError('[VideoTools Job] Could not get source filesystem or path for asset. Skipping conversion.');
            $this->updateAssetConversionStatus($asset, $presetName, 'failed', [
                'error' => 'Could not get source filesystem or path',
                'last_attempt' => Carbon::now()->toIso8601String(),
            ]);

            return;
        }

        // Target information
        $originalBasename = pathinfo($sourcePath, PATHINFO_FILENAME);
        $targetRelativeDir = "conversions/{$originalBasename}";
        $targetFilename = "{$originalBasename}_{$presetName}.{$presetExtension}";
        $targetRelativePath = "{$targetRelativeDir}/{$targetFilename}";

        // Get the target disk based on configuration
        /** @var \Illuminate\Filesystem\FilesystemAdapter $targetDisk */
        $targetDisk = Storage::disk($storageFilesystem);

        $this->logDebug("[VideoTools Job] Starting conversion for '{$sourcePath}' with preset '{$presetName}'.", [
            'asset_id' => $asset->id(),
            'preset' => $presetName,
            'source_path' => $sourcePath,
            'target_path' => $targetRelativePath,
            'storage_filesystem' => $storageFilesystem,
        ]);

        try {
            // Ensure the target directory exists on the target disk
            if (! $targetDisk->exists($targetRelativeDir)) {
                $this->logDebug("[VideoTools Job] Creating target directory: {$targetRelativeDir}");
                $targetDisk->makeDirectory($targetRelativeDir);
            }

            /** @var MediaOpener $video */
            $video = FFMpeg::fromFilesystem($sourceFilesystem)->open($sourcePath);

            // Apply options based on the preset configuration
            // Check if a handler class is specified
            if (isset($this->preset['handler'])) {
                $handlerClass = $this->preset['handler'];

                if (! class_exists($handlerClass)) {
                    throw new \Exception("Preset handler class '{$handlerClass}' not found for preset '{$presetName}'.");
                }

                $handler = app()->make($handlerClass);

                if (! $handler instanceof PresetHandler) {
                    throw new \Exception("Preset handler class '{$handlerClass}' must implement the PresetHandler interface for preset '{$presetName}'.");
                }

                // Apply transformations using the handler
                // The handler's apply method should receive the Media object and return it
                $video = $handler->apply($video);

                // Ensure the handler returned an object with an export method
                if (! method_exists($video, 'export')) {
                    $errorMessage = "Preset handler '{$handlerClass}' for preset '{$presetName}' did not return an object with an export() method.";
                    $this->logError('[VideoTools Job] '.$errorMessage);
                    throw new \Exception($errorMessage);
                }
            }

            /** @var \ProtoneMedia\LaravelFFMpeg\Exporters\Exporter $exporter */
            $exporter = $video->export(); // Get the exporter instance

            // Apply raw options if specified (after handler, if any)
            if (isset($this->preset['options'])) {
                // Use raw FFmpeg options string
                $presetOptions = $this->preset['options'];
                $optionsArray = explode(' ', $presetOptions);
                $additionalParameters = array_filter($optionsArray, 'strlen');

                if (! empty($additionalParameters)) {
                    // Apply raw options as additional parameters to the exporter
                    $exporter->addFilter($additionalParameters);
                }
            } else {
                // If no handler and no options, throw an exception
                if (! isset($this->preset['handler'])) {
                    throw new \Exception("Preset '{$presetName}' must have either an 'options' or a 'handler' defined.");
                }
            }

            // Save the converted video using the exporter
            $exporter->toDisk($storageFilesystem)->save($targetRelativePath);

            $this->logInfo("[VideoTools Job] Successfully converted '{$sourcePath}' with preset '{$presetName}'. Output: {$targetRelativePath}");

            // Get technical details of the converted video (best-effort — probe failure won't fail the job)
            $videoDetails = [];
            $formatDetails = [];
            $this->logDebug('[VideoTools Job] Probing converted file.', [
                'path' => $targetRelativePath,
                'file_exists' => $targetDisk->exists($targetRelativePath),
                'file_size_bytes' => $targetDisk->exists($targetRelativePath) ? $targetDisk->size($targetRelativePath) : 0,
            ]);
            try {
                $convertedVideo = FFMpeg::fromDisk($storageFilesystem)->open($targetRelativePath);
                $format = $convertedVideo->getFormat();
                $streams = $convertedVideo->getStreams();

                $videoStream = null;
                foreach ($streams as $stream) {
                    if ($stream->isVideo()) {
                        $videoStream = $stream;
                        break;
                    }
                }

                if ($videoStream) {
                    $videoDetails = [
                        'codec' => $videoStream->get('codec_name'),
                        'width' => $videoStream->get('width'),
                        'height' => $videoStream->get('height'),
                        'frame_rate' => $videoStream->get('avg_frame_rate'),
                    ];
                }

                $formatDetails = [
                    'duration' => $format->get('duration'),
                    'bitrate' => $format->get('bitrate'),
                ];
            } catch (\Throwable $probeException) {
                $fileSize = $targetDisk->exists($targetRelativePath) ? $targetDisk->size($targetRelativePath) : 0;
                $this->logError("[VideoTools Job] Could not probe converted file '{$targetRelativePath}' — marking complete without technical details.", [
                    'error' => $probeException->getMessage(),
                    'file_exists' => $targetDisk->exists($targetRelativePath),
                    'file_size_bytes' => $fileSize,
                    'previous' => $probeException->getPrevious() ? $probeException->getPrevious()->getMessage() : null,
                ]);
            }

            // Determine MIME type based on extension
            $mimeTypes = \Symfony\Component\Mime\MimeTypes::getDefault()->getMimeTypes($presetExtension);
            $mimeType = $mimeTypes[0] ?? 'video/'.$presetExtension;

            $additionalData = array_merge($videoDetails, $formatDetails, [
                'type' => $mimeType,
            ]);

            // Update the asset's meta data with conversion information
            $this->updateAssetConversionStatus($asset, $presetName, 'completed', array_merge([
                'filename' => $targetFilename,
                'path' => $targetRelativePath,
                'disk' => $storageFilesystem,
                'url' => $this->diskUrl($targetDisk, $targetRelativePath),
                'size' => $targetDisk->size($targetRelativePath),
                'last_modified' => $targetDisk->lastModified($targetRelativePath),
            ], $additionalData));

            $this->logInfo("[VideoTools Job] Updated asset metadata with conversion information: {$targetRelativePath}");
        } catch (ExceptionInterface $exception) {
            /** @var \ExceptionInterface $exception */
            $this->logError("[VideoTools Job] FFmpeg conversion failed for '{$sourcePath}' with preset '{$presetName}'.", [
                'asset_id' => $asset->id(),
                'preset' => $presetName,
                'error' => $exception->getMessage(),
            ]);

            $this->updateAssetConversionStatus($asset, $presetName, 'failed', [
                'error' => $exception->getMessage(),
                'last_attempt' => Carbon::now()->toIso8601String(),
            ]);

            // Optionally, clean up the failed output file if it exists
            if ($targetDisk->exists($targetRelativePath)) {
                $targetDisk->delete($targetRelativePath);
            }

            // Re-throw the exception to let Laravel handle the job failure (retry/fail)
            throw $exception;
        } catch (\Exception $e) {
            $this->logError("[VideoTools Job] An unexpected error occurred during conversion for '{$sourcePath}' with preset '{$presetName}'.", [
                'asset_id' => $asset->id(),
                'preset' => $presetName,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            $this->updateAssetConversionStatus($asset, $presetName, 'failed', [
                'error' => $e->getMessage(),
                'last_attempt' => Carbon::now()->toIso8601String(),
            ]);

            // Re-throw to fail the job
            throw $e;
        } finally {
            $lock->release();
        }
    }

    /**
     * Handle HLS adaptive streaming conversion using the pbmedia HLS builder.
     */
    private function handleHlsConversion(\Statamic\Assets\Asset $asset): void
    {
        $presetName = $this->preset['name'];
        $streams = $this->preset['streams'] ?? [];
        $segmentDuration = (int) ($this->preset['segment_duration'] ?? 6);
        $storageFilesystem = config('video-tools.storage_filesystem', 'public');

        $sourcePath = $asset->path();
        $sourceDiskName = $asset->containerHandle();
        $sourceFilesystem = Storage::disk($sourceDiskName);

        if (! $sourceFilesystem || ! $sourcePath) {
            $this->logError('[VideoTools Job] Could not get source filesystem or path for HLS conversion. Skipping.');
            $this->updateAssetConversionStatus($asset, $presetName, 'failed', [
                'error' => 'Could not get source filesystem or path',
                'last_attempt' => Carbon::now()->toIso8601String(),
            ]);

            return;
        }

        if (empty($streams)) {
            $this->logError("[VideoTools Job] HLS preset '{$presetName}' has no streams defined. Skipping.");
            $this->updateAssetConversionStatus($asset, $presetName, 'failed', [
                'error' => "HLS preset '{$presetName}' has no streams defined.",
                'last_attempt' => Carbon::now()->toIso8601String(),
            ]);

            return;
        }

        $originalBasename = pathinfo($sourcePath, PATHINFO_FILENAME);
        $targetRelativeDir = "conversions/{$originalBasename}/{$presetName}";
        $targetFilename = "{$originalBasename}_{$presetName}.m3u8";
        $targetRelativePath = "{$targetRelativeDir}/{$targetFilename}";

        /** @var \Illuminate\Filesystem\FilesystemAdapter $targetDisk */
        $targetDisk = Storage::disk($storageFilesystem);

        $this->logDebug("[VideoTools Job] Starting HLS conversion for '{$sourcePath}' with preset '{$presetName}'.", [
            'asset_id' => $asset->id(),
            'preset' => $presetName,
            'streams' => count($streams),
            'segment_duration' => $segmentDuration,
            'target_path' => $targetRelativePath,
        ]);

        try {
            if (! $targetDisk->exists($targetRelativeDir)) {
                $this->logDebug("[VideoTools Job] Creating target directory: {$targetRelativeDir}");
                $targetDisk->makeDirectory($targetRelativeDir);
            }

            $video = FFMpeg::fromFilesystem($sourceFilesystem)->open($sourcePath);

            $exporter = $video->exportForHLS()->setSegmentLength($segmentDuration);

            foreach ($streams as $stream) {
                $format = (new X264)
                    ->setKiloBitrate((int) ($stream['bitrate'] ?? 1500))
                    ->setAudioKiloBitrate((int) ($stream['audio_bitrate'] ?? 128));

                $width = (int) ($stream['width'] ?? 1280);
                $height = (int) ($stream['height'] ?? 720);

                $exporter->addFormat($format, function ($media) use ($width, $height) {
                    $media->scale($width, $height);
                });
            }

            $exporter->toDisk($storageFilesystem)->save($targetRelativePath);

            $this->logInfo("[VideoTools Job] HLS conversion completed for '{$sourcePath}' with preset '{$presetName}'. Playlist: {$targetRelativePath}");

            $this->updateAssetConversionStatus($asset, $presetName, 'completed', [
                'type' => 'hls',
                'filename' => $targetFilename,
                'path' => $targetRelativePath,
                'disk' => $storageFilesystem,
                'url' => $this->diskUrl($targetDisk, $targetRelativePath),
                'streams' => $streams,
                'stream_count' => count($streams),
                'segment_duration' => $segmentDuration,
            ]);
        } catch (ExceptionInterface $exception) {
            $this->logError("[VideoTools Job] FFmpeg HLS conversion failed for '{$sourcePath}' with preset '{$presetName}'.", [
                'asset_id' => $asset->id(),
                'preset' => $presetName,
                'error' => $exception->getMessage(),
            ]);

            $this->updateAssetConversionStatus($asset, $presetName, 'failed', [
                'error' => $exception->getMessage(),
                'last_attempt' => Carbon::now()->toIso8601String(),
            ]);

            throw $exception;
        } catch (\Exception $e) {
            $this->logError("[VideoTools Job] Unexpected error during HLS conversion for '{$sourcePath}' with preset '{$presetName}'.", [
                'asset_id' => $asset->id(),
                'preset' => $presetName,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            $this->updateAssetConversionStatus($asset, $presetName, 'failed', [
                'error' => $e->getMessage(),
                'last_attempt' => Carbon::now()->toIso8601String(),
            ]);

            throw $e;
        }
    }

    /**
     * Check if the conditions for the preset are met.
     *
     * @return array An array containing the evaluation result and details.
     */
    private function checkConditions(\Statamic\Assets\Asset $asset, string $presetName): array
    {
        // If no conditions or condition handler are defined, conditions are considered met.
        if (! isset($this->preset['conditions']) && ! isset($this->preset['condition_handler'])) {
            return ['passed' => true];
        }

        // Use custom condition handler if specified
        if (isset($this->preset['condition_handler'])) {
            $handlerClass = $this->preset['condition_handler'];

            if (! class_exists($handlerClass)) {
                $this->logError("[VideoTools Job] Condition handler class '{$handlerClass}' not found for preset '{$presetName}'.");

                return ['passed' => false, 'failed_condition' => "Condition handler class '{$handlerClass}' not found."];
            }

            $handler = app()->make($handlerClass);

            if (! $handler instanceof ConditionHandler) {
                $this->logError("[VideoTools Job] Condition handler class '{$handlerClass}' must implement the ConditionHandler interface for preset '{$presetName}'.");

                return ['passed' => false, 'failed_condition' => "Condition handler class '{$handlerClass}' does not implement ConditionHandler interface."];
            }

            // Assuming the custom handler returns a boolean, we wrap it in the new array format.
            // If the custom handler should provide more details, its signature would need to change.
            $passes = $handler->passes($asset, $this->preset);

            return ['passed' => $passes, 'failed_condition' => $passes ? null : 'Custom condition handler failed.'];
        }

        // Use string-based conditions if specified
        if (isset($this->preset['conditions']) && is_array($this->preset['conditions'])) {
            $evaluator = app()->make(ConditionEvaluator::class, ['asset' => $asset]);
            foreach ($this->preset['conditions'] as $conditionString) {
                $result = $evaluator->evaluate($conditionString);
                if (! $result['passed']) {
                    $this->failedConditionDetails = $result; // Store failed details

                    return [
                        'passed' => false,
                        'failed_condition' => $result['failed_condition'] ?? $conditionString,
                    ];
                }
            }

            return ['passed' => true]; // All conditions passed
        }

        // Conditions key is set but not an array or handler
        $errorMessage = "[VideoTools Job] Conditions for preset '{$presetName}' must be an array of strings or a condition_handler class.";
        $this->logError($errorMessage);

        return ['passed' => false, 'failed_condition' => $errorMessage];
    }

    /**
     * Update the asset's video conversion status metadata.
     */
    private function updateAssetConversionStatus(\Statamic\Assets\Asset $asset, string $presetName, string $status, array $data = []): void
    {
        $terminalStates = ['completed', 'failed', 'skipped'];
        $isTerminal = in_array($status, $terminalStates, true);

        // Re-fetch the asset before each write to avoid overwriting concurrent job writes
        // (poster job, animated thumbnail job, other preset jobs all run in parallel)
        $fresh = AssetFacade::find($asset->id());
        if (! $fresh || ! $fresh->exists()) {
            $this->logDebug("[VideoTools Job] Asset '{$asset->id()}' no longer exists on disk. Skipping meta save.");

            // Still check completion so VideoAssetProcessed can fire if all other jobs are done.
            if ($isTerminal) {
                $this->checkAndFireIfComplete($asset->id());
            }

            return;
        }

        $conversions = $fresh->get('video_conversions') ?? [];
        $conversions[$presetName] = array_merge(['status' => $status], $data);
        $fresh->set('video_conversions', $conversions);
        $fresh->save();

        if ($isTerminal) {
            if ($status === 'completed') {
                event(new VideoConversionCompleted($fresh, $presetName, $conversions[$presetName]));
            }

            $this->checkAndFireIfComplete($fresh->id());
        }
    }
}
