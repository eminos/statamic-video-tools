<?php

namespace Eminos\StatamicVideoTools\Tags;

use Eminos\StatamicVideoTools\Support\VideoRenderer;
use Statamic\Facades\Asset;
use Statamic\Facades\Image;
use Statamic\Tags\Tags;

class VideoTag extends Tags
{
    protected static $handle = 'video';

    /**
     * Reserved parameter keys that should not be rendered as HTML attributes.
     */
    private const RESERVED_PARAMS = ['asset', 'field', 'hls', 'attr'];

    /**
     * {{ video:field_handle autoplay muted … }}
     *
     * Short syntax — resolves the field handle directly from the current context.
     * Works as both self-closing (renders <video> HTML) and pair tag (exposes data).
     */
    public function wildcard(string $tag): string
    {
        $assetParam = $this->context->get($tag);
        $this->params->put('asset', $assetParam);

        return $this->index();
    }

    /**
     * {{ video :asset="…" field="field_handle" autoplay muted … }}
     *
     * Self-closing: renders a full <video> element with <source> and <track> children.
     *
     * {{ video :asset="…" }}…{{ /video }}
     *
     * Pair tag: renders the inner template with video data injected into scope.
     * No <video> element is rendered automatically — build your own markup inside.
     *
     * Variables available inside the pair tag:
     *   {{ sources }}               — loop of { url, type } for each <source>
     *   {{ poster_url }}            — poster image URL
     *   {{ transcript.language }}   — ISO language code (e.g. "en")
     *   {{ transcript.vtt }}        — WebVTT content
     *   {{ transcript.vtt_url }}    — WebVTT URL
     *   {{ transcript.srt }}        — SRT content
     *   {{ transcript.srt_url }}    — SRT URL
     *   {{ transcript.text }}       — plain text (no timestamps)
     *   {{ transcript.text_url }}   — plain text URL
     *   {{ transcript.formatted }}  — paragraphs with [H:MM:SS] markers
     *   {{ transcript.formatted_url }} — formatted transcript URL
     *   {{ transcript.html }}       — semantic HTML transcript (use with | raw)
     *   {{ transcript.json_url }}   — JSON URL (word-level data)
     */
    public function index(): string
    {
        try {
            $assetParam = $this->params->get('asset');

            if (! $assetParam) {
                return '';
            }

            $asset = $this->resolveAsset($assetParam);

            if (! $asset) {
                return '';
            }

            $renderer    = app(VideoRenderer::class);
            $conversions = $asset->get('video_conversions') ?? [];
            $fieldConfig = $this->resolveFieldConfig();
            $hlsOnly     = $this->params->get('hls', false);
            $hlsOnly     = $hlsOnly === true || $hlsOnly === '' || $hlsOnly === 'true';
            $sources     = $renderer->buildSources($conversions, $asset, $fieldConfig, $hlsOnly);
            $posterUrl   = $this->getPosterUrl($asset);

            // ── Pair tag: expose data, let the developer build the markup ─────
            if ($this->isPair) {
                $context = [
                    'sources'    => array_map(
                        fn ($s) => ['url' => $s['url'], 'type' => $s['type']],
                        $sources
                    ),
                    'poster_url' => $posterUrl,
                    'transcript' => $this->buildTranscriptContext($asset),
                ];

                return $this->parse($context);
            }

            // ── Self-closing: render the full <video> element ─────────────────
            $trackKind    = $this->params->get('track:kind', 'subtitles');
            $isDefault    = $this->params->get('track:default', false);
            $trackDefault = $isDefault === true || $isDefault === '' || $isDefault === 'true';

            return view('statamic-video-tools::video', [
                'sources'    => $sources,
                'attributes' => $this->buildHtmlAttributes(),
                'asset'      => $asset,
                'poster_url' => $posterUrl,
                'transcript' => $this->buildTranscriptContext($asset, $trackKind, $trackDefault),
            ])->render();
        } catch (\Throwable $e) {
            return '';
        }
    }

    /**
     * Delegate to VideoRenderer::buildTranscriptContext() — the shared implementation.
     */
    private function buildTranscriptContext(
        \Statamic\Assets\Asset $asset,
        string $trackKind = 'subtitles',
        bool $trackDefault = false,
    ): array {
        return app(VideoRenderer::class)
            ->buildTranscriptContext($asset, $trackKind, $trackDefault);
    }

    /**
     * Get the poster URL from video_poster, optionally processed through Glide.
     *
     * Supports the following tag parameters for Glide manipulation:
     * - poster:width  - Resize width in pixels
     * - poster:height - Resize height in pixels
     * - poster:quality - JPEG quality (1-100)
     * - poster:fit - Fit mode (contain, max, fill, stretch, crop)
     *
     * Example: {{ video:hero_video poster:width="800" poster:quality="80" }}
     */
    private function getPosterUrl(\Statamic\Assets\Asset $asset): ?string
    {
        $poster = $asset->get('video_poster');

        if (! $poster || empty($poster['url'])) {
            return null;
        }

        $posterUrl = $poster['url'];

        // Check if any Glide manipulation params are provided
        $glideParams = $this->getPosterGlideParams();

        if (empty($glideParams)) {
            return $posterUrl;
        }

        // Apply Glide transformations
        try {
            $manipulator = Image::manipulate($posterUrl);

            foreach ($glideParams as $param => $value) {
                $manipulator->$param($value);
            }

            return $manipulator->build();
        } catch (\Throwable $e) {
            // Fall back to raw URL if Glide fails
            return $posterUrl;
        }
    }

    /**
     * Extract poster-specific Glide parameters from tag params.
     *
     * Converts poster:width to w, poster:height to h, etc.
     */
    private function getPosterGlideParams(): array
    {
        $params = [];

        // Map poster:* params to Glide params
        $mapping = [
            'poster:width' => 'w',
            'poster:height' => 'h',
            'poster:quality' => 'q',
            'poster:fit' => 'fit',
        ];

        foreach ($mapping as $tagParam => $glideParam) {
            $value = $this->params->get($tagParam);
            if ($value !== null && $value !== '') {
                $params[$glideParam] = $value;
            }
        }

        return $params;
    }

    /**
     * Look up the Assets field config from the current entry's blueprint.
     * Returns an empty array if the `field` param is absent or lookup fails.
     *
     * @return array{video_conversions: string[]}|array{}
     */
    private function resolveFieldConfig(): array
    {
        $fieldHandle = $this->params->get('field');

        if (! $fieldHandle) {
            return [];
        }

        try {
            $page = $this->context->get('page');

            if (! $page || ! method_exists($page, 'blueprint')) {
                return [];
            }

            $blueprint = $page->blueprint();

            if (! $blueprint || ! method_exists($blueprint, 'hasField') || ! $blueprint->hasField($fieldHandle)) {
                return [];
            }

            $field = $blueprint->field($fieldHandle);

            return [
                'video_conversions' => $field->get('video_conversions', []) ?? [],

            ];
        } catch (\Throwable $e) {
            return [];
        }
    }

    /**
     * Resolve an asset from an Asset object or an asset ID string.
     */
    private function resolveAsset(mixed $param): ?\Statamic\Assets\Asset
    {
        if ($param instanceof \Statamic\Assets\Asset) {
            return $param;
        }

        if (is_string($param) && $param !== '') {
            return Asset::find($param);
        }

        return null;
    }

    /**
     * Build an HTML attribute string from tag parameters, excluding reserved keys.
     */
    private function buildHtmlAttributes(): string
    {
        $parts = [];

        // Support attr="controls autoplay muted loop playsinline" as a convenience shortcut.
        // Antlers v2 silently drops bare params without a value (controls, autoplay, etc.),
        // so boolean attributes must either use attr="controls autoplay muted" OR use
        // the explicit ="true" syntax: controls="true" autoplay="true".
        $attrString = $this->params->get('attr');
        if (is_string($attrString) && $attrString !== '') {
            foreach (preg_split('/\s+/', trim($attrString)) as $boolAttr) {
                if ($boolAttr !== '') {
                    $parts[] = htmlspecialchars($boolAttr, ENT_QUOTES, 'UTF-8');
                }
            }
        }

        foreach ($this->params->all() as $key => $value) {
            // Skip reserved params and poster:*/track:* prefixed params
            if (in_array($key, self::RESERVED_PARAMS, true) || str_starts_with($key, 'poster:') || str_starts_with($key, 'track:')) {
                continue;
            }

            if ($value === true || $value === '' || $value === null) {
                // Boolean attribute — output key only (e.g. autoplay, muted, controls).
                // Passed via param="true" syntax: Antlers converts string "true" → PHP true.
                $parts[] = htmlspecialchars($key, ENT_QUOTES, 'UTF-8');
            } elseif ($value !== false) {
                $parts[] = htmlspecialchars($key, ENT_QUOTES, 'UTF-8')
                    .'="'.htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8').'"';
            }
        }

        return implode(' ', $parts);
    }
}
