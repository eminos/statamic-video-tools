<?php

use Eminos\StatamicVideoTools\Jobs\ConvertVideoJob;
use Eminos\StatamicVideoTools\Jobs\GenerateAnimatedThumbnailJob;
use Eminos\StatamicVideoTools\Jobs\GeneratePosterJob;
use Eminos\StatamicVideoTools\Listeners\ListenForVideoUploads;
use Illuminate\Support\Facades\Queue;
use Mockery as m;
use Statamic\Events\AssetUploaded;

// ---------------------------------------------------------------------------
// Helper: create a mocked asset + AssetUploaded event.
// ---------------------------------------------------------------------------

function makeUploadEvent(string $container = 'assets', string $mime = 'video/mp4', string $path = 'videos/hero.mp4', string $id = 'assets::videos/hero.mp4'): AssetUploaded
{
    $asset = m::mock(\Statamic\Assets\Asset::class);
    $asset->shouldReceive('containerHandle')->andReturn($container);
    $asset->shouldReceive('mimeType')->andReturn($mime);
    $asset->shouldReceive('path')->andReturn($path);
    $asset->shouldReceive('id')->andReturn($id);

    return new AssetUploaded($asset, 'hero.mp4');
}

function fireListener(AssetUploaded $event): void
{
    app(ListenForVideoUploads::class)->handle($event);
}

// ---------------------------------------------------------------------------
// Tests
// ---------------------------------------------------------------------------

test('skips when no containers are configured', function () {
    Queue::fake();

    config(['video-tools.containers' => []]);

    fireListener(makeUploadEvent());

    Queue::assertNothingPushed();
});

test('skips when the asset container is not in the containers map', function () {
    Queue::fake();

    config([
        'video-tools.containers' => [
            'hero_videos' => ['presets' => ['mp4_1080p']],
        ],
        'video-tools.presets' => [
            ['name' => 'mp4_1080p', 'extension' => 'mp4', 'options' => '-c:v libx264'],
        ],
    ]);

    // Asset is in 'assets', not 'hero_videos'.
    fireListener(makeUploadEvent(container: 'assets'));

    Queue::assertNothingPushed();
});

test('skips non-video assets', function () {
    Queue::fake();

    config([
        'video-tools.containers' => [
            'assets' => ['presets' => ['mp4_1080p']],
        ],
        'video-tools.presets' => [
            ['name' => 'mp4_1080p', 'extension' => 'mp4', 'options' => '-c:v libx264'],
        ],
    ]);

    fireListener(makeUploadEvent(mime: 'image/jpeg'));

    Queue::assertNothingPushed();
});

test('skips when container has no presets configured', function () {
    Queue::fake();

    config([
        'video-tools.containers' => [
            'assets' => ['presets' => []],
        ],
        'video-tools.presets' => [
            ['name' => 'mp4_1080p', 'extension' => 'mp4', 'options' => '-c:v libx264'],
        ],
    ]);

    fireListener(makeUploadEvent());

    Queue::assertNothingPushed();
});

test('dispatches a job for each configured preset in the container', function () {
    Queue::fake();

    config([
        'video-tools.containers' => [
            'assets' => ['presets' => ['mp4_1080p', 'webm_720p']],
        ],
        'video-tools.presets' => [
            ['name' => 'mp4_1080p', 'extension' => 'mp4', 'options' => '-c:v libx264'],
            ['name' => 'webm_720p', 'extension' => 'webm', 'options' => '-c:v libvpx-vp9'],
        ],
    ]);

    fireListener(makeUploadEvent());

    Queue::assertPushed(ConvertVideoJob::class, 2);
});

test('dispatches only the presets listed for the matching container', function () {
    Queue::fake();

    config([
        'video-tools.containers' => [
            'assets' => ['presets' => ['mp4_1080p']],
            'hero_videos' => ['presets' => ['mp4_1080p', 'webm_720p']],
        ],
        'video-tools.presets' => [
            ['name' => 'mp4_1080p', 'extension' => 'mp4', 'options' => '-c:v libx264'],
            ['name' => 'webm_720p', 'extension' => 'webm', 'options' => '-c:v libvpx-vp9'],
        ],
    ]);

    // Upload to 'assets' — only mp4_1080p should be dispatched.
    fireListener(makeUploadEvent(container: 'assets'));

    Queue::assertPushed(ConvertVideoJob::class, 1);
});

test('skips and logs error when a preset name is not found in the presets list', function () {
    Queue::fake();

    config([
        'video-tools.containers' => [
            'assets' => ['presets' => ['nonexistent_preset', 'mp4_1080p']],
        ],
        'video-tools.presets' => [
            ['name' => 'mp4_1080p', 'extension' => 'mp4', 'options' => '-c:v libx264'],
        ],
    ]);

    // Only mp4_1080p should be dispatched; nonexistent_preset is logged and skipped.
    fireListener(makeUploadEvent());

    Queue::assertPushed(ConvertVideoJob::class, 1);
});

test('dispatches hls presets correctly', function () {
    Queue::fake();

    config([
        'video-tools.containers' => [
            'assets' => ['presets' => ['hls_adaptive']],
        ],
        'video-tools.presets' => [
            [
                'name' => 'hls_adaptive',
                'type' => 'hls',
                'segment_duration' => 6,
                'streams' => [
                    ['width' => 1280, 'height' => 720, 'bitrate' => 1500, 'audio_bitrate' => 128],
                ],
            ],
        ],
    ]);

    fireListener(makeUploadEvent());

    Queue::assertPushed(ConvertVideoJob::class, 1);
});

test('skips hls preset with no streams defined', function () {
    Queue::fake();

    config([
        'video-tools.containers' => [
            'assets' => ['presets' => ['hls_bad']],
        ],
        'video-tools.presets' => [
            ['name' => 'hls_bad', 'type' => 'hls', 'streams' => []],
        ],
        // Disable poster to test that only the ConvertVideoJob is skipped
        'video-tools.poster' => ['enabled' => false],
    ]);

    fireListener(makeUploadEvent());

    Queue::assertNothingPushed();
});

test('dispatches poster job when poster is enabled', function () {
    Queue::fake();

    config([
        'video-tools.containers' => [
            'assets' => ['presets' => ['mp4_1080p']],
        ],
        'video-tools.presets' => [
            ['name' => 'mp4_1080p', 'extension' => 'mp4', 'options' => '-c:v libx264'],
        ],
        'video-tools.poster' => [
            'enabled' => true,
            'at' => 1,
        ],
    ]);

    fireListener(makeUploadEvent());

    Queue::assertPushed(ConvertVideoJob::class, 1);
    Queue::assertPushed(GeneratePosterJob::class, 1);
});

test('does not dispatch poster job when poster is disabled', function () {
    Queue::fake();

    config([
        'video-tools.containers' => [
            'assets' => ['presets' => ['mp4_1080p']],
        ],
        'video-tools.presets' => [
            ['name' => 'mp4_1080p', 'extension' => 'mp4', 'options' => '-c:v libx264'],
        ],
        'video-tools.poster' => [
            'enabled' => false,
        ],
    ]);

    fireListener(makeUploadEvent());

    Queue::assertPushed(ConvertVideoJob::class, 1);
    Queue::assertNotPushed(GeneratePosterJob::class);
});

test('dispatches animated thumbnail job when cp_thumbnail.animated is true', function () {
    Queue::fake();

    config([
        'video-tools.containers' => [
            'assets' => ['presets' => ['mp4_1080p']],
        ],
        'video-tools.presets' => [
            ['name' => 'mp4_1080p', 'extension' => 'mp4', 'options' => '-c:v libx264'],
        ],
        'video-tools.poster' => [
            'enabled' => true,
            'at' => 1,
        ],
        'video-tools.cp_thumbnail' => [
            'enabled' => true,
            'animated' => true,
        ],
    ]);

    fireListener(makeUploadEvent());

    Queue::assertPushed(ConvertVideoJob::class, 1);
    Queue::assertPushed(GeneratePosterJob::class, 1);
    Queue::assertPushed(GenerateAnimatedThumbnailJob::class, 1);
});

test('does not dispatch animated thumbnail job when cp_thumbnail.animated is false', function () {
    Queue::fake();

    config([
        'video-tools.containers' => [
            'assets' => ['presets' => ['mp4_1080p']],
        ],
        'video-tools.presets' => [
            ['name' => 'mp4_1080p', 'extension' => 'mp4', 'options' => '-c:v libx264'],
        ],
        'video-tools.poster' => [
            'enabled' => true,
            'at' => 1,
        ],
        'video-tools.cp_thumbnail' => [
            'enabled' => true,
            'animated' => false,
        ],
    ]);

    fireListener(makeUploadEvent());

    Queue::assertPushed(ConvertVideoJob::class, 1);
    Queue::assertPushed(GeneratePosterJob::class, 1);
    Queue::assertNotPushed(GenerateAnimatedThumbnailJob::class);
});

test('does not dispatch animated thumbnail job when cp_thumbnail is disabled', function () {
    Queue::fake();

    config([
        'video-tools.containers' => [
            'assets' => ['presets' => ['mp4_1080p']],
        ],
        'video-tools.presets' => [
            ['name' => 'mp4_1080p', 'extension' => 'mp4', 'options' => '-c:v libx264'],
        ],
        'video-tools.poster' => [
            'enabled' => true,
            'at' => 1,
        ],
        'video-tools.cp_thumbnail' => [
            'enabled' => false,
            'animated' => true,  // Even if animated is true, should not dispatch if enabled is false
        ],
    ]);

    fireListener(makeUploadEvent());

    Queue::assertPushed(ConvertVideoJob::class, 1);
    Queue::assertPushed(GeneratePosterJob::class, 1);
    Queue::assertNotPushed(GenerateAnimatedThumbnailJob::class);
});

// ---------------------------------------------------------------------------
// Per-container transcription override tests
// ---------------------------------------------------------------------------

test('dispatches transcription job when global transcription is enabled and container has no override', function () {
    Queue::fake();

    config([
        'video-tools.containers' => [
            'assets' => ['presets' => ['mp4_1080p']],
        ],
        'video-tools.presets' => [
            ['name' => 'mp4_1080p', 'extension' => 'mp4', 'options' => '-c:v libx264'],
        ],
        'video-tools.transcription' => ['enabled' => true],
        'video-tools.poster' => ['enabled' => false],
    ]);

    fireListener(makeUploadEvent());

    Queue::assertPushed(\Eminos\StatamicVideoTools\Jobs\GenerateTranscriptionJob::class, 1);
});

test('does not dispatch transcription job when global transcription is disabled and container has no override', function () {
    Queue::fake();

    config([
        'video-tools.containers' => [
            'assets' => ['presets' => ['mp4_1080p']],
        ],
        'video-tools.presets' => [
            ['name' => 'mp4_1080p', 'extension' => 'mp4', 'options' => '-c:v libx264'],
        ],
        'video-tools.transcription' => ['enabled' => false],
        'video-tools.poster' => ['enabled' => false],
    ]);

    fireListener(makeUploadEvent());

    Queue::assertNotPushed(\Eminos\StatamicVideoTools\Jobs\GenerateTranscriptionJob::class);
});

test('container transcription=true overrides global transcription disabled', function () {
    Queue::fake();

    config([
        'video-tools.containers' => [
            'talks' => ['presets' => ['mp4_1080p'], 'transcription' => true],
        ],
        'video-tools.presets' => [
            ['name' => 'mp4_1080p', 'extension' => 'mp4', 'options' => '-c:v libx264'],
        ],
        'video-tools.transcription' => ['enabled' => false],
        'video-tools.poster' => ['enabled' => false],
    ]);

    fireListener(makeUploadEvent(container: 'talks'));

    Queue::assertPushed(\Eminos\StatamicVideoTools\Jobs\GenerateTranscriptionJob::class, 1);
});

test('container transcription=false overrides global transcription enabled', function () {
    Queue::fake();

    config([
        'video-tools.containers' => [
            'hero_videos' => ['presets' => ['mp4_1080p'], 'transcription' => false],
        ],
        'video-tools.presets' => [
            ['name' => 'mp4_1080p', 'extension' => 'mp4', 'options' => '-c:v libx264'],
        ],
        'video-tools.transcription' => ['enabled' => true],
        'video-tools.poster' => ['enabled' => false],
    ]);

    fireListener(makeUploadEvent(container: 'hero_videos'));

    Queue::assertNotPushed(\Eminos\StatamicVideoTools\Jobs\GenerateTranscriptionJob::class);
});
