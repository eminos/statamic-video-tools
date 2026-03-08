<?php

use Eminos\StatamicVideoTools\Support\VideoRenderer;
use Eminos\StatamicVideoTools\View\Components\Video;
use Illuminate\Support\Facades\Storage;
use Mockery as m;

// ---------------------------------------------------------------------------
// Helper — build an asset mock compatible with VideoRenderer expectations.
// ---------------------------------------------------------------------------

function makeComponentAsset(
    array $conversions = [],
    ?string $url = '/videos/hero.mp4',
    ?string $mimeType = 'video/mp4',
    ?array $poster = null,
    ?array $transcription = null,
): \Statamic\Assets\Asset {
    $asset = m::mock(\Statamic\Assets\Asset::class);
    $asset->shouldReceive('get')->with('video_conversions')->andReturn($conversions ?: null);
    $asset->shouldReceive('get')->with('video_poster')->andReturn($poster);
    $asset->shouldReceive('get')->with('video_transcription')->andReturn($transcription);
    $asset->shouldReceive('url')->andReturn($url);
    $asset->shouldReceive('mimeType')->andReturn($mimeType);

    return $asset;
}

// ---------------------------------------------------------------------------
// posterUrl
// ---------------------------------------------------------------------------

describe('Video Blade component — posterUrl', function () {
    it('is null when video_poster meta is absent', function () {
        $asset     = makeComponentAsset();
        $renderer  = new VideoRenderer;
        $component = new Video(asset: $asset);

        expect($component->posterUrl)->toBeNull();
    });

    it('returns the poster URL from video_poster meta', function () {
        $asset = makeComponentAsset(poster: ['url' => '/c/hero/hero_poster.jpg']);
        $component = new Video(asset: $asset);

        expect($component->posterUrl)->toBe('/c/hero/hero_poster.jpg');
    });
});

// ---------------------------------------------------------------------------
// sources
// ---------------------------------------------------------------------------

describe('Video Blade component — sources', function () {
    it('falls back to original asset URL when no conversions exist', function () {
        $asset     = makeComponentAsset(url: '/videos/hero.mp4', mimeType: 'video/mp4');
        $component = new Video(asset: $asset);

        expect($component->sources)->toHaveCount(1);
        expect($component->sources[0]['url'])->toBe('/videos/hero.mp4');
        expect($component->sources[0]['type'])->toBe('video/mp4');
    });

    it('returns completed conversions as sources', function () {
        $asset = makeComponentAsset(conversions: [
            'mp4_1080p' => ['status' => 'completed', 'url' => '/c/hero.mp4',  'type' => 'video/mp4',  'codec' => 'h264'],
            'webm_720p' => ['status' => 'completed', 'url' => '/c/hero.webm', 'type' => 'video/webm', 'codec' => 'vp9'],
        ]);
        $component = new Video(asset: $asset);

        $urls = array_column($component->sources, 'url');
        expect($urls)->toContain('/c/hero.mp4')
            ->and($urls)->toContain('/c/hero.webm');
    });

    it('orders sources by codec priority — AV1 before VP9 before H264', function () {
        $asset = makeComponentAsset(conversions: [
            'mp4_1080p'  => ['status' => 'completed', 'url' => '/c/h264.mp4',  'type' => 'video/mp4',  'codec' => 'h264'],
            'av1_1080p'  => ['status' => 'completed', 'url' => '/c/av1.webm',  'type' => 'video/webm', 'codec' => 'av1'],
            'webm_1080p' => ['status' => 'completed', 'url' => '/c/vp9.webm',  'type' => 'video/webm', 'codec' => 'vp9'],
        ]);
        $component = new Video(asset: $asset);

        $urls = array_column($component->sources, 'url');
        expect(array_search('/c/av1.webm', $urls))->toBeLessThan(array_search('/c/vp9.webm', $urls))
            ->and(array_search('/c/vp9.webm', $urls))->toBeLessThan(array_search('/c/h264.mp4', $urls));
    });

    it('skips pending and failed conversions', function () {
        $asset = makeComponentAsset(conversions: [
            'mp4_1080p' => ['status' => 'pending', 'url' => '/c/hero.mp4', 'type' => 'video/mp4', 'codec' => 'h264'],
        ]);
        $component = new Video(asset: $asset);

        // Falls back to original asset URL
        expect($component->sources[0]['url'])->toBe('/videos/hero.mp4');
    });

    it('is empty when asset resolves to null', function () {
        $component = new Video(asset: null);

        expect($component->sources)->toBe([]);
    });

    it('returns only HLS source when hls prop is true and HLS conversion exists', function () {
        $asset = makeComponentAsset(conversions: [
            'mp4_1080p' => ['status' => 'completed', 'url' => '/c/hero.mp4', 'type' => 'video/mp4', 'codec' => 'h264'],
            'hls_adaptive' => ['status' => 'completed', 'url' => '/c/hero/hero_hls.m3u8', 'type' => 'hls'],
        ]);
        $component = new Video(asset: $asset, hls: true);

        expect($component->sources)->toHaveCount(1);
        expect($component->sources[0]['url'])->toBe('/c/hero/hero_hls.m3u8');
        expect($component->sources[0]['type'])->toBe('application/x-mpegURL');
    });

    it('falls back to all sources when hls prop is true but no HLS conversion exists', function () {
        $asset = makeComponentAsset(conversions: [
            'mp4_1080p' => ['status' => 'completed', 'url' => '/c/hero.mp4', 'type' => 'video/mp4', 'codec' => 'h264'],
            'webm_720p' => ['status' => 'completed', 'url' => '/c/hero.webm', 'type' => 'video/webm', 'codec' => 'vp9'],
        ]);
        $component = new Video(asset: $asset, hls: true);

        $urls = array_column($component->sources, 'url');
        expect($urls)->toContain('/c/hero.mp4')
            ->and($urls)->toContain('/c/hero.webm');
    });
});

// ---------------------------------------------------------------------------
// $transcript property (clean nested context, same as Antlers pair tag)
// ---------------------------------------------------------------------------

describe('Video Blade component — $transcript', function () {
    it('is empty array when no transcription meta', function () {
        $asset     = makeComponentAsset();
        $component = new Video(asset: $asset);

        expect($component->transcript)->toBe([]);
    });

    it('is empty array when transcription status is not completed', function () {
        $asset = makeComponentAsset(transcription: ['status' => 'processing']);
        $component = new Video(asset: $asset);

        expect($component->transcript)->toBe([]);
    });

    it('contains language for completed transcription', function () {
        Storage::fake('public');

        $asset = makeComponentAsset(transcription: [
            'status'   => 'completed',
            'language' => 'sv',
            'vtt'      => ['url' => '/c/hero.vtt', 'path' => 'hero.vtt', 'disk' => 'public'],
        ]);
        $component = new Video(asset: $asset);

        expect($component->transcript['language'])->toBe('sv');
    });

    it('contains vtt_url when vtt format is available', function () {
        Storage::fake('public');

        $asset = makeComponentAsset(transcription: [
            'status'   => 'completed',
            'language' => 'en',
            'vtt'      => ['url' => '/c/hero.vtt', 'path' => 'hero.vtt', 'disk' => 'public'],
        ]);
        $component = new Video(asset: $asset);

        expect($component->transcript['vtt_url'])->toBe('/c/hero.vtt');
    });

    it('contains srt_url and json_url when those formats are available', function () {
        Storage::fake('public');

        $asset = makeComponentAsset(transcription: [
            'status'   => 'completed',
            'language' => 'en',
            'vtt'      => ['url' => '/c/hero.vtt',  'path' => 'hero.vtt',  'disk' => 'public'],
            'srt'      => ['url' => '/c/hero.srt',  'path' => 'hero.srt',  'disk' => 'public'],
            'txt'      => ['url' => '/c/hero.txt',  'path' => 'hero.txt',  'disk' => 'public'],
            'transcript' => ['url' => '/c/hero.transcript.txt', 'path' => 'hero.transcript.txt', 'disk' => 'public'],
            'json'     => ['url' => '/c/hero.json'],
        ]);
        $component = new Video(asset: $asset);

        $t = $component->transcript;
        expect($t)->toHaveKey('vtt_url', '/c/hero.vtt')
            ->and($t)->toHaveKey('srt_url', '/c/hero.srt')
            ->and($t)->toHaveKey('text_url', '/c/hero.txt')
            ->and($t)->toHaveKey('formatted_url', '/c/hero.transcript.txt')
            ->and($t)->toHaveKey('json_url', '/c/hero.json');
    });

    it('reads file content from storage into bare keys', function () {
        Storage::fake('public');
        Storage::disk('public')->put('hero.vtt', 'WEBVTT');
        Storage::disk('public')->put('hero.srt', '1\n00:00:00,000 --> 00:00:02,000\nHello');
        Storage::disk('public')->put('hero.txt', 'Hello world');
        Storage::disk('public')->put('hero.transcript.txt', '[0:00] Hello world');

        $asset = makeComponentAsset(transcription: [
            'status'     => 'completed',
            'language'   => 'en',
            'vtt'        => ['url' => '/c/hero.vtt',            'path' => 'hero.vtt',            'disk' => 'public'],
            'srt'        => ['url' => '/c/hero.srt',            'path' => 'hero.srt',            'disk' => 'public'],
            'txt'        => ['url' => '/c/hero.txt',            'path' => 'hero.txt',            'disk' => 'public'],
            'transcript' => ['url' => '/c/hero.transcript.txt', 'path' => 'hero.transcript.txt', 'disk' => 'public'],
        ]);
        $component = new Video(asset: $asset);

        $t = $component->transcript;
        expect($t['vtt'])->toBe('WEBVTT')
            ->and($t['text'])->toBe('Hello world')
            ->and($t['formatted'])->toBe('[0:00] Hello world');
    });

    it('json_url is the only json key — no raw json content', function () {
        Storage::fake('public');

        $asset = makeComponentAsset(transcription: [
            'status'   => 'completed',
            'language' => 'en',
            'json'     => ['url' => '/c/hero.json'],
        ]);
        $component = new Video(asset: $asset);

        expect($component->transcript)->toHaveKey('json_url')
            ->and($component->transcript)->not->toHaveKey('json');
    });

    it('keys match the Antlers pair tag variable names exactly', function () {
        Storage::fake('public');
        Storage::disk('public')->put('hero.vtt', 'WEBVTT');
        Storage::disk('public')->put('hero.transcript.txt', '[0:00] Hello');

        $asset = makeComponentAsset(transcription: [
            'status'     => 'completed',
            'language'   => 'en-US',
            'vtt'        => ['url' => '/c/hero.vtt',            'path' => 'hero.vtt',            'disk' => 'public'],
            'transcript' => ['url' => '/c/hero.transcript.txt', 'path' => 'hero.transcript.txt', 'disk' => 'public'],
            'json'       => ['url' => '/c/hero.json'],
        ]);
        $component = new Video(asset: $asset);

        // language code strips region suffix (en-US → en)
        expect($component->transcript['language'])->toBe('en');

        // All expected keys present (same as Antlers pair tag context)
        $expectedKeys = ['language', 'vtt', 'vtt_url', 'formatted', 'formatted_url', 'json_url'];
        foreach ($expectedKeys as $key) {
            expect($component->transcript)->toHaveKey($key);
        }
    });
});

// ---------------------------------------------------------------------------
// $transcript['track'] — used by the default Blade view for the <track> element
// ---------------------------------------------------------------------------

describe('Video Blade component — $transcript[track]', function () {
    it('includes track data when vtt is available', function () {
        Storage::fake('public');

        $asset = makeComponentAsset(transcription: [
            'status'   => 'completed',
            'language' => 'en',
            'vtt'      => ['url' => '/c/hero.vtt', 'path' => 'hero.vtt', 'disk' => 'public'],
        ]);
        $component = new Video(asset: $asset);

        expect($component->transcript)->toHaveKey('track');
        expect($component->transcript['track']['srclang'])->toBe('en');
        expect($component->transcript['track']['kind'])->toBe('subtitles');
        expect($component->transcript['track']['default'])->toBeFalse();
    });

    it('respects custom trackKind and trackDefault props', function () {
        Storage::fake('public');

        $asset = makeComponentAsset(transcription: [
            'status'   => 'completed',
            'language' => 'sv',
            'vtt'      => ['url' => '/c/hero.vtt', 'path' => 'hero.vtt', 'disk' => 'public'],
        ]);
        $component = new Video(asset: $asset, trackKind: 'captions', trackDefault: true);

        expect($component->transcript['track']['kind'])->toBe('captions');
        expect($component->transcript['track']['default'])->toBeTrue();
        expect($component->transcript['track']['srclang'])->toBe('sv');
    });

    it('does not include track key when vtt is absent', function () {
        $asset = makeComponentAsset(transcription: [
            'status'   => 'completed',
            'language' => 'en',
            'srt'      => ['url' => '/c/hero.srt', 'path' => 'hero.srt', 'disk' => 'public'],
        ]);
        Storage::fake('public');
        $component = new Video(asset: $asset);

        expect($component->transcript)->not->toHaveKey('track');
    });
});
