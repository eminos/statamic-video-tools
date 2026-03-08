<?php

use Eminos\StatamicVideoTools\Support\VideoRenderer;
use Mockery as m;

function makeVideoAsset(array $meta = [], ?string $url = 'https://example.com/video.mp4', ?string $mimeType = 'video/mp4'): \Statamic\Assets\Asset
{
    $asset = m::mock(\Statamic\Assets\Asset::class);
    $asset->shouldReceive('get')->andReturnUsing(fn (string $key) => $meta[$key] ?? null);
    $asset->shouldReceive('url')->andReturn($url);
    $asset->shouldReceive('mimeType')->andReturn($mimeType);

    return $asset;
}

// ---------------------------------------------------------------------------
// resolveAsset
// ---------------------------------------------------------------------------

describe('VideoRenderer::resolveAsset', function () {
    it('returns the asset directly when an Asset object is passed', function () {
        $asset    = makeVideoAsset();
        $renderer = new VideoRenderer;

        expect($renderer->resolveAsset($asset))->toBe($asset);
    });

    it('returns null for null input', function () {
        $renderer = new VideoRenderer;
        expect($renderer->resolveAsset(null))->toBeNull();
    });

    it('returns null for empty string', function () {
        $renderer = new VideoRenderer;
        expect($renderer->resolveAsset(''))->toBeNull();
    });
});

// ---------------------------------------------------------------------------
// buildSources
// ---------------------------------------------------------------------------

describe('VideoRenderer::buildSources', function () {
    it('returns original asset URL when no conversions exist', function () {
        $asset    = makeVideoAsset([], 'https://example.com/video.mp4', 'video/mp4');
        $renderer = new VideoRenderer;

        $sources = $renderer->buildSources([], $asset);

        expect($sources)->toHaveCount(1);
        expect($sources[0]['url'])->toBe('https://example.com/video.mp4');
    });

    it('only returns completed conversions', function () {
        $conversions = [
            'mp4_1080p' => ['status' => 'completed', 'url' => 'https://example.com/video_mp4.mp4', 'type' => 'video/mp4'],
            'webm_720p' => ['status' => 'processing', 'url' => 'https://example.com/video_webm.webm', 'type' => 'video/webm'],
        ];

        $asset    = makeVideoAsset(['video_conversions' => $conversions]);
        $renderer = new VideoRenderer;

        $sources = $renderer->buildSources($conversions, $asset);

        expect($sources)->toHaveCount(1);
        expect($sources[0]['url'])->toBe('https://example.com/video_mp4.mp4');
    });

    it('orders sources by codec priority — AV1 before H264', function () {
        $conversions = [
            'mp4_1080p' => ['status' => 'completed', 'url' => 'https://example.com/h264.mp4',  'type' => 'video/mp4'],
            'av1_1080p' => ['status' => 'completed', 'url' => 'https://example.com/av1.webm',  'type' => 'video/webm'],
        ];

        $asset    = makeVideoAsset();
        $renderer = new VideoRenderer;

        $sources = $renderer->buildSources($conversions, $asset);

        expect($sources[0]['url'])->toBe('https://example.com/av1.webm');
        expect($sources[1]['url'])->toBe('https://example.com/h264.mp4');
    });

    it('excludes HLS from default output even without fieldConfig', function () {
        $conversions = [
            'hls_adaptive' => ['status' => 'completed', 'url' => 'https://example.com/hls.m3u8', 'type' => 'hls'],
            'mp4_1080p'    => ['status' => 'completed', 'url' => 'https://example.com/h264.mp4', 'type' => 'video/mp4'],
        ];

        $asset    = makeVideoAsset();
        $renderer = new VideoRenderer;

        $sources = $renderer->buildSources($conversions, $asset);

        foreach ($sources as $source) {
            expect($source['type'])->not->toBe('application/x-mpegURL');
        }
        expect(count($sources))->toBe(1);
        expect($sources[0]['type'])->toBe('video/mp4');
    });

    it('always excludes HLS from default buildSources output', function () {
        $conversions = [
            'hls_adaptive' => ['status' => 'completed', 'url' => 'https://example.com/hls.m3u8', 'type' => 'hls'],
            'mp4_1080p'    => ['status' => 'completed', 'url' => 'https://example.com/h264.mp4', 'type' => 'video/mp4'],
        ];

        $asset    = makeVideoAsset();
        $renderer = new VideoRenderer;

        $sources = $renderer->buildSources($conversions, $asset);

        foreach ($sources as $source) {
            expect($source['type'])->not->toBe('application/x-mpegURL');
        }
    });
});

// ---------------------------------------------------------------------------
// getPosterUrl
// ---------------------------------------------------------------------------

describe('VideoRenderer::getPosterUrl', function () {
    it('returns null when no video_poster meta', function () {
        $asset    = makeVideoAsset();
        $renderer = new VideoRenderer;

        expect($renderer->getPosterUrl($asset))->toBeNull();
    });

    it('returns the poster URL from meta', function () {
        $asset    = makeVideoAsset(['video_poster' => ['url' => 'https://example.com/poster.jpg']]);
        $renderer = new VideoRenderer;

        expect($renderer->getPosterUrl($asset))->toBe('https://example.com/poster.jpg');
    });
});

// ---------------------------------------------------------------------------
// buildTranscriptContext
// ---------------------------------------------------------------------------

describe('VideoRenderer::buildTranscriptContext', function () {
    it('returns empty array when no transcription meta', function () {
        $asset    = makeVideoAsset();
        $renderer = new VideoRenderer;

        expect($renderer->buildTranscriptContext($asset))->toBe([]);
    });

    it('returns empty array when transcription status is not completed', function () {
        $asset    = makeVideoAsset(['video_transcription' => ['status' => 'processing']]);
        $renderer = new VideoRenderer;

        expect($renderer->buildTranscriptContext($asset))->toBe([]);
    });

    it('returns language for completed transcription', function () {
        $asset = makeVideoAsset(['video_transcription' => [
            'status'   => 'completed',
            'language' => 'en',
            'vtt'      => ['url' => 'https://example.com/video.vtt'],
        ]]);

        \Illuminate\Support\Facades\Storage::fake('public');

        $renderer = new VideoRenderer;
        $data     = $renderer->buildTranscriptContext($asset);

        expect($data['language'])->toBe('en');
        expect($data['vtt_url'])->toBe('https://example.com/video.vtt');
    });

    it('strips region suffix from language code', function () {
        $asset = makeVideoAsset(['video_transcription' => [
            'status'   => 'completed',
            'language' => 'en-US',
        ]]);

        $renderer = new VideoRenderer;
        $data     = $renderer->buildTranscriptContext($asset);

        expect($data['language'])->toBe('en');
    });

    it('includes track data when vtt is available', function () {
        $asset = makeVideoAsset(['video_transcription' => [
            'status'   => 'completed',
            'language' => 'en',
            'vtt'      => ['url' => 'https://example.com/video.vtt'],
        ]]);

        \Illuminate\Support\Facades\Storage::fake('public');

        $renderer = new VideoRenderer;
        $data     = $renderer->buildTranscriptContext($asset);

        expect($data)->toHaveKey('track');
        expect($data['track']['srclang'])->toBe('en');
        expect($data['track']['src'])->toBe('https://example.com/video.vtt');
        expect($data['track']['kind'])->toBe('subtitles');
        expect($data['track']['default'])->toBeFalse();
    });

    it('respects custom track kind and default flag', function () {
        $asset = makeVideoAsset(['video_transcription' => [
            'status'   => 'completed',
            'language' => 'sv',
            'vtt'      => ['url' => 'https://example.com/video.vtt'],
        ]]);

        \Illuminate\Support\Facades\Storage::fake('public');

        $renderer = new VideoRenderer;
        $data     = $renderer->buildTranscriptContext($asset, 'captions', true);

        expect($data['track']['kind'])->toBe('captions');
        expect($data['track']['default'])->toBeTrue();
        expect($data['track']['srclang'])->toBe('sv');
    });

    it('does not include track key when vtt format is absent', function () {
        $asset = makeVideoAsset(['video_transcription' => [
            'status'   => 'completed',
            'language' => 'en',
            'srt'      => ['url' => 'https://example.com/video.srt'],
        ]]);

        \Illuminate\Support\Facades\Storage::fake('public');

        $renderer = new VideoRenderer;
        $data     = $renderer->buildTranscriptContext($asset);

        expect($data)->not->toHaveKey('track');
    });
});

// ---------------------------------------------------------------------------
// buildTranscriptHtml — timestamp formatting
// ---------------------------------------------------------------------------

describe('buildTranscriptHtml', function () {

    it('formats timestamps as M:SS when all paragraphs are under 1 hour', function () {
        // formatted transcript with paragraphs under 60 minutes
        $formatted = "[0:00] First paragraph text.\n\n[5:30] Second paragraph text.";

        $asset = makeVideoAsset(['video_transcription' => [
            'status'    => 'completed',
            'language'  => 'en',
            'formatted' => ['url' => 'https://example.com/video.transcript'],
            'vtt'       => ['url' => 'https://example.com/video.vtt'],
        ]]);

        \Illuminate\Support\Facades\Storage::fake('public');

        // We test buildTranscriptHtml via buildTranscriptContext which calls it internally.
        // Inject the formatted content by mocking Storage to return the formatted text.
        // Since we can't easily stub file reads here, test the renderer method directly via reflection.
        $renderer  = new \Eminos\StatamicVideoTools\Support\VideoRenderer;
        $ref       = new \ReflectionClass($renderer);
        $method    = $ref->getMethod('buildTranscriptHtml');
        $method->setAccessible(true);

        $html = $method->invoke($renderer, $formatted);

        // Should use M:SS — no hour prefix
        expect($html)->toContain('data-time="0:00"');
        expect($html)->toContain('data-time="5:30"');
        expect($html)->not->toContain('data-time="0:0:00"');
        expect($html)->not->toContain('data-time="0:05:30"');
    });

    it('formats timestamps as H:MM:SS when any paragraph is at or over 1 hour', function () {
        $formatted = "[0:00] Intro.\n\n[1:00:00] One hour mark.\n\n[1:30:45] Further in.";

        $renderer = new \Eminos\StatamicVideoTools\Support\VideoRenderer;
        $ref      = new \ReflectionClass($renderer);
        $method   = $ref->getMethod('buildTranscriptHtml');
        $method->setAccessible(true);

        $html = $method->invoke($renderer, $formatted);

        // Button display text should use H:MM:SS for all paragraphs when video is over 1 hour
        // data-time preserves the original timestamp string from the transcript file
        // data-seconds is used by JS for seeking
        expect($html)->toContain('>0:00:00<');    // button display for 0s in H:MM:SS mode
        expect($html)->toContain('>1:00:00<');    // button display for 3600s
        expect($html)->toContain('>1:30:45<');    // button display for 5445s
        expect($html)->toContain('data-seconds="3600"');
        expect($html)->toContain('data-seconds="5445"');
        // Should NOT show plain M:SS as button text when video is over an hour
        expect($html)->not->toContain('>0:00<');
    });

    it('renders button and span elements for each paragraph', function () {
        $formatted = "[0:00] Hello world.\n\n[2:15] Second paragraph.";

        $renderer = new \Eminos\StatamicVideoTools\Support\VideoRenderer;
        $ref      = new \ReflectionClass($renderer);
        $method   = $ref->getMethod('buildTranscriptHtml');
        $method->setAccessible(true);

        $html = $method->invoke($renderer, $formatted);

        expect($html)->toContain('<button');
        expect($html)->toContain('<span>');
        expect($html)->toContain('Hello world.');
        expect($html)->toContain('Second paragraph.');
    });

    it('handles edge case of exactly 1 hour (3600 seconds) as H:MM:SS', function () {
        $formatted = "[0:00] Start.\n\n[1:00:00] Exactly one hour.";

        $renderer = new \Eminos\StatamicVideoTools\Support\VideoRenderer;
        $ref      = new \ReflectionClass($renderer);
        $method   = $ref->getMethod('buildTranscriptHtml');
        $method->setAccessible(true);

        $html = $method->invoke($renderer, $formatted);

        expect($html)->toContain('data-seconds="3600"');
        expect($html)->toContain('data-time="1:00:00"');
    });

});
