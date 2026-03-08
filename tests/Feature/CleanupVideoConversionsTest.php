<?php

use Eminos\StatamicVideoTools\Listeners\CleanupVideoConversions;
use Illuminate\Support\Facades\Storage;
use Mockery as m;
use Statamic\Events\AssetDeleting;

// ---------------------------------------------------------------------------
// Helper: create a mocked asset + AssetDeleting event.
// ---------------------------------------------------------------------------

function makeDeleteEvent(
    string $path = 'videos/hero.mp4',
    string $id = 'assets::videos/hero.mp4',
    string $mimeType = 'video/mp4',
    array $videoConversions = [],
    ?array $videoPoster = null,
    ?array $videoCpThumbnail = null
): AssetDeleting {
    $asset = m::mock(\Statamic\Assets\Asset::class);
    $asset->shouldReceive('path')->andReturn($path);
    $asset->shouldReceive('id')->andReturn($id);
    $asset->shouldReceive('mimeType')->andReturn($mimeType);
    $asset->shouldReceive('get')
        ->with('video_conversions')
        ->andReturn($videoConversions ?: null);
    $asset->shouldReceive('get')
        ->with('video_poster')
        ->andReturn($videoPoster);
    $asset->shouldReceive('get')
        ->with('video_cp_thumbnail')
        ->andReturn($videoCpThumbnail);

    return new AssetDeleting($asset);
}

function fireCleanupListener(AssetDeleting $event): void
{
    app(CleanupVideoConversions::class)->handle($event);
}

// ---------------------------------------------------------------------------
// Tests
// ---------------------------------------------------------------------------

test('skips non-video assets', function () {
    Storage::fake('public');

    config(['video-tools.storage_filesystem' => 'public']);

    // Create a directory that should NOT be deleted
    Storage::disk('public')->makeDirectory('conversions/document');
    Storage::disk('public')->put('conversions/document/document_mp4_1080p.mp4', 'test');

    fireCleanupListener(makeDeleteEvent(
        path: 'documents/document.pdf',
        mimeType: 'application/pdf',
        videoConversions: ['mp4_1080p' => ['status' => 'completed']]
    ));

    // Directory should still exist
    Storage::disk('public')->assertExists('conversions/document/document_mp4_1080p.mp4');
});

test('skips non-video mime type like image/jpeg', function () {
    Storage::fake('public');

    config(['video-tools.storage_filesystem' => 'public']);

    Storage::disk('public')->makeDirectory('conversions/photo');
    Storage::disk('public')->put('conversions/photo/photo_mp4_1080p.mp4', 'test');

    fireCleanupListener(makeDeleteEvent(
        path: 'images/photo.jpg',
        mimeType: 'image/jpeg',
        videoConversions: ['mp4_1080p' => ['status' => 'completed']]
    ));

    Storage::disk('public')->assertExists('conversions/photo/photo_mp4_1080p.mp4');
});

test('skips assets with no video tools data', function () {
    Storage::fake('public');

    config(['video-tools.storage_filesystem' => 'public']);

    // Create a directory that should NOT be deleted (different video)
    Storage::disk('public')->makeDirectory('conversions/other');
    Storage::disk('public')->put('conversions/other/other_mp4_1080p.mp4', 'test');

    fireCleanupListener(makeDeleteEvent(
        path: 'videos/hero.mp4',
        videoConversions: [],
        videoPoster: null,
        videoCpThumbnail: null
    ));

    // Other video's directory should still exist
    Storage::disk('public')->assertExists('conversions/other/other_mp4_1080p.mp4');
});

test('deletes conversions directory when video asset is deleted', function () {
    Storage::fake('public');

    config(['video-tools.storage_filesystem' => 'public']);

    // Create the conversions directory with various files
    Storage::disk('public')->makeDirectory('conversions/hero');
    Storage::disk('public')->makeDirectory('conversions/hero/hls');
    Storage::disk('public')->put('conversions/hero/hero_mp4_1080p.mp4', 'video content');
    Storage::disk('public')->put('conversions/hero/hero_webm_720p.webm', 'video content');
    Storage::disk('public')->put('conversions/hero/hero_poster.jpg', 'image content');
    Storage::disk('public')->put('conversions/hero/hero_cp_thumb.webp', 'image content');
    Storage::disk('public')->put('conversions/hero/hls/hero_hls_adaptive.m3u8', 'hls content');
    Storage::disk('public')->put('conversions/hero/hls/hero_hls_adaptive_0.ts', 'segment');

    fireCleanupListener(makeDeleteEvent(
        path: 'videos/hero.mp4',
        videoConversions: [
            'mp4_1080p' => ['status' => 'completed', 'path' => 'conversions/hero/hero_mp4_1080p.mp4'],
            'webm_720p' => ['status' => 'completed', 'path' => 'conversions/hero/hero_webm_720p.webm'],
        ],
        videoPoster: ['path' => 'conversions/hero/hero_poster.jpg'],
        videoCpThumbnail: ['path' => 'conversions/hero/hero_cp_thumb.webp']
    ));

    // The entire conversions directory should be deleted
    Storage::disk('public')->assertMissing('conversions/hero');
    Storage::disk('public')->assertMissing('conversions/hero/hero_mp4_1080p.mp4');
    Storage::disk('public')->assertMissing('conversions/hero/hls/hero_hls_adaptive.m3u8');
});

test('handles missing conversions directory gracefully', function () {
    Storage::fake('public');

    config(['video-tools.storage_filesystem' => 'public']);

    // Do NOT create the conversions directory

    // Should not throw an exception
    fireCleanupListener(makeDeleteEvent(
        path: 'videos/hero.mp4',
        videoConversions: [
            'mp4_1080p' => ['status' => 'completed', 'path' => 'conversions/hero/hero_mp4_1080p.mp4'],
        ]
    ));

    // Just verify it completes without error
    expect(true)->toBeTrue();
});

test('cleans up when only poster exists', function () {
    Storage::fake('public');

    config(['video-tools.storage_filesystem' => 'public']);

    Storage::disk('public')->makeDirectory('conversions/hero');
    Storage::disk('public')->put('conversions/hero/hero_poster.jpg', 'image content');

    fireCleanupListener(makeDeleteEvent(
        path: 'videos/hero.mp4',
        videoConversions: [],
        videoPoster: ['path' => 'conversions/hero/hero_poster.jpg']
    ));

    Storage::disk('public')->assertMissing('conversions/hero');
});

test('cleans up when only cp thumbnail exists', function () {
    Storage::fake('public');

    config(['video-tools.storage_filesystem' => 'public']);

    Storage::disk('public')->makeDirectory('conversions/hero');
    Storage::disk('public')->put('conversions/hero/hero_cp_thumb.webp', 'image content');

    fireCleanupListener(makeDeleteEvent(
        path: 'videos/hero.mp4',
        videoConversions: [],
        videoPoster: null,
        videoCpThumbnail: ['path' => 'conversions/hero/hero_cp_thumb.webp']
    ));

    Storage::disk('public')->assertMissing('conversions/hero');
});

test('does not affect other video conversions directories', function () {
    Storage::fake('public');

    config(['video-tools.storage_filesystem' => 'public']);

    // Create conversions for two different videos
    Storage::disk('public')->makeDirectory('conversions/hero');
    Storage::disk('public')->makeDirectory('conversions/intro');
    Storage::disk('public')->put('conversions/hero/hero_mp4_1080p.mp4', 'video content');
    Storage::disk('public')->put('conversions/intro/intro_mp4_1080p.mp4', 'video content');

    // Delete only 'hero'
    fireCleanupListener(makeDeleteEvent(
        path: 'videos/hero.mp4',
        videoConversions: ['mp4_1080p' => ['status' => 'completed']]
    ));

    // 'hero' should be deleted, 'intro' should remain
    Storage::disk('public')->assertMissing('conversions/hero');
    Storage::disk('public')->assertExists('conversions/intro/intro_mp4_1080p.mp4');
});

test('no exception escapes the listener', function () {
    // Force an error by using a disk that doesn't exist
    config(['video-tools.storage_filesystem' => 'nonexistent_disk_that_will_throw']);

    $event = makeDeleteEvent(
        path: 'videos/hero.mp4',
        videoConversions: ['mp4_1080p' => ['status' => 'completed']]
    );

    // Should not throw — the listener catches all exceptions
    fireCleanupListener($event);

    expect(true)->toBeTrue();
});
