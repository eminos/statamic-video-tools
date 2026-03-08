<?php

namespace Eminos\StatamicVideoTools\Support;

trait NormalizesDiskUrls
{
    /**
     * Get the URL for a disk path, normalized to match the APP_URL scheme.
     *
     * Laravel filesystem disks store their base URL in config (e.g. filesystems.disks.public.url)
     * which is often hardcoded as http://. When the app runs over HTTPS this causes mixed-content
     * warnings. This method replaces the scheme to match APP_URL so stored URLs are always correct.
     */
    protected function diskUrl(\Illuminate\Filesystem\FilesystemAdapter $disk, string $path): string
    {
        $url = $disk->url($path);
        $appUrl = config('app.url', '');

        if (str_starts_with($appUrl, 'https://') && str_starts_with($url, 'http://')) {
            $url = 'https://'.substr($url, 7);
        }

        return $url;
    }
}
