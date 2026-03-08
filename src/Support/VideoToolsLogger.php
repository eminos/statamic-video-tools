<?php

namespace Eminos\StatamicVideoTools\Support;

use Illuminate\Support\Facades\Log;

trait VideoToolsLogger
{
    /**
     * Log an info message if detailed logging is enabled.
     */
    protected function logInfo(string $message, array $context = []): void
    {
        if (config('video-tools.enable_detailed_logging', env('APP_ENV') !== 'production')) {
            Log::info($message, $context);
        }
    }

    /**
     * Log a debug message if detailed logging is enabled.
     */
    protected function logDebug(string $message, array $context = []): void
    {
        if (config('video-tools.enable_detailed_logging', env('APP_ENV') !== 'production')) {
            Log::debug($message, $context);
        }
    }

    /**
     * Log an error message. Error logs are always enabled.
     */
    protected function logError(string $message, array $context = []): void
    {
        Log::error($message, $context);
    }
}
