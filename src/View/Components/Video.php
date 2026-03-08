<?php

namespace Eminos\StatamicVideoTools\View\Components;

use Eminos\StatamicVideoTools\Support\VideoRenderer;
use Illuminate\View\Component;

class Video extends Component
{
    public ?string $posterUrl;

    public array $sources;

    /**
     * Transcript context — same keys as the {{ video }} Antlers pair tag.
     *
     * Content keys:  vtt, srt, text, formatted
     * URL keys:      vtt_url, srt_url, text_url, formatted_url, json_url
     * Meta keys:     language
     * View helper:   track — { src, srclang, label, kind, default } for the <track> element
     */
    public array $transcript;

    public function __construct(
        public mixed $asset = null,
        public bool $hls = false,
        public ?int $posterWidth = null,
        public ?int $posterHeight = null,
        public ?int $posterQuality = null,
        public ?string $posterFit = null,
        public string $trackKind = 'subtitles',
        public bool $trackDefault = false,
    ) {
        $renderer      = app(VideoRenderer::class);
        $resolvedAsset = $renderer->resolveAsset($asset);

        if (! $resolvedAsset) {
            $this->posterUrl  = null;
            $this->sources    = [];
            $this->transcript = [];

            return;
        }

        $glideParams = array_filter([
            'w'   => $posterWidth,
            'h'   => $posterHeight,
            'q'   => $posterQuality,
            'fit' => $posterFit,
        ]);

        $conversions = $resolvedAsset->get('video_conversions') ?? [];

        $this->posterUrl  = $renderer->getPosterUrl($resolvedAsset, $glideParams);
        $this->sources    = $renderer->buildSources($conversions, $resolvedAsset, [], $hls);
        $this->transcript = $renderer->buildTranscriptContext($resolvedAsset, $trackKind, $trackDefault);
    }

    public function render()
    {
        return view('statamic-video-tools::components.video');
    }
}
