<?php

namespace Eminos\StatamicVideoTools\Commands;

use Exception;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use PharData;
use Statamic\Console\RunsInPlease;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Process\Process;

class DownloadFFmpegCommand extends Command
{
    use RunsInPlease;

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'video-tools:download-ffmpeg
                            {--path= : Specify a custom download path for the ffmpeg and ffprobe binaries}
                            {--force : Overwrite existing binaries if found}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Download the latest static FFmpeg and FFprobe builds (with all dependencies included) for the current OS/architecture.';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        // Determine the target paths for the binaries
        $customPath = $this->option('path');
        $isWindows = $this->getOS() === 'win64';
        $ffmpegBinaryName = $isWindows ? 'ffmpeg.exe' : 'ffmpeg';
        $ffprobeBinaryName = $isWindows ? 'ffprobe.exe' : 'ffprobe';

        if ($customPath) {
            // If a custom path is provided, assume it's the directory for both binaries
            $downloadDir = rtrim($customPath, DIRECTORY_SEPARATOR);
        } else {
            // Default to storage_path('app/ffmpeg')
            $downloadDir = storage_path('app/ffmpeg');
        }

        $ffmpegBinaryPath = $downloadDir.DIRECTORY_SEPARATOR.$ffmpegBinaryName;
        $ffprobeBinaryPath = $downloadDir.DIRECTORY_SEPARATOR.$ffprobeBinaryName;

        $this->info("Target FFmpeg path: {$ffmpegBinaryPath}");
        $this->info("Target FFprobe path: {$ffprobeBinaryPath}");

        // Check if both binaries exist and force option is not used
        if (File::exists($ffmpegBinaryPath) && File::exists($ffprobeBinaryPath) && ! $this->option('force')) {
            $this->warn("FFmpeg and FFprobe binaries already exist in '{$downloadDir}'. Use --force to overwrite.");

            return Command::SUCCESS;
        }

        // Ensure download directory exists
        File::ensureDirectoryExists($downloadDir);

        try {
            $this->info('Determining OS and architecture...');
            $os = $this->getOS();
            $arch = $this->getArch();
            $this->info("Detected OS: {$os}, Arch: {$arch}");

            $this->info('Fetching latest FFmpeg release information from GitHub...');
            $releaseData = $this->getLatestReleaseData();
            $asset = $this->findMatchingAsset($releaseData, $os, $arch);

            if (! $asset) {
                $this->error("Could not find a suitable FFmpeg/FFprobe build for {$os}-{$arch} in the latest release.");

                return Command::FAILURE;
            }

            $this->info("Found asset: {$asset['name']} ({$this->formatBytes($asset['size'])})");
            $downloadUrl = $asset['browser_download_url'];
            $archiveName = $asset['name'];
            $archivePath = $downloadDir.'/'.$archiveName;

            $this->info("Downloading {$archiveName} from {$downloadUrl}...");
            $this->downloadFile($downloadUrl, $archivePath);

            $this->info("Extracting binaries from {$archiveName}...");
            // Extract the entire archive to a temporary directory
            $tempExtractDir = $downloadDir.'/temp_extract_'.time();
            File::ensureDirectoryExists($tempExtractDir);

            $extractedFiles = $this->extractArchive($archivePath, $tempExtractDir);

            if (empty($extractedFiles)) {
                $this->error('Failed to extract archive or no files found in the archive.');
                $this->cleanup($archivePath);
                File::deleteDirectory($tempExtractDir);

                return Command::FAILURE;
            }

            // Find and move ffmpeg and ffprobe binaries
            $ffmpegFound = false;
            $ffprobeFound = false;

            $finder = new Finder;
            $finder->files()->in($tempExtractDir);

            foreach ($finder as $file) {
                if ($file->getBasename() === $ffmpegBinaryName) {
                    File::move($file->getRealPath(), $ffmpegBinaryPath);
                    chmod($ffmpegBinaryPath, 0755);
                    $ffmpegFound = true;
                    $this->info("FFmpeg binary found and moved to {$ffmpegBinaryPath}");
                } elseif ($file->getBasename() === $ffprobeBinaryName) {
                    File::move($file->getRealPath(), $ffprobeBinaryPath);
                    chmod($ffprobeBinaryPath, 0755);
                    $ffprobeFound = true;
                    $this->info("FFprobe binary found and moved to {$ffprobeBinaryPath}");
                }
            }

            // Clean up
            $this->info('Cleaning up downloaded archive and temporary extraction directory...');
            $this->cleanup($archivePath);
            File::deleteDirectory($tempExtractDir);

            if ($ffmpegFound && $ffprobeFound) {
                $this->info("FFmpeg and FFprobe binaries successfully downloaded and placed in: {$downloadDir}");
                $this->warn("Please ensure your 'video-tools.ffmpeg_path' and 'video-tools.ffprobe_path' configs or environment variables point to this location if they don't already.");

                return Command::SUCCESS;
            } else {
                $missing = [];
                if (! $ffmpegFound) {
                    $missing[] = 'FFmpeg';
                }
                if (! $ffprobeFound) {
                    $missing[] = 'FFprobe';
                }
                $this->error('Could not find '.implode(' and ', $missing).' binary in the extracted archive.');

                return Command::FAILURE;
            }

        } catch (\Exception $e) {
            Log::error('[VideoTools Command] Failed to download FFmpeg/FFprobe: '.$e->getMessage(), ['exception' => $e]);
            $this->error('Failed to download FFmpeg/FFprobe: '.$e->getMessage());
            // Attempt cleanup if paths are set
            if (isset($archivePath) && File::exists($archivePath)) {
                $this->cleanup($archivePath);
            }
            if (isset($tempExtractDir) && File::exists($tempExtractDir)) {
                File::deleteDirectory($tempExtractDir);
            }

            return Command::FAILURE;
        }
    }

    /** Extract archive contents */
    protected function extractArchive(string $archivePath, string $extractToDir): array
    {
        $extension = pathinfo($archivePath, PATHINFO_EXTENSION);

        // Use system commands for .tar.xz
        if (strtolower($extension) === 'xz' || preg_match('/\.tar\.xz$/i', $archivePath)) {
            $this->info('Extracting .tar.xz archive using system commands...');
            $process = new Process(['tar', '-xf', $archivePath, '-C', $extractToDir]);
            $process->setTimeout(300);
            $process->run();

            if (! $process->isSuccessful()) {
                throw new Exception('System command extraction failed: '.$process->getErrorOutput());
            }
        }
        // Use PharData for other formats (zip, tar.gz)
        else {
            $this->info('Extracting archive using PHP PharData...');
            try {
                $phar = new PharData($archivePath);
                $phar->extractTo($extractToDir, null, true); // Extract all files, overwrite existing
            } catch (\Exception $e) {
                throw new Exception('PHP PharData extraction failed: '.$e->getMessage());
            }
        }

        // Return list of extracted files (basic implementation)
        $finder = new Finder;
        $finder->files()->in($extractToDir);
        $extractedFiles = [];
        foreach ($finder as $file) {
            $extractedFiles[] = $file->getRealPath();
        }

        return $extractedFiles;
    }

    /** Get the operating system identifier */
    protected function getOS(): string
    {
        $os = strtolower(PHP_OS_FAMILY);
        if ($os === 'windows') {
            return 'win64';
        }
        if ($os === 'darwin') {
            return 'osx64';
        } // BtbN uses osx64

        return 'linux64'; // Default to linux64
    }

    /** Get the architecture identifier */
    protected function getArch(): string
    {
        $arch = php_uname('m');
        if (str_contains($arch, 'x86_64') || str_contains($arch, 'amd64')) {
            return 'gpl';
        } // Using static builds to avoid shared library dependencies
        if (str_contains($arch, 'aarch64') || str_contains($arch, 'arm64')) {
            return 'gpl';
        } // Using static builds for ARM architecture
        // Add more architecture mappings if needed based on BtbN asset names
        throw new Exception("Unsupported architecture: {$arch}");
    }

    /** Fetch latest release data from GitHub API */
    protected function getLatestReleaseData(): array
    {
        $url = 'https://api.github.com/repos/BtbN/FFmpeg-Builds/releases/latest';
        $response = Http::timeout(30)->get($url);

        if (! $response->successful()) {
            throw new Exception("Failed to fetch release data from GitHub API. Status: {$response->status()}. Body: {$response->body()}");
        }

        return $response->json();
    }

    /** Find the asset matching OS and architecture */
    protected function findMatchingAsset(array $releaseData, string $os, string $arch): ?array
    {
        // Example asset name: ffmpeg-master-latest-linux64-gpl.tar.xz
        // Example asset name: ffmpeg-master-latest-latest-win64-gpl.zip
        // Example asset name: ffmpeg-master-latest-latest-osx64-gpl.zip
        $pattern = "/ffmpeg-master-latest-{$os}-{$arch}\.(tar\.xz|zip)/";

        foreach ($releaseData['assets'] ?? [] as $asset) {
            if (preg_match($pattern, $asset['name'])) {
                return $asset;
            }
        }

        return null;
    }

    /** Download a file using streaming */
    protected function downloadFile(string $url, string $destination): void
    {
        $response = Http::timeout(300)->withOptions(['stream' => true])->get($url);

        if (! $response->successful()) {
            throw new Exception("Failed to download file from {$url}. Status: {$response->status()}");
        }

        $stream = $response->toPsrResponse()->getBody();
        $fileHandle = fopen($destination, 'w');

        if ($fileHandle === false) {
            throw new Exception("Could not open file {$destination} for writing.");
        }

        $progressBar = $this->output->createProgressBar($response->header('Content-Length') ? (int) $response->header('Content-Length') : 0);
        $progressBar->start();

        while (! $stream->eof()) {
            $bytes = $stream->read(1024 * 8); // Read in 8KB chunks
            if (fwrite($fileHandle, $bytes) === false) {
                fclose($fileHandle);
                throw new Exception("Failed to write to file {$destination}.");
            }
            $progressBar->advance(strlen($bytes));
        }

        fclose($fileHandle);
        $progressBar->finish();
        $this->output->newLine(); // New line after progress bar
    }

    /** Format bytes to human-readable string */
    protected function formatBytes(int $bytes, int $precision = 2): string
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $bytes = max($bytes, 0);
        $pow = floor(($bytes ? log($bytes) : 0) / log(1024));
        $pow = min($pow, count($units) - 1);
        $bytes /= pow(1024, $pow);

        return round($bytes, $precision).' '.$units[$pow];
    }

    /** Clean up downloaded files */
    protected function cleanup(string $filePath): void
    {
        if (File::exists($filePath)) {
            File::delete($filePath);
        }
        // Potentially remove extracted directory if needed, but moving the binary is cleaner
    }

    /** Check if a path is absolute */
    protected function isAbsolutePath(string $path): bool
    {
        return Str::startsWith($path, '/') || Str::contains($path, ':');
    }
}
