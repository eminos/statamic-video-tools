<?php

namespace Eminos\StatamicVideoTools\Events;

use Statamic\Assets\Asset;

class VideoAssetProcessed
{
    public function __construct(
        public readonly Asset $asset,
    ) {}
}
