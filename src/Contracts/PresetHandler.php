<?php

namespace Eminos\StatamicVideoTools\Contracts;

use ProtoneMedia\LaravelFFMpeg\Filesystem\Media;

interface PresetHandler
{
    /**
     * Apply the preset transformations to the given Media object.
     *
     * @param  \ProtoneMedia\LaravelFFMpeg\Media  $media
     * @return \ProtoneMedia\LaravelFFMpeg\Media
     */
    public function apply(Media $media, array $arguments = []): Media;
}
