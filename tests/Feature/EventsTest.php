<?php

use Eminos\StatamicVideoTools\Events\VideoAssetProcessed;
use Eminos\StatamicVideoTools\Events\VideoConversionCompleted;
use Eminos\StatamicVideoTools\Support\FiresVideoAssetProcessed;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Mockery as m;

// ---------------------------------------------------------------------------
// Helpers
// ---------------------------------------------------------------------------

function makeEventTestAsset(string $id = 'assets::videos/hero.mp4', array $meta = []): \Statamic\Assets\Asset
{
    $asset = m::mock(\Statamic\Assets\Asset::class);
    $asset->shouldReceive('id')->andReturn($id);
    $asset->shouldReceive('exists')->andReturn(true);
    $asset->shouldReceive('containerHandle')->andReturn('assets');
    $asset->shouldReceive('get')->andReturnUsing(fn ($key) => $meta[$key] ?? null);

    return $asset;
}

function makeCheckJob(string $assetId): object
{
    return new class($assetId)
    {
        use FiresVideoAssetProcessed;

        public function __construct(public string $assetId) {}

        public function run(): void
        {
            $this->checkAndFireIfComplete($this->assetId);
        }
    };
}

// ---------------------------------------------------------------------------
// VideoConversionCompleted
// ---------------------------------------------------------------------------

test('VideoConversionCompleted has correct properties', function () {
    $asset = makeEventTestAsset();
    $data = ['status' => 'completed', 'url' => 'https://example.com/video.webm'];

    $event = new VideoConversionCompleted($asset, 'av1_1080p', $data);

    expect($event->asset)->toBe($asset)
        ->and($event->presetName)->toBe('av1_1080p')
        ->and($event->conversionData)->toBe($data);
});

// ---------------------------------------------------------------------------
// VideoAssetProcessed
// ---------------------------------------------------------------------------

test('VideoAssetProcessed has correct asset property', function () {
    $asset = makeEventTestAsset();
    $event = new VideoAssetProcessed($asset);

    expect($event->asset)->toBe($asset);
});

// ---------------------------------------------------------------------------
// FiresVideoAssetProcessed — metadata-check approach
// ---------------------------------------------------------------------------

test('VideoAssetProcessed fires when all presets and poster are terminal', function () {
    Event::fake([VideoAssetProcessed::class]);
    Cache::flush();

    $assetId = 'assets::videos/all-done.mp4';

    config([
        'video-tools.containers' => [
            'assets' => ['presets' => ['mp4_1080p']],
        ],
        'video-tools.poster' => ['enabled' => true],
        'video-tools.transcription' => ['enabled' => false],
    ]);

    $asset = makeEventTestAsset($assetId, [
        'video_conversions' => ['mp4_1080p' => ['status' => 'completed']],
        'video_poster'      => ['path' => 'conversions/hero/hero_poster.jpg'],
    ]);

    \Statamic\Facades\Asset::shouldReceive('find')->with($assetId)->andReturn($asset);

    makeCheckJob($assetId)->run();

    Event::assertDispatched(VideoAssetProcessed::class);
});

test('VideoAssetProcessed does not fire when a preset is still pending', function () {
    Event::fake([VideoAssetProcessed::class]);
    Cache::flush();

    $assetId = 'assets::videos/still-pending.mp4';

    config([
        'video-tools.containers' => [
            'assets' => ['presets' => ['mp4_1080p', 'av1_1080p']],
        ],
        'video-tools.poster' => ['enabled' => true],
        'video-tools.transcription' => ['enabled' => false],
    ]);

    // av1_1080p has no status yet — still in queue
    $asset = makeEventTestAsset($assetId, [
        'video_conversions' => ['mp4_1080p' => ['status' => 'completed']],
        'video_poster'      => ['path' => 'conversions/hero/hero_poster.jpg'],
    ]);

    \Statamic\Facades\Asset::shouldReceive('find')->with($assetId)->andReturn($asset);

    makeCheckJob($assetId)->run();

    Event::assertNotDispatched(VideoAssetProcessed::class);
});

test('VideoAssetProcessed does not fire when poster is not yet set', function () {
    Event::fake([VideoAssetProcessed::class]);
    Cache::flush();

    $assetId = 'assets::videos/no-poster.mp4';

    config([
        'video-tools.containers' => [
            'assets' => ['presets' => ['mp4_1080p']],
        ],
        'video-tools.poster' => ['enabled' => true],
        'video-tools.transcription' => ['enabled' => false],
    ]);

    $asset = makeEventTestAsset($assetId, [
        'video_conversions' => ['mp4_1080p' => ['status' => 'completed']],
        'video_poster'      => null,
    ]);

    \Statamic\Facades\Asset::shouldReceive('find')->with($assetId)->andReturn($asset);

    makeCheckJob($assetId)->run();

    Event::assertNotDispatched(VideoAssetProcessed::class);
});

test('VideoAssetProcessed fires when poster failed (non-null status written)', function () {
    Event::fake([VideoAssetProcessed::class]);
    Cache::flush();

    $assetId = 'assets::videos/poster-failed.mp4';

    config([
        'video-tools.containers' => [
            'assets' => ['presets' => ['mp4_1080p']],
        ],
        'video-tools.poster' => ['enabled' => true],
        'video-tools.transcription' => ['enabled' => false],
    ]);

    $asset = makeEventTestAsset($assetId, [
        'video_conversions' => ['mp4_1080p' => ['status' => 'completed']],
        'video_poster'      => ['status' => 'failed', 'error' => 'FFmpeg error'],
    ]);

    \Statamic\Facades\Asset::shouldReceive('find')->with($assetId)->andReturn($asset);

    makeCheckJob($assetId)->run();

    Event::assertDispatched(VideoAssetProcessed::class);
});

test('VideoAssetProcessed waits for transcription when enabled', function () {
    Event::fake([VideoAssetProcessed::class]);
    Cache::flush();

    $assetId = 'assets::videos/transcribing.mp4';

    config([
        'video-tools.containers' => [
            'assets' => ['presets' => ['mp4_1080p']],
        ],
        'video-tools.poster' => ['enabled' => true],
        'video-tools.transcription' => ['enabled' => true],
    ]);

    $asset = makeEventTestAsset($assetId, [
        'video_conversions'  => ['mp4_1080p' => ['status' => 'completed']],
        'video_poster'       => ['path' => 'conversions/hero/hero_poster.jpg'],
        'video_transcription' => ['status' => 'processing'],
    ]);

    \Statamic\Facades\Asset::shouldReceive('find')->with($assetId)->andReturn($asset);

    makeCheckJob($assetId)->run();

    Event::assertNotDispatched(VideoAssetProcessed::class);
});

test('VideoAssetProcessed fires only once even when checked multiple times', function () {
    Event::fake([VideoAssetProcessed::class]);
    Cache::flush();

    $assetId = 'assets::videos/once.mp4';

    config([
        'video-tools.containers' => [
            'assets' => ['presets' => ['mp4_1080p']],
        ],
        'video-tools.poster' => ['enabled' => false],
        'video-tools.transcription' => ['enabled' => false],
    ]);

    $asset = makeEventTestAsset($assetId, [
        'video_conversions' => ['mp4_1080p' => ['status' => 'completed']],
    ]);

    \Statamic\Facades\Asset::shouldReceive('find')->with($assetId)->andReturn($asset);

    makeCheckJob($assetId)->run();
    makeCheckJob($assetId)->run();
    makeCheckJob($assetId)->run();

    Event::assertDispatched(VideoAssetProcessed::class, 1);
});

test('VideoAssetProcessed does not fire when asset is deleted', function () {
    Event::fake([VideoAssetProcessed::class]);
    Cache::flush();

    $assetId = 'assets::videos/deleted.mp4';

    config([
        'video-tools.containers' => ['assets' => ['presets' => ['mp4_1080p']]],
        'video-tools.poster' => ['enabled' => false],
        'video-tools.transcription' => ['enabled' => false],
    ]);

    \Statamic\Facades\Asset::shouldReceive('find')->with($assetId)->andReturn(null);

    makeCheckJob($assetId)->run();

    Event::assertNotDispatched(VideoAssetProcessed::class);
});

// ---------------------------------------------------------------------------
// ListenForVideoUploads — clears fired flag on new upload
// ---------------------------------------------------------------------------

test('listener clears stale fired flag on new upload of same asset', function () {
    \Illuminate\Support\Facades\Queue::fake();
    Cache::flush();

    $assetId = 'assets::videos/hero.mp4';

    // Simulate a stale fired flag from a previous upload
    Cache::put("video_tools_fired_{$assetId}", true, now()->addMinutes(10));

    config([
        'video-tools.containers' => [
            'assets' => ['presets' => ['mp4_1080p']],
        ],
        'video-tools.presets' => [
            ['name' => 'mp4_1080p', 'extension' => 'mp4', 'options' => '-c:v libx264'],
        ],
        'video-tools.poster' => ['enabled' => true],
        'video-tools.cp_thumbnail' => ['enabled' => false],
        'video-tools.transcription' => ['enabled' => false],
    ]);

    $asset = m::mock(\Statamic\Assets\Asset::class);
    $asset->shouldReceive('containerHandle')->andReturn('assets');
    $asset->shouldReceive('mimeType')->andReturn('video/mp4');
    $asset->shouldReceive('path')->andReturn('videos/hero.mp4');
    $asset->shouldReceive('id')->andReturn($assetId);

    $event = new \Statamic\Events\AssetUploaded($asset, 'hero.mp4');
    app(\Eminos\StatamicVideoTools\Listeners\ListenForVideoUploads::class)->handle($event);

    expect(Cache::has("video_tools_fired_{$assetId}"))->toBeFalse();
});
