<?php

namespace Eminos\StatamicVideoTools\Events;

use Statamic\Assets\Asset;

class VideoConversionCompleted
{
    public function __construct(
        public readonly Asset $asset,
        public readonly string $presetName,
        public readonly array $conversionData,
    ) {}
}
