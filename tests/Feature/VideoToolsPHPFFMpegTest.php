<?php

use Eminos\StatamicVideoTools\FFMpeg\VideoToolsPHPFFMpeg;
use FFMpeg\FFMpeg;
use Mockery as m;
use ProtoneMedia\LaravelFFMpeg\Drivers\PHPFFMpeg;

afterEach(function () {
    m::close();
});

test('VideoToolsPHPFFMpeg extends PHPFFMpeg', function () {
    expect(is_subclass_of(VideoToolsPHPFFMpeg::class, PHPFFMpeg::class))->toBeTrue();
});

test('can be instantiated with FFMpeg instance', function () {
    $ffmpeg = m::mock(FFMpeg::class);

    $instance = new VideoToolsPHPFFMpeg($ffmpeg);

    expect($instance)->toBeInstanceOf(VideoToolsPHPFFMpeg::class);
    expect($instance)->toBeInstanceOf(PHPFFMpeg::class);
});

test('fresh() returns a new VideoToolsPHPFFMpeg instance', function () {
    $ffmpeg = m::mock(FFMpeg::class);

    $instance = new VideoToolsPHPFFMpeg($ffmpeg);
    $fresh = $instance->fresh();

    expect($fresh)->toBeInstanceOf(VideoToolsPHPFFMpeg::class);
    expect($fresh)->not->toBe($instance);
});
