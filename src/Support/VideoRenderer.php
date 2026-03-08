<?php

namespace Eminos\StatamicVideoTools\Support;

use Illuminate\Support\Facades\Storage;
use Statamic\Assets\Asset;
use Statamic\Facades\Asset as AssetFacade;
use Statamic\Facades\Image;

/**
 * Shared rendering logic for the {{ video }} Antlers tag and <x-video> Blade component.
 *
 * Extracts sources, poster URL, transcription track data, and field config from
 * an asset so both rendering paths produce identical output.
 */
class VideoRenderer
{
    /**
     * Codec output priority (lower = rendered first / preferred by browser).
     * AV1 → VP9 → HEVC → H.264 → HLS (adaptive, last).
     */
    private const CODEC_PRIORITY = [
        'av1'  => 1,
        'vp9'  => 2,
        'hevc' => 3,
        'h264' => 4,
        'hls'  => 100,
    ];

    private const LANGUAGE_NAMES = [
        'en' => 'English', 'es' => 'Spanish', 'fr' => 'French', 'de' => 'German',
        'it' => 'Italian', 'pt' => 'Portuguese', 'nl' => 'Dutch', 'ru' => 'Russian',
        'zh' => 'Chinese', 'ja' => 'Japanese', 'ko' => 'Korean', 'ar' => 'Arabic',
        'hi' => 'Hindi', 'sv' => 'Swedish', 'da' => 'Danish', 'no' => 'Norwegian',
        'fi' => 'Finnish', 'pl' => 'Polish', 'tr' => 'Turkish', 'th' => 'Thai',
        'vi' => 'Vietnamese', 'id' => 'Indonesian', 'cs' => 'Czech', 'uk' => 'Ukrainian',
        'he' => 'Hebrew',
    ];

    /**
     * Resolve an asset from a value (Asset object, asset ID string, or null).
     */
    public function resolveAsset(mixed $param): ?Asset
    {
        if ($param instanceof Asset) {
            return $param;
        }

        if (is_string($param) && $param !== '') {
            return AssetFacade::find($param);
        }

        return null;
    }

    /**
     * Build the ordered list of <source> descriptors from video_conversions metadata.
     *
     * @param  array  $conversions  Raw video_conversions meta
     * @param  Asset  $asset
     * @param  array  $fieldConfig  Optional field config from blueprint (presets filter, HLS flag)
     * @return array<int, array{url: string, type: string, priority: int}>
     */
    public function buildSources(array $conversions, Asset $asset, array $fieldConfig = [], bool $hlsOnly = false): array
    {
        $completed = array_filter(
            $conversions,
            fn ($c) => ($c['status'] ?? '') === 'completed'
        );

        if (empty($completed)) {
            $url = $asset->url();

            return $url ? [['url' => $url, 'type' => $asset->mimeType() ?? 'video/mp4', 'priority' => 99]] : [];
        }

        // hls param: return only the HLS source when available, fall back to all sources.
        if ($hlsOnly) {
            $hls = array_filter($completed, fn ($c) => ($c['type'] ?? '') === 'hls');
            if (! empty($hls)) {
                $entry = reset($hls);

                return [['url' => $entry['url'], 'type' => 'application/x-mpegURL', 'priority' => 1]];
            }
            // No HLS conversion available — fall through to normal source selection.
        }

        // HLS is always excluded from the default source list.
        // Use the `hls` param on the {{ video }} tag to explicitly request HLS-only output.
        $completed = array_filter($completed, fn ($c) => ($c['type'] ?? null) !== 'hls');

        if (! empty($fieldConfig)) {
            $allowedPresets = $fieldConfig['video_conversions'] ?? [];
            if (! empty($allowedPresets)) {
                $completed = array_filter($completed, fn ($name) => in_array($name, $allowedPresets, true), ARRAY_FILTER_USE_KEY);
            }

            if (empty($completed)) {
                $url = $asset->url();

                return $url ? [['url' => $url, 'type' => $asset->mimeType() ?? 'video/mp4', 'priority' => 99]] : [];
            }
        }

        // Alpha mode: if any preset starts with "alpha_", only render those.
        $alpha = array_filter($completed, fn ($name) => str_starts_with($name, 'alpha_'), ARRAY_FILTER_USE_KEY);
        $toUse = empty($alpha) ? $completed : $alpha;

        $sources = $this->formatSources($toUse);
        usort($sources, fn ($a, $b) => $a['priority'] <=> $b['priority']);

        return $sources;
    }

    /**
     * Get the poster URL from asset meta, optionally manipulated via Glide.
     *
     * @param  array  $glideParams  Associative array of Glide params (w, h, q, fit)
     */
    public function getPosterUrl(Asset $asset, array $glideParams = []): ?string
    {
        $poster = $asset->get('video_poster');

        if (! $poster || empty($poster['url'])) {
            return null;
        }

        $url = $poster['url'];

        if (empty($glideParams)) {
            return $url;
        }

        try {
            $manipulator = Image::manipulate($url);
            foreach ($glideParams as $param => $value) {
                $manipulator->$param($value);
            }

            return $manipulator->build();
        } catch (\Throwable) {
            return $url;
        }
    }

    /**
     * Build the transcript context array used by both the {{ video }} Antlers pair tag
     * and the <x-video> Blade component.
     *
     * Content keys:   vtt, srt, text, formatted  (file content read from storage)
     * URL keys:       vtt_url, srt_url, text_url, formatted_url, json_url
     * Meta key:       language  (ISO code, region suffix stripped)
     * View helper:    track — { src, srclang, label, kind, default } for <track> element
     *
     * The Antlers pair tag does not use `track` (developers write their own <track>).
     * The Blade component auto-render view uses `track` to inject the <track> element.
     *
     * Returns an empty array when no completed transcription exists.
     */
    public function buildTranscriptContext(
        Asset $asset,
        string $trackKind = 'subtitles',
        bool $trackDefault = false,
    ): array {
        $transcription = $asset->get('video_transcription');

        if (! $transcription || ($transcription['status'] ?? null) !== 'completed') {
            return [];
        }

        $languageCode = $transcription['language'] ?? 'unknown';
        $srclang      = explode('-', $languageCode)[0];
        $data         = ['language' => $srclang];

        // metaKey => varKey (bare = content, bare_url = URL)
        $formatMap = [
            'vtt'        => 'vtt',
            'srt'        => 'srt',
            'txt'        => 'text',
            'transcript' => 'formatted',
        ];

        foreach ($formatMap as $metaKey => $varKey) {
            $entry = $transcription[$metaKey] ?? null;

            if (! $entry) {
                continue;
            }

            if (! empty($entry['url'])) {
                $data["{$varKey}_url"] = $entry['url'];
            }

            $disk = $entry['disk'] ?? config('filesystems.default', 'local');
            $path = $entry['path'] ?? null;

            if ($path) {
                try {
                    $data[$varKey] = Storage::disk($disk)->get($path) ?? '';
                } catch (\Throwable) {
                    $data[$varKey] = '';
                }
            }
        }

        // JSON is URL-only — raw word-level content is not useful in templates.
        if (! empty($transcription['json']['url'])) {
            $data['json_url'] = $transcription['json']['url'];
        }

        // transcript.html — HTML version of the formatted transcript for easy template use.
        // Each paragraph becomes: <div data-seconds="N"><button ...>M:SS</button><span>text</span></div>
        // A single delegated click handler + Tailwind child selectors are all that's needed.
        if (! empty($data['formatted'])) {
            $data['html'] = $this->buildTranscriptHtml($data['formatted']);
        }

        // track — helper for the Blade auto-render view's <track> element.
        if (! empty($transcription['vtt']['url'])) {
            $data['track'] = [
                'src'     => $transcription['vtt']['url'],
                'srclang' => $srclang,
                'label'   => $this->getLanguageName($srclang),
                'kind'    => $trackKind,
                'default' => $trackDefault,
            ];
        }

        return $data;
    }

    /**
     * Convert the plain-text formatted transcript into semantic HTML.
     *
     * Input:  "[0:00] Some text\n\n[0:42] More text\n\n"
     * Output: one <div> per paragraph, each containing:
     *   - <button type="button" data-seconds="0" data-time="0:00">0:00</button>
     *   - <span>Some text</span>
     *
     * Usage in Antlers:  {{ transcript.html | raw }}
     * Usage in Blade:    {!! $transcript['html'] !!}
     *
     * Add a single delegated click listener on the container to seek the video:
     *   container.addEventListener('click', e => {
     *     const btn = e.target.closest('[data-seconds]');
     *     if (btn) { video.currentTime = btn.dataset.seconds; video.play(); }
     *   });
     */
    private function buildTranscriptHtml(string $formatted): string
    {
        $paragraphs = preg_split('/\n\n+/', trim($formatted));

        // First pass: determine the maximum timestamp to decide the format mode.
        $maxSeconds = 0;
        $parsed     = [];
        foreach ($paragraphs as $para) {
            if (! preg_match('/^\[(\d+:\d{2}(?::\d{2})?)\]\s*([\s\S]+)/u', trim($para), $m)) {
                continue;
            }
            $seconds    = $this->timestampToSeconds($m[1]);
            $maxSeconds = max($maxSeconds, $seconds);
            $parsed[]   = ['ts' => $m[1], 'text' => trim($m[2]), 'seconds' => $seconds];
        }

        $useHours = $maxSeconds >= 3600;
        $html     = '';

        foreach ($parsed as $entry) {
            $display = $this->formatSeconds($entry['seconds'], $useHours);

            $html .= sprintf(
                '<div data-seconds="%d"><button type="button" data-seconds="%d" data-time="%s">%s</button><span>%s</span></div>',
                $entry['seconds'],
                $entry['seconds'],
                htmlspecialchars($entry['ts'], ENT_QUOTES, 'UTF-8'),
                htmlspecialchars($display, ENT_QUOTES, 'UTF-8'),
                htmlspecialchars($entry['text'], ENT_QUOTES, 'UTF-8'),
            );
        }

        return $html;
    }

    /**
     * Parse H:MM:SS or M:SS timestamp string into total seconds.
     */
    private function timestampToSeconds(string $ts): int
    {
        $parts = array_map('intval', explode(':', $ts));

        return match (count($parts)) {
            3       => $parts[0] * 3600 + $parts[1] * 60 + $parts[2],
            default => $parts[0] * 60 + ($parts[1] ?? 0),
        };
    }

    /**
     * Format total seconds as M:SS or H:MM:SS for display in timestamp buttons.
     */
    private function formatSeconds(int $seconds, bool $useHours = false): string
    {
        if ($useHours) {
            $h = intdiv($seconds, 3600);
            $m = intdiv($seconds % 3600, 60);
            $s = $seconds % 60;

            return $h . ':' . str_pad((string) $m, 2, '0', STR_PAD_LEFT) . ':' . str_pad((string) $s, 2, '0', STR_PAD_LEFT);
        }

        return intdiv($seconds, 60) . ':' . str_pad((string) ($seconds % 60), 2, '0', STR_PAD_LEFT);
    }

    public function getLanguageName(string $code): string
    {
        return self::LANGUAGE_NAMES[strtolower($code)] ?? ucfirst($code);
    }

    private function formatSources(array $conversions): array
    {
        $sources = [];

        foreach ($conversions as $presetName => $conversion) {
            $url = $conversion['url'] ?? null;

            if (! $url) {
                continue;
            }

            if (($conversion['type'] ?? '') === 'hls') {
                $sources[] = ['url' => $url, 'type' => 'application/x-mpegURL', 'priority' => self::CODEC_PRIORITY['hls']];
                continue;
            }

            $sources[] = [
                'url'      => $url,
                'type'     => $conversion['type'] ?? 'video/mp4',
                'priority' => $this->getCodecPriority($presetName, $conversion),
            ];
        }

        return $sources;
    }

    private function getCodecPriority(string $presetName, array $conversion): int
    {
        $codec  = strtolower($conversion['codec'] ?? '');
        $preset = strtolower($presetName);

        if (str_contains($codec, 'av1') || str_contains($preset, 'av1')) {
            return self::CODEC_PRIORITY['av1'];
        }

        if (str_contains($codec, 'vp9') || str_contains($codec, 'vpx') || str_contains($preset, 'vp9')
            || (str_contains($preset, 'webm') && ! str_contains($preset, 'av1'))) {
            return self::CODEC_PRIORITY['vp9'];
        }

        if (str_contains($codec, 'hevc') || str_contains($codec, 'h265') || str_contains($codec, 'hvc1')
            || str_contains($preset, 'hevc')) {
            return self::CODEC_PRIORITY['hevc'];
        }

        return self::CODEC_PRIORITY['h264'];
    }
}
