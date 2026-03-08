<?php

namespace Eminos\StatamicVideoTools\Http\Controllers;

use Eminos\StatamicVideoTools\Fieldtypes\VideoToolsStatus;
use Eminos\StatamicVideoTools\Jobs\ConvertVideoJob;
use Eminos\StatamicVideoTools\Jobs\GenerateTranscriptionJob;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Statamic\Facades\Asset;

class VideoToolsController extends Controller
{
    /**
     * Get the current conversion status for an asset (polling endpoint).
     */
    public function status(Request $request)
    {
        $request->validate([
            'container' => 'required|string',
            'path' => 'required|string',
        ]);

        $asset = Asset::find($request->container.'::'.$request->path);

        if (! $asset) {
            return response()->json(['error' => 'Asset not found'], 404);
        }

        // Re-use the fieldtype's conversion status logic for consistency
        $fieldtype = app(VideoToolsStatus::class);
        $status = $fieldtype->getConversionStatus($asset);

        // Also get transcription data
        $transcription = $asset->get('video_transcription');

        return response()->json([
            'conversion_status' => $status,
            'video_transcription' => $transcription,
        ]);
    }

    /**
     * Re-run a single preset conversion for an asset.
     */
    public function rerunPreset(Request $request)
    {
        $request->validate([
            'container' => 'required|string',
            'path' => 'required|string',
            'preset' => 'required|string',
        ]);

        $asset = Asset::find($request->container.'::'.$request->path);

        if (! $asset) {
            return response()->json(['error' => 'Asset not found'], 404);
        }

        $presetName = $request->preset;

        // Build a map of preset name → preset config for lookup
        $presetsByName = collect(config('video-tools.presets', []))->keyBy('name');
        $preset = $presetsByName->get($presetName);

        if (! $preset) {
            return response()->json(['error' => 'Preset not found'], 404);
        }

        // Update status to pending
        $conversions = $asset->get('video_conversions', []);
        $conversions[$presetName] = [
            'status' => 'pending',
        ];
        $asset->set('video_conversions', $conversions)->save();

        // Dispatch the job
        ConvertVideoJob::dispatch($asset->id(), $preset);

        return response()->json([
            'success' => true,
            'message' => "Conversion job dispatched for preset: {$presetName}",
        ]);
    }

    /**
     * Re-run all preset conversions for an asset.
     */
    public function rerunAll(Request $request)
    {
        $request->validate([
            'container' => 'required|string',
            'path' => 'required|string',
        ]);

        $asset = Asset::find($request->container.'::'.$request->path);

        if (! $asset) {
            return response()->json(['error' => 'Asset not found'], 404);
        }

        $containerHandle = $asset->container()->handle();
        $containers = config('video-tools.containers', []);
        $containerConfig = $containers[$containerHandle] ?? [];
        $containerPresetNames = $containerConfig['presets'] ?? [];

        // Build a map of preset name → preset config for lookup
        $presetsByName = collect(config('video-tools.presets', []))->keyBy('name');

        $dispatched = [];
        $conversions = $asset->get('video_conversions', []);

        foreach ($containerPresetNames as $presetName) {
            $preset = $presetsByName->get($presetName);

            if (! $preset) {
                continue;
            }

            $conversions[$presetName] = [
                'status' => 'pending',
            ];

            $dispatched[] = $presetName;
        }

        // Save all statuses before dispatching jobs to prevent race conditions
        $asset->set('video_conversions', $conversions)->save();

        // Now dispatch the jobs
        foreach ($dispatched as $presetName) {
            $preset = $presetsByName->get($presetName);
            ConvertVideoJob::dispatch($asset->id(), $preset);
        }

        return response()->json([
            'success' => true,
            'message' => 'Conversion jobs dispatched for '.count($dispatched).' preset(s)',
            'presets' => $dispatched,
        ]);
    }

    /**
     * Generate or re-generate transcription for an asset.
     */
    public function generateTranscription(Request $request)
    {
        $request->validate([
            'container' => 'required|string',
            'path' => 'required|string',
        ]);

        $asset = Asset::find($request->container.'::'.$request->path);

        if (! $asset) {
            return response()->json(['error' => 'Asset not found'], 404);
        }

        // Check transcription is enabled — respects per-container override.
        $containerHandle = $asset->container()->handle();
        $containerConfig = config('video-tools.containers.'.$containerHandle, []);
        $globalEnabled = config('video-tools.transcription.enabled', false);
        $containerOverride = $containerConfig['transcription'] ?? null;
        $transcriptionEnabled = is_bool($containerOverride) ? $containerOverride : $globalEnabled;

        if (! $transcriptionEnabled) {
            return response()->json(['error' => 'Transcription is not enabled for this container'], 400);
        }

        // Update status to processing
        $asset->set('video_transcription', [
            'status' => 'processing',
        ])->save();

        // Dispatch the job with force=true to regenerate
        GenerateTranscriptionJob::dispatch($asset->id(), true);

        return response()->json([
            'success' => true,
            'message' => 'Transcription job dispatched',
        ]);
    }
}
