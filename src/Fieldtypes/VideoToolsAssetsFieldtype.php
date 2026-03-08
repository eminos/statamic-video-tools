<?php

namespace Eminos\StatamicVideoTools\Fieldtypes;

use Statamic\Fieldtypes\Assets\Assets;

/**
 * Extends the built-in Assets fieldtype to add a proper "Video Tools" section
 * in the field config panel — using the same named-section format as Statamic's
 * own "Boundaries & Limits" and "Advanced" sections.
 *
 * Registered with the same handle ("assets") so it transparently replaces the
 * built-in fieldtype. All Assets behaviour is preserved via inheritance.
 */
class VideoToolsAssetsFieldtype extends Assets
{
    /**
     * Override the handle so this class registers as "assets" rather than
     * the auto-derived "video_tools_assets" from the class name.
     */
    public static function handle(): string
    {
        return 'assets';
    }

    protected function configFieldItems(): array
    {
        $presetOptions = collect(config('video-tools.presets', []))
            ->filter(fn ($preset) => ($preset['type'] ?? null) !== 'hls')
            ->pluck('name')
            ->mapWithKeys(fn ($name) => [$name => $name])
            ->all();

        return array_merge(parent::configFieldItems(), [
            [
                'display' => 'Video Tools',
                'fields'  => [
                    'video_conversions' => [
                        'display'     => 'Allowed Conversions',
                        'instructions' => 'Select which conversions to include. Leave empty to include all completed conversions.',
                        'type'        => 'select',
                        'options'     => $presetOptions,
                        'multiple'    => true,
                        'clearable'   => true,
                        'searchable'  => true,
                        'taggable'    => false,
                        'default'     => [],
                        'width'       => 100,
                    ],
                    'video_transcription_prompt' => [
                        'display'     => 'Transcription Prompt',
                        'instructions' => 'Brand names, proper nouns, or technical terms to help Whisper transcribe accurately. Overrides the global prompt in config/video-tools.php.',
                        'type'        => 'text',
                        'default'     => '',
                        'width'       => 100,
                    ],
                ],
            ],
        ]);
    }
}
