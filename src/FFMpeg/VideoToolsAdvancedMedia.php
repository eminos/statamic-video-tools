<?php

namespace Eminos\StatamicVideoTools\FFMpeg;

use FFMpeg\Media\AdvancedMedia as BaseAdvancedMedia;
use ProtoneMedia\LaravelFFMpeg\FFMpeg\AdvancedMedia;
use ProtoneMedia\LaravelFFMpeg\FFMpeg\FFProbe;

/**
 * Custom AdvancedMedia that handles FFmpeg git version strings.
 *
 * BtbN-style FFmpeg builds report versions like "N-119342-g37bd915042-20250423".
 * PHP's version_compare() treats "N-" as a dev marker, evaluating it as older
 * than any semver string (e.g., "0.3"). This causes the filter compatibility
 * check to fail even though the actual FFmpeg binary works perfectly fine.
 *
 * This class overrides the version check to skip it entirely for git build
 * version strings, which are assumed to be recent enough for all filters.
 */
class VideoToolsAdvancedMedia extends AdvancedMedia
{
    /**
     * Create a new instance of this class with the instance of the underlying library.
     */
    public static function make(BaseAdvancedMedia $media): self
    {
        return new static($media->getInputs(), $media->getFFMpegDriver(), FFProbe::make($media->getFFProbe()));
    }

    /**
     * Check filter compatibility with FFmpeg version.
     *
     * Skip the check entirely for git build version strings (e.g., "N-119342-g37bd915042").
     * These are typically nightly/development builds and are assumed to be recent enough.
     */
    protected function assertFiltersAreCompatibleToCurrentFFMpegVersion(): void
    {
        $currentVersion = $this->getFFMpegDriver()->getVersion();

        // Git build versions start with "N-" or "n-" followed by digits
        // e.g., "N-119342-g37bd915042-20250423"
        if (preg_match('/^[nN]-\d/', $currentVersion)) {
            // Skip version check for git builds - they're assumed to be recent enough
            return;
        }

        // Fall through to parent for standard semver strings
        parent::assertFiltersAreCompatibleToCurrentFFMpegVersion();
    }
}
