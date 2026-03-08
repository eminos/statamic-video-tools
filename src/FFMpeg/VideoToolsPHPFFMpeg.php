<?php

namespace Eminos\StatamicVideoTools\FFMpeg;

use FFMpeg\FFMpeg;
use ProtoneMedia\LaravelFFMpeg\Drivers\PHPFFMpeg;
use ProtoneMedia\LaravelFFMpeg\Filesystem\MediaCollection;
use ReflectionClass;

/**
 * Custom PHPFFMpeg driver that uses VideoToolsAdvancedMedia.
 *
 * This ensures that HLS conversions (which use AdvancedMedia) go through
 * our custom class that handles FFmpeg git version strings correctly.
 *
 * BtbN-style FFmpeg builds report versions like "N-119342-g37bd915042-20250423".
 * PHP's version_compare() treats "N-" as a dev marker, causing compatibility
 * checks to fail. Our VideoToolsAdvancedMedia handles this gracefully.
 */
class VideoToolsPHPFFMpeg extends PHPFFMpeg
{
    private FFMpeg $ffmpegInstance;

    private bool $localForceAdvanced = false;

    public function __construct(FFMpeg $ffmpeg)
    {
        parent::__construct($ffmpeg);
        $this->ffmpegInstance = $ffmpeg;
    }

    /**
     * Returns a fresh instance of itself with only the underlying FFMpeg instance.
     */
    public function fresh(): self
    {
        return new static($this->ffmpegInstance);
    }

    /**
     * Force 'openAdvanced' when opening the MediaCollection.
     */
    public function openAdvanced(MediaCollection $mediaCollection): self
    {
        $this->localForceAdvanced = true;

        return $this->open($mediaCollection);
    }

    /**
     * Opens the MediaCollection if it's not been instantiated yet.
     *
     * Overrides the parent to use VideoToolsAdvancedMedia instead of AdvancedMedia
     * when creating advanced media instances (used by HLS exports).
     */
    public function open(MediaCollection $mediaCollection): self
    {
        $reflection = new ReflectionClass(PHPFFMpeg::class);

        // Set the media collection on parent
        $mediaCollectionProperty = $reflection->getProperty('mediaCollection');
        $mediaCollectionProperty->setAccessible(true);
        $mediaCollectionProperty->setValue($this, $mediaCollection);

        $mediaProperty = $reflection->getProperty('media');
        $mediaProperty->setAccessible(true);

        // If media is already set, return early
        if ($mediaProperty->getValue($this)) {
            return $this;
        }

        if ($mediaCollection->count() === 1 && ! $this->localForceAdvanced) {
            // Single file - delegate to parent for non-advanced media
            // (VideoMedia/AudioMedia don't have the version check issue)
            return parent::open($mediaCollection);
        }

        // Multiple files or forced advanced - use our custom AdvancedMedia
        $ffmpegMedia = $this->ffmpegInstance->openAdvanced($mediaCollection->getLocalPaths());

        $media = VideoToolsAdvancedMedia::make($ffmpegMedia)
            ->setHeaders($mediaCollection->getHeaders());

        $mediaProperty->setValue($this, $media);

        return $this;
    }
}
