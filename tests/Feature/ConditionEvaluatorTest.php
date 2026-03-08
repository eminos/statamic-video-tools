<?php

use Eminos\StatamicVideoTools\Conditions\ConditionEvaluator;
use FFMpeg\FFProbe;
use FFMpeg\FFProbe\DataMapping\Format;
use FFMpeg\FFProbe\DataMapping\Stream;
use FFMpeg\FFProbe\DataMapping\StreamCollection;
use Mockery as m;
use Statamic\Assets\Asset;

// ---------------------------------------------------------------------------
// Helpers
// ---------------------------------------------------------------------------

function makeEvaluator(array $videoProps = [], array $audioProps = [], array $formatProps = []): ConditionEvaluator
{
    $disk = m::mock('disk');
    $disk->shouldReceive('path')->andReturn('/fake/video.mp4');

    $asset = m::mock(Asset::class);
    $asset->shouldReceive('disk')->andReturn($disk);
    $asset->shouldReceive('path')->andReturn('videos/test.mp4');
    $asset->shouldReceive('id')->andReturn('assets::videos/test.mp4');
    $asset->shouldReceive('size')->andReturn($videoProps['size'] ?? 10_000_000);

    $videoStream = m::mock(Stream::class);
    foreach ($videoProps as $key => $value) {
        $videoStream->shouldReceive('get')->with($key)->andReturn($value);
    }
    // Default fallback for any unset property
    $videoStream->shouldReceive('get')->andReturn(null);

    $audioStream = m::mock(Stream::class);
    $audioStream->shouldReceive('get')->andReturn(null);

    $streams = m::mock(StreamCollection::class);
    $streams->shouldReceive('videos->first')->andReturn($videoStream);
    $streams->shouldReceive('audios->first')->andReturn($audioStream);

    $format = m::mock(Format::class);
    foreach ($formatProps as $key => $value) {
        $format->shouldReceive('get')->with($key)->andReturn($value);
    }
    $format->shouldReceive('get')->andReturn(null);

    $ffprobe = m::mock(FFProbe::class);
    // streams() called at most once (caching). format() only called for 'duration' property.
    // The dedicated caching test verifies the exact call count.
    $ffprobe->shouldReceive('streams')->atMost()->once()->andReturn($streams);
    $ffprobe->shouldReceive('format')->atMost()->once()->andReturn($format);

    return new ConditionEvaluator($asset, $ffprobe);
}

// ---------------------------------------------------------------------------
// FFProbe caching — called only once regardless of how many conditions are evaluated
// ---------------------------------------------------------------------------

test('ffprobe streams and format are called only once for multiple conditions', function () {
    $disk = m::mock('disk');
    $disk->shouldReceive('path')->andReturn('/fake/video.mp4');

    $asset = m::mock(Asset::class);
    $asset->shouldReceive('disk')->andReturn($disk);
    $asset->shouldReceive('path')->andReturn('videos/test.mp4');
    $asset->shouldReceive('id')->andReturn('assets::videos/test.mp4');
    $asset->shouldReceive('size')->andReturn(5_000_000);

    $videoStream = m::mock(Stream::class);
    $videoStream->shouldReceive('get')->with('height')->andReturn(1080);
    $videoStream->shouldReceive('get')->with('width')->andReturn(1920);
    $videoStream->shouldReceive('get')->andReturn(null);

    $streams = m::mock(StreamCollection::class);
    $streams->shouldReceive('videos->first')->andReturn($videoStream);
    $streams->shouldReceive('audios->first')->andReturn(m::mock(Stream::class)->shouldReceive('get')->andReturn(null)->getMock());

    $format = m::mock(Format::class);
    $format->shouldReceive('get')->andReturn(null);

    $ffprobe = m::mock(FFProbe::class);
    $ffprobe->shouldReceive('streams')->once()->andReturn($streams); // must be exactly once regardless of how many conditions are evaluated
    $ffprobe->shouldReceive('format')->atMost()->once()->andReturn($format);

    $evaluator = new ConditionEvaluator($asset, $ffprobe);
    $evaluator->evaluate('height >= 1080');
    $evaluator->evaluate('width > 1280');
    $evaluator->evaluate('height < 2160');

    // Mockery verifies ->once() on teardown
    expect(true)->toBeTrue();
});

// ---------------------------------------------------------------------------
// Property: height / width
// ---------------------------------------------------------------------------

test('height >= passes when source equals the threshold', function () {
    $result = makeEvaluator(['height' => 1080])->evaluate('height >= 1080');
    expect($result['passed'])->toBeTrue();
});

test('height >= fails when source is below threshold', function () {
    $result = makeEvaluator(['height' => 720])->evaluate('height >= 1080');
    expect($result['passed'])->toBeFalse();
});

test('width > passes when source is wider', function () {
    $result = makeEvaluator(['width' => 1920])->evaluate('width > 1280');
    expect($result['passed'])->toBeTrue();
});

// ---------------------------------------------------------------------------
// Property: duration (must read from format, not video stream)
// ---------------------------------------------------------------------------

test('duration condition reads from format object', function () {
    $result = makeEvaluator(
        videoProps: [],
        formatProps: ['duration' => '120.5']
    )->evaluate('duration > 60');

    expect($result['passed'])->toBeTrue();
});

test('duration condition fails when video is shorter', function () {
    $result = makeEvaluator(
        videoProps: [],
        formatProps: ['duration' => '45.0']
    )->evaluate('duration > 60');

    expect($result['passed'])->toBeFalse();
});

// ---------------------------------------------------------------------------
// Property: has_alpha
// ---------------------------------------------------------------------------

test('has_alpha = true passes for yuva420p pixel format', function () {
    $result = makeEvaluator(['pix_fmt' => 'yuva420p'])->evaluate('has_alpha = true');
    expect($result['passed'])->toBeTrue();
});

test('has_alpha = false passes for yuv420p pixel format', function () {
    $result = makeEvaluator(['pix_fmt' => 'yuv420p'])->evaluate('has_alpha = false');
    expect($result['passed'])->toBeTrue();
});

test('has_alpha = true fails for opaque pixel format', function () {
    $result = makeEvaluator(['pix_fmt' => 'yuv420p'])->evaluate('has_alpha = true');
    expect($result['passed'])->toBeFalse();
});

// ---------------------------------------------------------------------------
// Property: codec
// ---------------------------------------------------------------------------

test('codec != hevc passes when codec is h264', function () {
    $result = makeEvaluator(['codec_name' => 'h264'])->evaluate('codec != hevc');
    // Note: codec reads codec_name from stream
    expect($result['passed'])->toBeTrue();
});

// ---------------------------------------------------------------------------
// Property: size
// ---------------------------------------------------------------------------

test('size > passes when file is larger than threshold', function () {
    $disk = m::mock('disk');
    $disk->shouldReceive('path')->andReturn('/fake/video.mp4');

    $asset = m::mock(Asset::class);
    $asset->shouldReceive('disk')->andReturn($disk);
    $asset->shouldReceive('path')->andReturn('videos/test.mp4');
    $asset->shouldReceive('id')->andReturn('assets::videos/test.mp4');
    $asset->shouldReceive('size')->andReturn(20_000_000); // 20MB

    $streams = m::mock(StreamCollection::class);
    $streams->shouldReceive('videos->first')->andReturn(m::mock(Stream::class)->shouldReceive('get')->andReturn(null)->getMock());
    $streams->shouldReceive('audios->first')->andReturn(m::mock(Stream::class)->shouldReceive('get')->andReturn(null)->getMock());

    $format = m::mock(Format::class);
    $format->shouldReceive('get')->andReturn(null);

    $ffprobe = m::mock(FFProbe::class);
    $ffprobe->shouldReceive('streams')->once()->andReturn($streams);
    $ffprobe->shouldReceive('format')->atMost()->once()->andReturn($format);

    $result = (new ConditionEvaluator($asset, $ffprobe))->evaluate('size > 10485760');
    expect($result['passed'])->toBeTrue();
});

// ---------------------------------------------------------------------------
// Operators
// ---------------------------------------------------------------------------

test('equals operator passes when values match', function () {
    $result = makeEvaluator(['height' => 720])->evaluate('height = 720');
    expect($result['passed'])->toBeTrue();
});

test('not-equals operator passes when values differ', function () {
    $result = makeEvaluator(['height' => 1080])->evaluate('height != 720');
    expect($result['passed'])->toBeTrue();
});

test('less-than-or-equal operator passes at boundary', function () {
    $result = makeEvaluator(['height' => 720])->evaluate('height <= 720');
    expect($result['passed'])->toBeTrue();
});

test('less-than operator passes when below threshold', function () {
    $result = makeEvaluator(['height' => 480])->evaluate('height < 720');
    expect($result['passed'])->toBeTrue();
});

test('in operator passes when value is in array', function () {
    $result = makeEvaluator(['codec_name' => 'h264'])->evaluate('codec in ["h264","hevc"]');
    expect($result['passed'])->toBeTrue();
});

test('in operator fails when value is not in array', function () {
    $result = makeEvaluator(['codec_name' => 'vp9'])->evaluate('codec in ["h264","hevc"]');
    expect($result['passed'])->toBeFalse();
});

// ---------------------------------------------------------------------------
// Edge cases
// ---------------------------------------------------------------------------

test('invalid condition format returns passed=false gracefully', function () {
    $result = makeEvaluator()->evaluate('this is not a condition');
    expect($result['passed'])->toBeFalse();
    expect($result['asset_value'])->toBeNull();
});

test('unknown property returns passed=false gracefully', function () {
    $result = makeEvaluator()->evaluate('nonexistent_property > 100');
    expect($result['passed'])->toBeFalse();
});
