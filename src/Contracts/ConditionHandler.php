<?php

namespace Eminos\StatamicVideoTools\Contracts;

use Statamic\Assets\Asset;

interface ConditionHandler
{
    /**
     * Determine if the preset should be applied to the given asset.
     *
     * @param  \Statamic\Assets\Asset  $asset  The video asset being processed.
     * @param  array  $preset  The configuration array for the current preset.
     * @return bool True if the conditions pass, false otherwise.
     */
    public function passes(Asset $asset, array $preset): bool;
}
