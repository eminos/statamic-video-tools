<?php

namespace Eminos\StatamicVideoTools\Jobs;

use Eminos\StatamicVideoTools\Contracts\PromptResolver;
use Eminos\StatamicVideoTools\Support\FiresVideoAssetProcessed;
use Eminos\StatamicVideoTools\Support\NormalizesDiskUrls;
use Eminos\StatamicVideoTools\Support\VideoToolsLogger;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Statamic\Assets\Asset;
use Statamic\Facades\Asset as AssetFacade;
use Symfony\Component\Process\Process;

class GenerateTranscriptionJob implements ShouldQueue
{
    use FiresVideoAssetProcessed, NormalizesDiskUrls, Queueable, VideoToolsLogger;

    /**
     * The number of times the job may be attempted.
     */

    /**
     * The number of seconds the job can run before timing out.
     * Overridden at construction time from config('video-tools.transcription.timeout').
     * Large whisper models (large-v3) on a long video can take 20–60+ minutes.
     */
    public int $timeout = 3600;

    /**
     * The ID of the asset instance.
     */
    public string $assetId;

    public bool $force;

    /**
     * Optional per-field transcription prompt (overrides global config when non-empty).
     * Set by the dispatcher when a field-level prompt is configured in the blueprint.
     */
    public string $fieldPrompt;

    /**
     * Create a new job instance.
     */
    public function __construct(string $assetId, bool $force = false, string $fieldPrompt = '')
    {
        $this->assetId = $assetId;
        $this->force = $force;
        $this->fieldPrompt = $fieldPrompt;
        $configTimeout = (int) config('video-tools.transcription.timeout', 3600);
        $this->timeout = $configTimeout > 0 ? $configTimeout : 86400; // 0 in config = no limit → 24h ceiling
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
            $this->logError("[VideoTools Transcription] Asset with ID '{$this->assetId}' not found. Skipping.");

            return;
        }

        // Check if transcription is enabled
        if (! config('video-tools.transcription.enabled', false)) {
            $this->logDebug('[VideoTools Transcription] Transcription is disabled.');

            return;
        }

        // Check if transcription already exists (skip unless force)
        $existing = $asset->get('video_transcription');
        if ($existing && ($existing['status'] ?? null) === 'completed' && ! $this->force) {
            $this->logDebug("[VideoTools Transcription] Transcription already exists for asset '{$asset->id()}'. Skipping.");

            return;
        }

        // Write processing status immediately so the CP fieldtype shows correct state and starts polling
        if ($asset->exists()) {
            $asset->set('video_transcription', ['status' => 'processing']);
            $asset->save();
        }

        $binaryPath = config('video-tools.transcription.binary');
        $modelPath = config('video-tools.transcription.model');

        // Verify binary and model exist
        if (! File::exists($binaryPath)) {
            $this->saveFailure($asset, "Whisper binary not found at: {$binaryPath}. Run: php artisan video-tools:download-whisper");

            return;
        }

        if (! File::exists($modelPath)) {
            $this->saveFailure($asset, "Whisper model not found at: {$modelPath}. Run: php artisan video-tools:download-whisper");

            return;
        }

        $sourcePath = $asset->path();
        $sourceDiskName = $asset->containerHandle();
        $sourceDisk = Storage::disk($sourceDiskName);

        if (! $sourceDisk || ! $sourcePath) {
            $this->saveFailure($asset, 'Could not get source filesystem or path.');

            return;
        }

        // Get the local file path for whisper.cpp
        $localSourcePath = $this->getLocalPath($sourceDisk, $sourcePath);

        if (! $localSourcePath || ! File::exists($localSourcePath)) {
            $this->saveFailure($asset, 'Could not access video file locally.');

            return;
        }

        // Check that the video has at least one audio stream before running Whisper
        if (! $this->hasAudioStream($localSourcePath)) {
            $this->logDebug("[VideoTools Transcription] No audio stream found in '{$sourcePath}'. Skipping transcription.");
            $fresh = AssetFacade::find($this->assetId);
            if ($fresh) {
                $fresh->set('video_transcription', [
                    'status' => 'skipped',
                    'reason' => 'No audio stream found in the video file.',
                ]);
                $fresh->save();
            }

            return;
        }

        $storageFilesystem = config('video-tools.storage_filesystem', 'public');
        $targetDisk = Storage::disk($storageFilesystem);
        $originalBasename = pathinfo($sourcePath, PATHINFO_FILENAME);
        $targetRelativeDir = "conversions/{$originalBasename}";

        // Create temp directory for whisper output and WAV conversion
        $tempDir = sys_get_temp_dir().'/video-tools-transcription-'.uniqid();
        File::ensureDirectoryExists($tempDir);

        $outputBase = "{$tempDir}/{$originalBasename}_transcription";
        $wavPath = "{$tempDir}/{$originalBasename}.wav";

        $this->logDebug("[VideoTools Transcription] Generating transcription for '{$sourcePath}'.", [
            'asset_id' => $asset->id(),
            'binary' => $binaryPath,
            'model' => $modelPath,
        ]);

        try {
            // whisper.cpp requires 16kHz mono WAV — convert using FFmpeg first
            // Use the same binary path as the rest of the addon (laravel-ffmpeg config)
            $ffmpegBinaries = config('laravel-ffmpeg.ffmpeg.binaries', 'ffmpeg');
            $ffmpegPath = is_array($ffmpegBinaries) ? $ffmpegBinaries[0] : $ffmpegBinaries;
            $this->logDebug('[VideoTools Transcription] Converting audio to 16kHz mono WAV.');
            $convert = new Process([
                $ffmpegPath,
                '-i', $localSourcePath,
                '-ar', '16000',
                '-ac', '1',
                '-c:a', 'pcm_s16le',
                '-y',
                $wavPath,
            ]);
            $convert->setTimeout(120);
            $convert->run();
            if (! $convert->isSuccessful()) {
                $this->saveFailure($asset, 'FFmpeg WAV conversion failed: '.$convert->getErrorOutput());

                return;
            }

            // Run whisper.cpp with all output formats
            $language = config('video-tools.transcription.language', 'auto');
            $languageArg = $language === 'auto' ? [] : ['--language', $language];

            $extraArgs = array_values((array) config('video-tools.transcription.extra_args', []));

            $prompt = $this->resolvePrompt($asset);
            // --prompt seeds the decoder context for the first segment only.
            // whisper-cli does not expose --carry-initial-prompt as a flag (it exists only in
            // the C API / Ruby bindings). Brand names mentioned later in the video may still be
            // missed; a larger model is the most reliable fix for proper noun recognition.
            $promptArg = $prompt !== '' ? ['--prompt', $prompt] : [];

            $command = array_merge([
                $binaryPath,
                '--model', $modelPath,
                '--output-vtt',
                '--output-srt',
                '--output-txt',
                '--output-json',
                '--output-file', $outputBase,
            ], $languageArg, $promptArg, $extraArgs, [
                $wavPath,  // pass the WAV, not the original video
            ]);

            $process = new Process($command);
            $process->setTimeout($this->timeout - 30); // Leave buffer for post-processing

            $this->logDebug('[VideoTools Transcription] Running whisper command.', [
                'command' => $process->getCommandLine(),
            ]);
            $process->run();

            if (! $process->isSuccessful()) {
                $this->saveFailure($asset, 'Whisper process failed: '.$process->getErrorOutput());
                $this->cleanupTempDir($tempDir);

                return;
            }

            // Parse JSON to get detected language
            $jsonPath = "{$outputBase}.json";
            $detectedLanguage = 'unknown';

            if (File::exists($jsonPath)) {
                $jsonContent = json_decode(File::get($jsonPath), true);
                $detectedLanguage = $jsonContent['result']['language'] ?? $jsonContent['language'] ?? 'unknown';
            }

            // Generate the transcript format from JSON
            $this->generateTranscriptFormat($outputBase);

            // Copy requested formats to storage
            $requestedFormats = config('video-tools.transcription.formats', ['vtt', 'srt', 'txt', 'transcript', 'json']);
            $transcriptionData = [
                'status' => 'completed',
                'language' => $detectedLanguage,
            ];

            // Ensure target directory exists
            if (! $targetDisk->exists($targetRelativeDir)) {
                $targetDisk->makeDirectory($targetRelativeDir);
            }

            // Map format names to file extensions
            $formatExtensions = [
                'vtt' => 'vtt',
                'srt' => 'srt',
                'txt' => 'txt',
                'transcript' => 'transcript.txt',
                'json' => 'json',
            ];

            foreach ($requestedFormats as $format) {
                $extension = $formatExtensions[$format] ?? $format;
                $tempFile = "{$outputBase}.{$extension}";

                if (! File::exists($tempFile)) {
                    $this->logDebug("[VideoTools Transcription] Format '{$format}' not found at expected path.", [
                        'expected' => $tempFile,
                    ]);

                    continue;
                }

                $targetFilename = "{$originalBasename}_transcription.{$extension}";
                $targetPath = "{$targetRelativeDir}/{$targetFilename}";

                // Apply substitutions (correct brand names / proper nouns) before saving
                $content = $this->applySubstitutions(File::get($tempFile));

                // Copy to storage disk
                $targetDisk->put($targetPath, $content);

                $transcriptionData[$format] = [
                    'path' => $targetPath,
                    'disk' => $storageFilesystem,
                    'url' => $this->diskUrl($targetDisk, $targetPath),
                ];
            }

            // Cleanup temp directory
            $this->cleanupTempDir($tempDir);

            // Re-fetch asset before saving to avoid overwriting concurrent job writes
            $asset = AssetFacade::find($this->assetId);
            if (! $asset || ! $asset->exists()) {
                $this->logDebug("[VideoTools Transcription] Asset '{$this->assetId}' no longer exists. Skipping meta save.");

                return;
            }
            $asset->set('video_transcription', $transcriptionData);
            $asset->save();

            $this->logInfo("[VideoTools Transcription] Generated transcription for '{$sourcePath}'.", [
                'language' => $detectedLanguage,
                'formats' => array_keys(array_filter($transcriptionData, fn ($v) => is_array($v))),
            ]);
        } catch (\Throwable $e) {
            $this->cleanupTempDir($tempDir);
            $this->saveFailure($asset, $e->getMessage());
        }
    }

    /**
     * Generate the human-readable transcript format from JSON.
     *
     * Groups segments into paragraphs based on timing gaps (>1.5s) or segment count (~5).
     * Formats as: [H:MM:SS] Paragraph text.\n\n
     */
    private function generateTranscriptFormat(string $outputBase): void
    {
        $jsonPath = "{$outputBase}.json";
        $transcriptPath = "{$outputBase}.transcript.txt";

        if (! File::exists($jsonPath)) {
            return;
        }

        try {
            $json = json_decode(File::get($jsonPath), true);
            $segments = $json['transcription'] ?? $json['segments'] ?? [];

            if (empty($segments)) {
                return;
            }

            $paragraphs = [];
            $currentParagraph = [];
            $paragraphStartTime = null;
            $lastEndTime = null;

            foreach ($segments as $segment) {
                // offsets.from/to are always in milliseconds in whisper JSON.
                // segment.start/end (older format fallback) are already in seconds.
                if (isset($segment['offsets']['from'])) {
                    $startTime = $segment['offsets']['from'] / 1000;
                    $endTime   = $segment['offsets']['to'] / 1000;
                } else {
                    $startTime = $segment['start'] ?? 0;
                    $endTime   = $segment['end'] ?? 0;
                }

                $text = trim($segment['text'] ?? '');

                if (empty($text)) {
                    continue;
                }

                // Start a new paragraph if:
                // 1. This is the first segment
                // 2. Gap from previous segment > 1.5 seconds
                // 3. Current paragraph has ~5 segments
                $shouldBreak = $paragraphStartTime === null
                    || ($lastEndTime !== null && ($startTime - $lastEndTime) > 1.5)
                    || count($currentParagraph) >= 5;

                if ($shouldBreak && ! empty($currentParagraph)) {
                    $paragraphs[] = [
                        'time' => $paragraphStartTime,
                        'text' => implode(' ', $currentParagraph),
                    ];
                    $currentParagraph = [];
                    $paragraphStartTime = null;
                }

                if ($paragraphStartTime === null) {
                    $paragraphStartTime = $startTime;
                }

                $currentParagraph[] = $text;
                $lastEndTime = $endTime;
            }

            // Add final paragraph
            if (! empty($currentParagraph)) {
                $paragraphs[] = [
                    'time' => $paragraphStartTime,
                    'text' => implode(' ', $currentParagraph),
                ];
            }

            // Format output
            $output = '';
            foreach ($paragraphs as $paragraph) {
                $timestamp = $this->formatTimestamp($paragraph['time']);
                $output .= "[{$timestamp}] {$paragraph['text']}\n\n";
            }

            File::put($transcriptPath, $output);
        } catch (\Throwable $e) {
            $this->logDebug('[VideoTools Transcription] Failed to generate transcript format.', [
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Format seconds to H:MM:SS or M:SS timestamp.
     */
    private function formatTimestamp(float $seconds): string
    {
        $hours = floor($seconds / 3600);
        $minutes = floor(($seconds % 3600) / 60);
        $secs = floor($seconds % 60);

        if ($hours > 0) {
            return sprintf('%d:%02d:%02d', $hours, $minutes, $secs);
        }

        return sprintf('%d:%02d', $minutes, $secs);
    }

    /**
     * Get the local filesystem path for a disk file.
     */
    /**
     * Check whether the given video file has at least one audio stream using ffprobe.
     */
    private function hasAudioStream(string $filePath): bool
    {
        $ffprobeBinaries = config('laravel-ffmpeg.ffprobe.binaries', 'ffprobe');
        $ffprobePath = is_array($ffprobeBinaries) ? $ffprobeBinaries[0] : $ffprobeBinaries;

        $process = new \Symfony\Component\Process\Process([
            $ffprobePath,
            '-v', 'quiet',
            '-print_format', 'json',
            '-show_streams',
            '-select_streams', 'a',
            $filePath,
        ]);
        $process->setTimeout(30);
        $process->run();

        if (! $process->isSuccessful()) {
            // If ffprobe fails, assume audio may be present and let whisper decide
            return true;
        }

        $data = json_decode($process->getOutput(), true);

        return ! empty($data['streams']);
    }

    private function getLocalPath(\Illuminate\Filesystem\FilesystemAdapter $disk, string $path): ?string
    {
        try {
            // For local disks, we can get the full path directly
            return $disk->path($path);
        } catch (\Throwable $e) {
            // For remote disks (S3, etc.), we'd need to download first
            // For now, only support local disks
            $this->logDebug('[VideoTools Transcription] Could not get local path.', [
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Save a failure status to the asset.
     */
    private function saveFailure(\Statamic\Assets\Asset $asset, string $error): void
    {
        $this->logError("[VideoTools Transcription] Failed for asset '{$asset->id()}'.", [
            'error' => $error,
        ]);

        // Re-fetch asset to avoid overwriting concurrent writes
        $asset = AssetFacade::find($this->assetId);

        if ($asset && $asset->exists()) {
            $asset->set('video_transcription', [
                'status' => 'failed',
                'error' => $error,
            ]);
            $asset->save();
        }
    }

    /**
     * Apply configured substitutions to transcription content.
     *
     * Replaces known misspellings with the correct spelling using case-insensitive
     * whole-word matching so partial matches (e.g. "ion" inside another word) are safe.
     *
     * Config format:
     *   'substitutions' => [
     *       'Pelion' => ['Pellin', 'Pelean', 'Pellion'],
     *   ],
     */
    private function applySubstitutions(string $content): string
    {
        $substitutions = config('video-tools.transcription.substitutions', []);

        if (empty($substitutions) || ! is_array($substitutions)) {
            return $content;
        }

        foreach ($substitutions as $correct => $misspellings) {
            if (! is_array($misspellings)) {
                $misspellings = [$misspellings];
            }

            foreach ($misspellings as $wrong) {
                $pattern = '/\b'.preg_quote($wrong, '/').'\b/iu';
                $content = preg_replace($pattern, $correct, $content);
            }
        }

        return $content;
    }

    /**
     * Resolve the Whisper initial prompt to use for this transcription.
     *
     * Sources (all non-empty values are joined with ", "):
     *   1. Asset field values from 'transcription.prompt_fields' (e.g. alt text) — per-asset context
     *   2. Field-level prompt ($this->fieldPrompt) — set by the dispatcher from blueprint config
     *   3. Global config ('video-tools.transcription.prompt') — string or PromptResolver class
     *
     * Returns an empty string if nothing is configured.
     */
    private function resolvePrompt(Asset $asset): string
    {
        $parts = [];

        // 1. Auto-include configured asset fields (default: 'alt')
        $promptFields = config('video-tools.transcription.prompt_fields', ['alt']);

        if (! empty($promptFields) && is_array($promptFields)) {
            foreach ($promptFields as $field) {
                $value = trim((string) ($asset->get($field) ?? ''));

                if ($value !== '') {
                    $parts[] = $value;
                }
            }
        }

        // 2. Field-level prompt (set per-container in blueprint Assets field config)
        if ($this->fieldPrompt !== '') {
            $parts[] = $this->fieldPrompt;
        }

        // 3. Global config prompt — string or PromptResolver class
        $configured = config('video-tools.transcription.prompt', '');

        if ($configured !== '' && $configured !== null) {
            if (is_string($configured) && class_exists($configured)) {
                try {
                    $resolver = app($configured);

                    if ($resolver instanceof PromptResolver) {
                        $resolved = $resolver->resolve($asset);

                        if ($resolved !== '') {
                            $parts[] = $resolved;
                        }
                    } else {
                        $this->logDebug("[VideoTools Transcription] Prompt class '{$configured}' does not implement PromptResolver. Skipping.");
                    }
                } catch (\Throwable $e) {
                    $this->logDebug("[VideoTools Transcription] Failed to resolve prompt class '{$configured}': ".$e->getMessage());
                }
            } else {
                $parts[] = (string) $configured;
            }
        }

        return implode(', ', array_filter(array_unique($parts)));
    }

    /**
     * Clean up the temporary directory.
     */
    private function cleanupTempDir(string $tempDir): void
    {
        if (File::isDirectory($tempDir)) {
            File::deleteDirectory($tempDir);
        }
    }
}
