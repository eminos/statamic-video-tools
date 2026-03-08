<?php

namespace Eminos\StatamicVideoTools\Fieldtypes;

use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Statamic\Facades\Asset;
use Statamic\Fields\Fieldtype;

class VideoToolsStatus extends Fieldtype
{
    protected $icon = 'fieldtype-video';

    protected $category = 'media';

    public static function title(): string
    {
        return 'Video Tools Status';
    }

    protected $component = 'video_tools_status';

    protected $configFields = [];

    /**
     * Pre-process the data before it gets sent to the publish page.
     *
     * @param  mixed  $data
     * @return array
     */
    public function preProcess($data)
    {
        return $data;
    }

    /**
     * Process the data before it gets saved.
     *
     * @param  mixed  $data
     * @return mixed
     */
    public function process($data)
    {
        return $data;
    }

    /**
     * Get the augmented value.
     *
     * @param  mixed  $value
     * @return mixed
     */
    public function augment($value)
    {
        return $value;
    }

    /**
     * Get the conversion status for the current asset.
     *
     * @param  mixed  $asset  The asset object
     * @return array
     */
    public function getConversionStatus($asset)
    {
        // Check if it's a valid asset and a video
        if (! $asset || ! method_exists($asset, 'mimeType') || ! Str::startsWith($asset->mimeType(), 'video/')) {
            return [
                'status' => 'not_applicable',
                'message' => 'Not a video asset',
                'conversions' => [],
            ];
        }

        // Get the container handle and check if it's configured for video encoding
        $containerHandle = method_exists($asset, 'containerHandle') ? $asset->containerHandle() : null;
        $containers = config('video-tools.containers', []);

        if (! $containerHandle || ! isset($containers[$containerHandle])) {
            return [
                'status' => 'not_configured',
                'message' => 'This container is not configured for video encoding',
                'conversions' => [],
            ];
        }

        // Build a map of preset name → preset config for quick lookup
        $allPresets = config('video-tools.presets', []);
        $presetMap = collect($allPresets)->keyBy('name')->all();

        // Only include presets configured for this container
        $containerPresetNames = $containers[$containerHandle]['presets'] ?? [];
        $presets = array_values(array_filter(
            array_map(fn ($name) => $presetMap[$name] ?? null, $containerPresetNames)
        ));

        $storageFilesystem = config('video-tools.storage_filesystem', 'public');
        $storageDisk = Storage::disk($storageFilesystem);

        // Get stored conversion data from asset meta
        // Use get() to match how ConvertVideoJob writes the data
        $storedConversions = method_exists($asset, 'get')
            ? ($asset->get('video_conversions') ?? [])
            : [];

        // Safely get the path
        $path = method_exists($asset, 'path') ? $asset->path() : '';
        $originalBasename = pathinfo($path, PATHINFO_FILENAME);
        $conversionDir = "conversions/{$originalBasename}";

        $conversions = [];

        foreach ($presets as $preset) {
            $presetName = $preset['name'];
            $isHls = ($preset['type'] ?? null) === 'hls';
            $extension = $isHls ? 'm3u8' : ($preset['extension'] ?? 'mp4');
            $targetFilename = "{$originalBasename}_{$presetName}.{$extension}";
            $targetPath = "{$conversionDir}/{$targetFilename}";

            // Start with basic information
            $status = [
                'preset' => $presetName,
                'filename' => $targetFilename,
                'path' => $targetPath,
                'is_hls' => $isHls,
            ];

            if ($isHls) {
                $status['stream_count'] = count($preset['streams'] ?? []);
            }

            // Check if we have stored conversion data for this preset
            if (isset($storedConversions[$presetName])) {
                $conversionData = $storedConversions[$presetName];

                // Use the stored status and data
                $status = array_merge($status, $conversionData);

                // Verify the file still exists if status is completed
                if ($status['status'] === 'completed' && isset($status['disk'])) {
                    $conversionDisk = Storage::disk($status['disk']);
                    if (! $conversionDisk->exists($status['path'])) {
                        $status['status'] = 'missing';
                        $status['message'] = 'Converted file is missing';
                    }
                }
            } else {
                // No stored data, check if file exists in the configured storage
                if ($storageDisk->exists($targetPath)) {
                    $status['status'] = 'completed';
                    $status['url'] = $storageDisk->url($targetPath);
                    $status['disk'] = $storageFilesystem;
                    if (! $isHls) {
                        $status['size'] = $storageDisk->size($targetPath);
                        $status['last_modified'] = $storageDisk->lastModified($targetPath);
                    }
                } else {
                    // No stored data and no file found — job was never dispatched or hasn't started yet
                    $status['status'] = 'not_started';
                }
            }

            $conversions[] = $status;
        }

        return [
            'status' => count($conversions) > 0 ? 'available' : 'no_presets',
            'message' => count($conversions) > 0
                ? 'Conversion status available'
                : 'No presets are configured for this container. Add preset names to the containers array in config/video-tools.php.',
            'conversions' => $conversions,
        ];
    }

    /**
     * Pre-process the value for the listing/index view.
     * Returns a compact summary of conversion statuses for the table column.
     */
    public function preProcessIndex($data): ?array
    {
        $parent = $this->field?->parent();
        $asset = $parent instanceof \Statamic\Assets\Asset ? $parent : null;

        if (! $asset) {
            return null;
        }

        $status = $this->getConversionStatus($asset);
        $conversions = $status['conversions'] ?? [];

        if (empty($conversions)) {
            return null;
        }

        return [
            'conversions' => collect($conversions)->map(fn ($c) => [
                'preset' => $c['preset'],
                'status' => $c['status'],
                'is_hls' => $c['is_hls'] ?? false,
            ])->values()->all(),
        ];
    }

    /**
     * Get additional data for the fieldtype.
     */
    public function preload(): array
    {
        $asset = null;
        $status = [
            'status' => 'not_available',
            'message' => 'Asset not available',
            'conversions' => [],
        ];

        $parent = $this->field?->parent();

        if ($parent instanceof \Statamic\Assets\Asset) {
            // Fieldtype is on an asset blueprint — parent IS the asset
            $asset = $parent;
        } elseif ($parent && method_exists($parent, 'values')) {
            // Fallback: look for asset id in parent values (e.g. entry context)
            $values = $parent->values();
            if (isset($values['id'])) {
                $asset = Asset::find($values['id']);
            }
        }

        if ($asset) {
            $status = $this->getConversionStatus($asset);
        }

        // Get video transcription data if available
        $videoTranscription = $asset ? ($asset->get('video_transcription') ?? null) : null;

        return [
            'asset' => $asset ? [
                'container' => method_exists($asset, 'containerHandle') ? $asset->containerHandle() : null,
                'path'      => method_exists($asset, 'path') ? $asset->path() : null,
                'is_video'  => method_exists($asset, 'mimeType') ? Str::startsWith($asset->mimeType(), 'video/') : false,
            ] : null,
            'conversion_status'  => $status,
            'video_transcription' => $videoTranscription,
            'config' => [
                'transcription' => [
                    'enabled' => config('video-tools.transcription.enabled', false),
                ],
            ],
            'status_url'                  => cp_route('video-tools.status'),
            'rerun_url'                   => cp_route('video-tools.rerun-preset'),
            'rerun_all_url'               => cp_route('video-tools.rerun-all'),
            'generate_transcription_url'  => cp_route('video-tools.generate-transcription'),
        ];
    }
}
