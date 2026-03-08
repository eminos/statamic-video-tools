<?php

namespace Eminos\StatamicVideoTools\Conditions;

use Eminos\StatamicVideoTools\Support\VideoToolsLogger;
use FFMpeg\FFProbe;
use Illuminate\Support\Str;
use Statamic\Assets\Asset;

class ConditionEvaluator
{
    use VideoToolsLogger;

    protected $asset;

    protected $ffprobe;

    protected $videoStream;

    protected $audioStream;

    protected $format;

    protected bool $streamsResolved = false;

    protected bool $formatResolved = false;

    public function __construct(Asset $asset, FFProbe $ffprobe)
    {
        $this->asset = $asset;
        $this->ffprobe = $ffprobe;
    }

    /**
     * Evaluate a single condition string against the asset.
     *
     * @param  string  $condition  The condition string (e.g., 'resolution > 1280x720').
     * @return array An array containing the evaluation result and details.
     */
    public function evaluate(string $condition): array
    {
        // Basic parsing of the condition string (property operator value)
        // This is a simplified example and needs robust parsing for all cases.
        preg_match('/^(\w+)\s*([><=!]+|in)\s*(.+)$/', $condition, $matches);

        if (count($matches) < 4) {
            // Invalid condition format
            $this->logError("[VideoTools] Invalid condition format: {$condition}");

            return [
                'passed' => false,
                'failed_condition' => $condition,
                'asset_value' => null,
                'condition_value' => null,
                'casted_condition_value' => null, // Add casted value
            ];
        }

        $property = $matches[1];
        $operator = $matches[2];
        $value = trim($matches[3], '"\' '); // Trim quotes and spaces

        // Get the actual value from the asset based on the property
        $assetValue = $this->getAssetPropertyValue($property);

        if ($assetValue === null) {
            // Property not found or not supported
            $this->logDebug("[VideoTools] Property '{$property}' not found or not supported for asset '{$this->asset->id()}'.");

            return [
                'passed' => false,
                'failed_condition' => $condition,
                'asset_value' => null,
                'condition_value' => $value,
                'casted_condition_value' => null, // Add casted value
            ];
        }

        // Evaluate the condition based on the operator
        $passed = $this->compareValues($assetValue, $operator, $value);

        return [
            'passed' => $passed,
            'failed_condition' => $passed ? null : $condition,
            'asset_value' => $assetValue,
            'condition_value' => $value,
            'casted_condition_value' => $this->castConditionValue($value), // Add casted value
        ];
    }

    /**
     * Get the value of a property from the asset.
     *
     * @param  string  $property  The property name (e.g., 'resolution', 'duration').
     * @return mixed The property value, or null if not found/supported.
     */
    protected function resolveStreams(): void
    {
        if ($this->streamsResolved) {
            return;
        }

        $videoPath = $this->asset->disk()->path($this->asset->path());
        $streams = $this->ffprobe->streams($videoPath);
        $this->videoStream = $streams->videos()->first();
        $this->audioStream = $streams->audios()->first();
        $this->streamsResolved = true;
    }

    protected function resolveFormat(): void
    {
        if ($this->formatResolved) {
            return;
        }

        $videoPath = $this->asset->disk()->path($this->asset->path());
        $this->format = $this->ffprobe->format($videoPath);
        $this->formatResolved = true;
    }

    protected function getAssetPropertyValue(string $property)
    {
        $this->resolveStreams();

        switch (Str::lower($property)) {
            case 'width':
                return $this->videoStream?->get('width');
            case 'height':
                return $this->videoStream?->get('height');
            case 'duration':
                $this->resolveFormat();

                return $this->format?->get('duration');
            case 'size':
                return $this->asset->size();
            case 'codec':
                if ($this->videoStream) {
                    return $this->videoStream->get('codec_name');
                } elseif ($this->audioStream) {
                    return $this->audioStream->get('codec_name');
                }

                return null;
            case 'pix_fmt':
                return $this->videoStream?->get('pix_fmt');
            case 'has_alpha':
                if ($this->videoStream) {
                    $pixelFormat = $this->videoStream->get('pix_fmt');
                    $transparentFormats = ['rgba', 'bgra', 'yuva420p', 'yuva422p', 'yuva444p'];

                    return in_array($pixelFormat, $transparentFormats);
                }

                return null;
            default:
                return null;
        }
    }

    /**
     * Attempt to cast a string condition value to a more appropriate type (boolean, int, float).
     *
     * @param  mixed  $value  The value to cast.
     * @return mixed The casted value.
     */
    protected function castConditionValue($value)
    {
        if (! is_string($value)) {
            return $value; // Only cast strings
        }

        $lowerValue = strtolower($value);

        if ($lowerValue === 'true') {
            return true;
        }

        if ($lowerValue === 'false') {
            return false;
        }

        if (is_numeric($value)) {
            // Check if it's an integer or float
            return (! str_contains($value, '.') && $value !== '') ? (int) $value : (float) $value;
        }

        // Keep as string if no other type matches
        return $value;
    }

    /**
     * Compare the asset value with the condition value based on the operator.
     *
     * @param  mixed  $assetValue  The actual value from the asset.
     * @param  string  $operator  The comparison operator (e.g., '>', '<', 'in').
     * @param  mixed  $conditionValue  The value from the condition string.
     * @return bool The result of the comparison.
     */
    protected function compareValues($assetValue, string $operator, $conditionValue): bool
    {
        $castedConditionValue = $this->castConditionValue($conditionValue);

        switch ($operator) {
            case '>':
                return $assetValue > $castedConditionValue;
            case '<':
                return $assetValue < $castedConditionValue;
            case '=':
            case '==':
                return $assetValue == $castedConditionValue;
            case '>=':
                return $assetValue >= $castedConditionValue;
            case '<=':
                return $assetValue <= $castedConditionValue;
            case '!=':
                return $assetValue != $castedConditionValue;
            case 'in':
                // For 'in' operator, conditionValue should be an array (e.g., '["h264", "hevc"]')
                // Need to parse the conditionValue string into an array.
                try {
                    $allowedValues = json_decode($conditionValue, true);
                    if (is_array($allowedValues)) {
                        // Cast values within the array for consistent comparison
                        $castedAllowedValues = array_map([$this, 'castConditionValue'], $allowedValues);

                        return in_array($assetValue, $castedAllowedValues);
                    }
                } catch (\Exception $e) {
                    $this->logError("[VideoTools] Failed to parse condition value '{$conditionValue}' for 'in' operator: ".$e->getMessage());

                    return false;
                }

                return false; // Invalid value for 'in' operator
                // Add more operators as needed
            default:
                return false;
        }
    }
}
