<?php

use Eminos\StatamicVideoTools\Tags\VideoTag;
use Mockery as m;

// ---------------------------------------------------------------------------
// Helper: build a VideoTag instance with params pre-loaded.
// ---------------------------------------------------------------------------

function makeTag(array $params): VideoTag
{
    $tag = new VideoTag;
    $tag->setContext([]);
    // Parameters::make() handles colon-prefix resolution; we bypass it here
    // by injecting a plain Collection directly, which is fine for unit tests.
    $tag->setParameters($params);

    return $tag;
}

/**
 * Build a VideoTag with a mocked blueprint field config for the given field handle.
 *
 * @param  array  $params  Tag parameters (must include 'field' key)
 * @param  array  $fieldConfig  Blueprint field config values, e.g. ['video_conversions' => [...]]
 */
function makeTagWithFieldConfig(array $params, array $fieldConfig): VideoTag
{
    $field = m::mock(\Statamic\Fields\Field::class);
    $field->shouldReceive('get')->with('video_conversions', [])->andReturn($fieldConfig['video_conversions'] ?? []);

    $blueprint = m::mock(\Statamic\Fields\Blueprint::class);
    $blueprint->shouldReceive('hasField')->with($params['field'])->andReturn(true);
    $blueprint->shouldReceive('field')->with($params['field'])->andReturn($field);

    $page = m::mock(\Statamic\Entries\Entry::class);
    $page->shouldReceive('blueprint')->andReturn($blueprint);

    $tag = new VideoTag;
    $tag->setContext(['page' => $page]);
    $tag->setParameters($params);

    return $tag;
}

function mockAsset(array $conversions = [], string $url = '/videos/hero.mp4', string $mime = 'video/mp4', ?array $poster = null, ?array $transcription = null): \Statamic\Assets\Asset
{
    $asset = m::mock(\Statamic\Assets\Asset::class);
    $asset->shouldReceive('get')->with('video_conversions')->andReturn($conversions ?: null);
    $asset->shouldReceive('get')->with('video_poster')->andReturn($poster);
    $asset->shouldReceive('get')->with('video_transcription')->andReturn($transcription);
    $asset->shouldReceive('url')->andReturn($url);
    $asset->shouldReceive('mimeType')->andReturn($mime);

    return $asset;
}

// ---------------------------------------------------------------------------
// Tests
// ---------------------------------------------------------------------------

test('returns empty string when asset param is missing', function () {
    $tag = makeTag([]);
    expect($tag->index())->toBe('');
});

test('returns empty string when asset cannot be resolved', function () {
    $tag = makeTag(['asset' => null]);
    expect($tag->index())->toBe('');
});

test('falls back to original asset url when no conversions exist', function () {
    $asset = mockAsset([]);
    $tag = makeTag(['asset' => $asset]);

    $result = $tag->index();

    expect($result)
        ->toContain('<video>')
        ->toContain('<source src="/videos/hero.mp4" type="video/mp4">');
});

test('renders completed conversions as source tags', function () {
    $asset = mockAsset([
        'mp4_1080p' => [
            'status' => 'completed',
            'url' => '/conversions/hero/hero_mp4_1080p.mp4',
            'type' => 'video/mp4',
            'codec' => 'h264',
        ],
        'webm_720p' => [
            'status' => 'completed',
            'url' => '/conversions/hero/hero_webm_720p.webm',
            'type' => 'video/webm',
            'codec' => 'vp9',
        ],
    ]);

    $tag = makeTag(['asset' => $asset]);
    $result = $tag->index();

    expect($result)
        ->toContain('<video>')
        ->toContain('<source src="/conversions/hero/hero_mp4_1080p.mp4" type="video/mp4">')
        ->toContain('<source src="/conversions/hero/hero_webm_720p.webm" type="video/webm">');
});

test('skips pending and failed conversions', function () {
    $asset = mockAsset([
        'mp4_1080p' => ['status' => 'pending', 'url' => '/conversions/hero/hero_mp4_1080p.mp4', 'type' => 'video/mp4', 'codec' => 'h264'],
        'webm_720p' => ['status' => 'failed', 'url' => '/conversions/hero/hero_webm_720p.webm', 'type' => 'video/webm', 'codec' => 'vp9'],
    ]);

    // When all conversions are non-completed it falls back to the original URL.
    $tag = makeTag(['asset' => $asset]);
    $result = $tag->index();

    expect($result)
        ->toContain('<source src="/videos/hero.mp4" type="video/mp4">')
        ->not->toContain('hero_mp4_1080p')
        ->not->toContain('hero_webm_720p');
});

test('orders sources by codec priority: AV1 before VP9 before H264', function () {
    $asset = mockAsset([
        'mp4_1080p' => ['status' => 'completed', 'url' => '/c/hero_h264.mp4', 'type' => 'video/mp4', 'codec' => 'h264'],
        'av1_1080p' => ['status' => 'completed', 'url' => '/c/hero_av1.webm', 'type' => 'video/webm', 'codec' => 'av1'],
        'webm_1080p' => ['status' => 'completed', 'url' => '/c/hero_vp9.webm', 'type' => 'video/webm', 'codec' => 'vp9'],
    ]);

    $tag = makeTag(['asset' => $asset]);
    $result = $tag->index();

    $av1Pos = strpos($result, 'hero_av1');
    $vp9Pos = strpos($result, 'hero_vp9');
    $h264Pos = strpos($result, 'hero_h264');

    expect($av1Pos)->toBeLessThan($vp9Pos)
        ->and($vp9Pos)->toBeLessThan($h264Pos);
});

test('renders only alpha conversions when alpha presets are present', function () {
    $asset = mockAsset([
        'mp4_1080p' => ['status' => 'completed', 'url' => '/c/hero_h264.mp4', 'type' => 'video/mp4', 'codec' => 'h264'],
        'alpha_mp4_hevc' => ['status' => 'completed', 'url' => '/c/hero_hevc_alpha.mp4', 'type' => 'video/mp4', 'codec' => 'hevc'],
        'alpha_webm_av1' => ['status' => 'completed', 'url' => '/c/hero_av1_alpha.webm', 'type' => 'video/webm', 'codec' => 'av1'],
    ]);

    $tag = makeTag(['asset' => $asset]);
    $result = $tag->index();

    expect($result)
        ->toContain('hero_hevc_alpha')
        ->toContain('hero_av1_alpha')
        ->not->toContain('hero_h264');
});

test('passes html attributes to the video element', function () {
    $asset = mockAsset([
        'mp4' => ['status' => 'completed', 'url' => '/c/hero.mp4', 'type' => 'video/mp4', 'codec' => 'h264'],
    ]);

    $tag = makeTag(['asset' => $asset, 'autoplay' => true, 'muted' => true, 'class' => 'w-full']);
    $result = $tag->index();

    expect($result)->toContain('<video autoplay muted class="w-full">');
});

test('does not include asset key in html attributes', function () {
    $asset = mockAsset([
        'mp4' => ['status' => 'completed', 'url' => '/c/hero.mp4', 'type' => 'video/mp4', 'codec' => 'h264'],
    ]);

    $tag = makeTag(['asset' => $asset]);
    $result = $tag->index();

    expect($result)->not->toContain('asset=');
});

test('handles hls conversion with correct mime type', function () {
    $asset = mockAsset([
        'hls_adaptive' => [
            'status' => 'completed',
            'url' => '/c/hero/hero_hls.m3u8',
            'type' => 'hls',
        ],
    ]);

    $tag = makeTag(['asset' => $asset]);
    $result = $tag->index();

    // HLS is always excluded from default output — use the `hls` param for HLS-only output.
    expect($result)->not->toContain('hero_hls.m3u8');
});

test('returns empty string gracefully when asset has no url', function () {
    $asset = m::mock(\Statamic\Assets\Asset::class);
    $asset->shouldReceive('get')->with('video_conversions')->andReturn(null);
    $asset->shouldReceive('get')->with('video_poster')->andReturn(null);
    $asset->shouldReceive('get')->with('video_transcription')->andReturn(null);
    $asset->shouldReceive('url')->andReturn(null);
    $asset->shouldReceive('mimeType')->andReturn(null);

    $tag = makeTag(['asset' => $asset]);
    $result = $tag->index();

    expect(preg_replace('/\s+/', '', $result))->toBe('<video></video>');
});

// ---------------------------------------------------------------------------
// Field config filtering (appendConfigFields / blueprint field lookup)
// ---------------------------------------------------------------------------

test('field param is not rendered as an html attribute', function () {
    $asset = mockAsset([
        'mp4_1080p' => ['status' => 'completed', 'url' => '/c/hero.mp4', 'type' => 'video/mp4', 'codec' => 'h264'],
    ]);

    $tag = makeTagWithFieldConfig(
        ['asset' => $asset, 'field' => 'hero_video'],
        ['video_conversions' => []]
    );
    $result = $tag->index();

    expect($result)->not->toContain('field=');
});

test('video_conversions allowlist restricts which presets are rendered', function () {
    $asset = mockAsset([
        'mp4_1080p' => ['status' => 'completed', 'url' => '/c/hero_mp4.mp4', 'type' => 'video/mp4', 'codec' => 'h264'],
        'webm_720p' => ['status' => 'completed', 'url' => '/c/hero_webm.webm', 'type' => 'video/webm', 'codec' => 'vp9'],
        'av1_1080p' => ['status' => 'completed', 'url' => '/c/hero_av1.webm', 'type' => 'video/webm', 'codec' => 'av1'],
    ]);

    $tag = makeTagWithFieldConfig(
        ['asset' => $asset, 'field' => 'hero_video'],
        ['video_conversions' => ['mp4_1080p', 'av1_1080p']]
    );
    $result = $tag->index();

    expect($result)
        ->toContain('hero_mp4')
        ->toContain('hero_av1')
        ->not->toContain('hero_webm');
});

test('hls source is always excluded from default tag output', function () {
    $asset = mockAsset([
        'mp4_1080p' => ['status' => 'completed', 'url' => '/c/hero.mp4', 'type' => 'video/mp4', 'codec' => 'h264'],
        'hls_adaptive' => ['status' => 'completed', 'url' => '/c/hero.m3u8', 'type' => 'hls'],
    ]);

    $tag = makeTagWithFieldConfig(
        ['asset' => $asset, 'field' => 'hero_video'],
        ['video_conversions' => []]
    );
    $result = $tag->index();

    expect($result)
        ->toContain('hero.mp4')
        ->not->toContain('hero.m3u8');
});

test('falls back to original url when field config filters out all conversions', function () {
    $asset = mockAsset([
        'mp4_1080p' => ['status' => 'completed', 'url' => '/c/hero.mp4', 'type' => 'video/mp4', 'codec' => 'h264'],
    ]);

    // Allow only 'webm_720p' — but that conversion doesn't exist / isn't completed.
    $tag = makeTagWithFieldConfig(
        ['asset' => $asset, 'field' => 'hero_video'],
        ['video_conversions' => ['webm_720p']]
    );
    $result = $tag->index();

    expect($result)->toContain('<source src="/videos/hero.mp4" type="video/mp4">');
});

test('without field param hls is still excluded from output', function () {
    $asset = mockAsset([
        'mp4_1080p'    => ['status' => 'completed', 'url' => '/c/hero_mp4.mp4', 'type' => 'video/mp4', 'codec' => 'h264'],
        'hls_adaptive' => ['status' => 'completed', 'url' => '/c/hero.m3u8', 'type' => 'hls'],
    ]);

    // No 'field' param — HLS is still excluded; use the `hls` param for HLS-only output.
    $tag = makeTag(['asset' => $asset]);
    $result = $tag->index();

    expect($result)
        ->toContain('hero_mp4')
        ->not->toContain('hero.m3u8');
});

// ---------------------------------------------------------------------------
// Poster tests
// ---------------------------------------------------------------------------

test('renders poster attribute when video_poster is available', function () {
    $asset = mockAsset(
        conversions: [
            'mp4_1080p' => ['status' => 'completed', 'url' => '/c/hero.mp4', 'type' => 'video/mp4', 'codec' => 'h264'],
        ],
        poster: ['url' => '/c/hero/hero_poster.jpg', 'path' => 'conversions/hero/hero_poster.jpg', 'disk' => 'public']
    );

    $tag = makeTag(['asset' => $asset]);
    $result = $tag->index();

    expect($result)->toContain('poster="/c/hero/hero_poster.jpg"');
});

test('does not render poster attribute when video_poster is not available', function () {
    $asset = mockAsset([
        'mp4_1080p' => ['status' => 'completed', 'url' => '/c/hero.mp4', 'type' => 'video/mp4', 'codec' => 'h264'],
    ]);

    $tag = makeTag(['asset' => $asset]);
    $result = $tag->index();

    expect($result)->not->toContain('poster=');
});

// ---------------------------------------------------------------------------
// Pair tag mode ({{ video }}...{{ /video }})
// ---------------------------------------------------------------------------

/**
 * Build a tag in pair mode using a mock TagRenderer that captures the data
 * passed to parse() so we can assert on the injected context variables.
 *
 * Returns [$tag, $capture] where $capture is a stdClass with a `data` property
 * that is populated (by reference via object) once $tag->index() is called.
 */
function makePairTag(array $params): array
{
    $capture       = new \stdClass;
    $capture->data = [];

    $renderer = m::mock(\Statamic\Contracts\View\TagRenderer::class);
    $renderer->shouldReceive('getLanguage')->andReturn('antlers');
    // zeroOrMoreTimes() so early-return paths (null asset) don't fail the expectation.
    $renderer->shouldReceive('render')
        ->zeroOrMoreTimes()
        ->withArgs(function (string $content, array $data) use ($capture) {
            $capture->data = $data;

            return true;
        })
        ->andReturn('__inner__');

    $tag = new \Eminos\StatamicVideoTools\Tags\VideoTag;
    $tag->setContext([]);
    $tag->setParameters($params);
    $tag->setContent('inner content');
    $tag->setTagRenderer($renderer);

    return [$tag, $capture];
}

test('pair mode — returns inner content, not a <video> element', function () {
    $asset = mockAsset([
        'mp4_1080p' => ['status' => 'completed', 'url' => '/c/hero.mp4', 'type' => 'video/mp4', 'codec' => 'h264'],
    ]);

    [$tag] = makePairTag(['asset' => $asset]);
    $result = $tag->index();

    expect($result)->toBe('__inner__')
        ->and($result)->not->toContain('<video');
});

test('pair mode — sources contains url and type for each completed conversion', function () {
    $asset = mockAsset([
        'mp4_1080p' => ['status' => 'completed', 'url' => '/c/hero.mp4',  'type' => 'video/mp4',  'codec' => 'h264'],
        'webm_720p' => ['status' => 'completed', 'url' => '/c/hero.webm', 'type' => 'video/webm', 'codec' => 'vp9'],
    ]);

    [$tag, $capture] = makePairTag(['asset' => $asset]);
    $tag->index();

    expect($capture->data)->toHaveKey('sources');
    $urls = array_column($capture->data['sources'], 'url');
    expect($urls)->toContain('/c/hero.mp4')
        ->and($urls)->toContain('/c/hero.webm');
    // priority must NOT leak into pair context
    expect($capture->data['sources'][0])->not->toHaveKey('priority');
});

test('pair mode — sources items have only url and type keys', function () {
    $asset = mockAsset([
        'mp4_1080p' => ['status' => 'completed', 'url' => '/c/hero.mp4', 'type' => 'video/mp4', 'codec' => 'h264'],
    ]);

    [$tag, $capture] = makePairTag(['asset' => $asset]);
    $tag->index();

    $source = $capture->data['sources'][0];
    expect(array_keys($source))->toBe(['url', 'type']);
});

test('pair mode — poster_url is exposed when video_poster exists', function () {
    $asset = mockAsset(
        conversions: ['mp4_1080p' => ['status' => 'completed', 'url' => '/c/hero.mp4', 'type' => 'video/mp4', 'codec' => 'h264']],
        poster: ['url' => '/c/hero/poster.jpg']
    );

    [$tag, $capture] = makePairTag(['asset' => $asset]);
    $tag->index();

    expect($capture->data)->toHaveKey('poster_url', '/c/hero/poster.jpg');
});

test('pair mode — poster_url is null when no video_poster', function () {
    $asset = mockAsset([
        'mp4_1080p' => ['status' => 'completed', 'url' => '/c/hero.mp4', 'type' => 'video/mp4', 'codec' => 'h264'],
    ]);

    [$tag, $capture] = makePairTag(['asset' => $asset]);
    $tag->index();

    expect($capture->data['poster_url'])->toBeNull();
});

test('pair mode — transcript is empty array when no transcription', function () {
    $asset = mockAsset([
        'mp4_1080p' => ['status' => 'completed', 'url' => '/c/hero.mp4', 'type' => 'video/mp4', 'codec' => 'h264'],
    ]);

    [$tag, $capture] = makePairTag(['asset' => $asset]);
    $tag->index();

    expect($capture->data)->toHaveKey('transcript');
    expect($capture->data['transcript'])->toBe([]);
});

test('pair mode — transcript is empty array when transcription is not completed', function () {
    $asset = mockAsset(
        conversions: ['mp4_1080p' => ['status' => 'completed', 'url' => '/c/hero.mp4', 'type' => 'video/mp4', 'codec' => 'h264']],
        transcription: ['status' => 'processing']
    );

    [$tag, $capture] = makePairTag(['asset' => $asset]);
    $tag->index();

    expect($capture->data['transcript'])->toBe([]);
});

test('pair mode — transcript.language is set for completed transcription', function () {
    $asset = mockAsset(
        conversions: ['mp4_1080p' => ['status' => 'completed', 'url' => '/c/hero.mp4', 'type' => 'video/mp4', 'codec' => 'h264']],
        transcription: [
            'status'   => 'completed',
            'language' => 'en',
            'vtt'      => ['url' => '/c/hero/hero.vtt', 'path' => 'conversions/hero/hero.vtt', 'disk' => 'public'],
        ]
    );

    \Illuminate\Support\Facades\Storage::fake('public');

    [$tag, $capture] = makePairTag(['asset' => $asset]);
    $tag->index();

    expect($capture->data['transcript']['language'])->toBe('en');
});

test('pair mode — transcript.vtt_url is set when vtt format exists', function () {
    $asset = mockAsset(
        conversions: ['mp4_1080p' => ['status' => 'completed', 'url' => '/c/hero.mp4', 'type' => 'video/mp4', 'codec' => 'h264']],
        transcription: [
            'status'   => 'completed',
            'language' => 'en',
            'vtt'      => ['url' => '/c/hero/hero.vtt', 'path' => 'conversions/hero/hero.vtt', 'disk' => 'public'],
            'srt'      => ['url' => '/c/hero/hero.srt', 'path' => 'conversions/hero/hero.srt', 'disk' => 'public'],
            'json'     => ['url' => '/c/hero/hero.json'],
        ]
    );

    \Illuminate\Support\Facades\Storage::fake('public');

    [$tag, $capture] = makePairTag(['asset' => $asset]);
    $tag->index();

    $t = $capture->data['transcript'];
    expect($t['vtt_url'])->toBe('/c/hero/hero.vtt')
        ->and($t['srt_url'])->toBe('/c/hero/hero.srt')
        ->and($t['json_url'])->toBe('/c/hero/hero.json');
});

test('pair mode — transcript content is read from storage', function () {
    \Illuminate\Support\Facades\Storage::fake('public');
    \Illuminate\Support\Facades\Storage::disk('public')->put('conversions/hero/hero.vtt', 'WEBVTT');

    $asset = mockAsset(
        conversions: ['mp4_1080p' => ['status' => 'completed', 'url' => '/c/hero.mp4', 'type' => 'video/mp4', 'codec' => 'h264']],
        transcription: [
            'status'   => 'completed',
            'language' => 'en',
            'vtt'      => ['url' => '/c/hero/hero.vtt', 'path' => 'conversions/hero/hero.vtt', 'disk' => 'public'],
        ]
    );

    [$tag, $capture] = makePairTag(['asset' => $asset]);
    $tag->index();

    expect($capture->data['transcript']['vtt'])->toBe('WEBVTT');
});

test('pair mode — returns empty string when asset cannot be resolved', function () {
    [$tag] = makePairTag(['asset' => null]);
    expect($tag->index())->toBe('');
});

// ---------------------------------------------------------------------------
// hls param (Fix 1 — self-closing tag with hls=true)
// ---------------------------------------------------------------------------

test('self-closing tag with hls=true returns only HLS source when HLS conversion exists', function () {
    $asset = mockAsset([
        'mp4_1080p' => ['status' => 'completed', 'url' => '/c/hero.mp4', 'type' => 'video/mp4', 'codec' => 'h264'],
        'hls_adaptive' => ['status' => 'completed', 'url' => '/c/hero/hero_hls.m3u8', 'type' => 'hls'],
    ]);

    $tag = makeTag(['asset' => $asset, 'hls' => true]);
    $result = $tag->index();

    expect($result)
        ->toContain('<source src="/c/hero/hero_hls.m3u8" type="application/x-mpegURL">')
        ->not->toContain('hero.mp4');
});

test('self-closing tag with hls=true falls back to all sources when no HLS conversion', function () {
    $asset = mockAsset([
        'mp4_1080p' => ['status' => 'completed', 'url' => '/c/hero.mp4', 'type' => 'video/mp4', 'codec' => 'h264'],
        'webm_720p' => ['status' => 'completed', 'url' => '/c/hero.webm', 'type' => 'video/webm', 'codec' => 'vp9'],
    ]);

    $tag = makeTag(['asset' => $asset, 'hls' => true]);
    $result = $tag->index();

    expect($result)
        ->toContain('hero.mp4')
        ->toContain('hero.webm');
});

test('pair mode — hls=true returns only HLS source when HLS conversion exists', function () {
    $asset = mockAsset([
        'mp4_1080p' => ['status' => 'completed', 'url' => '/c/hero.mp4', 'type' => 'video/mp4', 'codec' => 'h264'],
        'hls_adaptive' => ['status' => 'completed', 'url' => '/c/hero/hero_hls.m3u8', 'type' => 'hls'],
    ]);

    [$tag, $capture] = makePairTag(['asset' => $asset, 'hls' => true]);
    $tag->index();

    $urls = array_column($capture->data['sources'], 'url');
    expect($urls)->toBe(['/c/hero/hero_hls.m3u8']);
    expect($capture->data['sources'][0]['type'])->toBe('application/x-mpegURL');
});

// ---------------------------------------------------------------------------
// attr param
// ---------------------------------------------------------------------------

test('attr param expands space-separated boolean attributes', function () {
    $asset = mockAsset([
        'mp4' => ['status' => 'completed', 'url' => '/c/hero.mp4', 'type' => 'video/mp4', 'codec' => 'h264'],
    ]);

    $tag = makeTag(['asset' => $asset, 'attr' => 'controls autoplay muted']);
    $result = $tag->index();

    expect($result)->toContain('<video controls autoplay muted>');
});

// ---------------------------------------------------------------------------
// track:kind and track:default params
// ---------------------------------------------------------------------------

test('track:kind and track:default params are not rendered as html attributes', function () {
    $asset = mockAsset(
        conversions: ['mp4' => ['status' => 'completed', 'url' => '/c/hero.mp4', 'type' => 'video/mp4', 'codec' => 'h264']],
    );

    $tag = makeTag(['asset' => $asset, 'track:kind' => 'captions', 'track:default' => true]);
    $result = $tag->index();

    expect($result)
        ->not->toContain('track:kind')
        ->not->toContain('track:default');
});

test('poster params are not rendered as html attributes', function () {
    $asset = mockAsset(
        conversions: [
            'mp4_1080p' => ['status' => 'completed', 'url' => '/c/hero.mp4', 'type' => 'video/mp4', 'codec' => 'h264'],
        ],
        poster: ['url' => '/c/hero/hero_poster.jpg', 'path' => 'conversions/hero/hero_poster.jpg', 'disk' => 'public']
    );

    $tag = makeTag([
        'asset' => $asset,
        'poster:width' => '800',
        'poster:height' => '600',
        'poster:quality' => '80',
        'autoplay' => true,
    ]);
    $result = $tag->index();

    // poster:* params should not appear in the video tag attributes
    expect($result)
        ->not->toContain('poster:width')
        ->not->toContain('poster:height')
        ->not->toContain('poster:quality')
        // But regular attributes should still be there
        ->toContain('autoplay');
});
