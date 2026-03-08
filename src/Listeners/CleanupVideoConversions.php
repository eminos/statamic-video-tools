<?php

namespace Eminos\StatamicVideoTools\Listeners;

use Eminos\StatamicVideoTools\Support\VideoToolsLogger;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Statamic\Events\AssetDeleting;

class CleanupVideoConversions
{
    use VideoToolsLogger;

    /**
     * Handle the AssetDeleting event.
     *
     * Deletes all generated conversion files when a video asset is about to be removed.
     * Uses AssetDeleting (not AssetDeleted) so the file and meta are still intact for
     * reliable MIME type detection.
     *
     * Must never return false or throw — that would cancel the asset deletion.
     */
    public function handle(AssetDeleting $event): void
    {
        try {
            $asset = $event->asset;

            // Only process video assets — MIME type is reliable since the file still exists
            if (! Str::startsWith($asset->mimeType(), 'video/')) {
                return;
            }

            // Check if this asset has any video tools data
            $videoConversions = $asset->get('video_conversions');
            $videoPoster = $asset->get('video_poster');
            $videoCpThumbnail = $asset->get('video_cp_thumbnail');

            if (empty($videoConversions) && empty($videoPoster) && empty($videoCpThumbnail)) {
                $this->logDebug("[VideoTools Cleanup] Asset '{$asset->id()}' has no video tools data. Skipping cleanup.");

                return;
            }

            // Get the storage disk from config
            $storageFilesystem = config('video-tools.storage_filesystem', 'public');
            $disk = Storage::disk($storageFilesystem);

            // Derive the conversions directory from the asset path
            $originalBasename = pathinfo($asset->path(), PATHINFO_FILENAME);
            $conversionsDir = "conversions/{$originalBasename}";

            if (! $disk->exists($conversionsDir)) {
                $this->logDebug("[VideoTools Cleanup] Conversions directory '{$conversionsDir}' does not exist on disk '{$storageFilesystem}'. Nothing to clean up.");

                return;
            }

            $this->logDebug("[VideoTools Cleanup] Deleting conversions directory for asset '{$asset->id()}'.", [
                'directory' => $conversionsDir,
                'disk' => $storageFilesystem,
            ]);

            $deleted = $disk->deleteDirectory($conversionsDir);

            if ($deleted) {
                $this->logInfo("[VideoTools Cleanup] Deleted conversions directory '{$conversionsDir}' for asset '{$asset->id()}'.");
            } else {
                $this->logDebug("[VideoTools Cleanup] Failed to delete conversions directory '{$conversionsDir}'. Directory may have already been removed.");
            }
        } catch (\Throwable $e) {
            // Swallow all errors — must never block asset deletion
            $this->logDebug('[VideoTools Cleanup] Error during cleanup.', [
                'error' => $e->getMessage(),
            ]);
        }
    }
}
