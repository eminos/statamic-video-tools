<?php

namespace Eminos\StatamicVideoTools\Tests;

use Eminos\StatamicVideoTools\VideoToolsServiceProvider;
use Statamic\Testing\AddonTestCase;

abstract class TestCase extends AddonTestCase
{
    protected string $addonServiceProvider = VideoToolsServiceProvider::class;

    protected function resolveApplicationConfiguration($app)
    {
        parent::resolveApplicationConfiguration($app);

        $app['config']->set('app.key', 'base64:'.base64_encode(random_bytes(32)));
        $app['config']->set('video-tools.ffmpeg_path', '/usr/bin/ffmpeg');
    }
}
