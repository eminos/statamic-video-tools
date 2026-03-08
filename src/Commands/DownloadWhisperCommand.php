<?php

namespace Eminos\StatamicVideoTools\Commands;

use Exception;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use PharData;
use Statamic\Console\RunsInPlease;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Process\Process;
use ZipArchive;

class DownloadWhisperCommand extends Command
{
    use RunsInPlease;

    protected $signature = 'video-tools:download-whisper
                            {--model=base : Model size to download (tiny, base, small, medium, large-v2, large-v3, large-v3-turbo)}
                            {--force : Overwrite existing binary and model if found}
                            {--prebuilt : Use a pre-built binary instead of compiling from source (Linux only; uses whisper.cpp v1.5.5)}';

    protected $description = 'Download the whisper.cpp binary and model for speech-to-text transcription.';

    /**
     * Available model sizes and their approximate file sizes.
     */
    protected array $modelSizes = [
        'tiny'            => '~75 MB',
        'base'            => '~150 MB',
        'small'           => '~500 MB',
        'medium'          => '~1.5 GB',
        'large-v2'        => '~3.0 GB',
        'large-v3'        => '~3.0 GB',
        'large-v3-turbo'  => '~1.5 GB',
    ];

    public function handle(): int
    {
        $modelSize = $this->option('model');
        $force = $this->option('force');

        if (! array_key_exists($modelSize, $this->modelSizes)) {
            $this->error("Invalid model size: {$modelSize}");
            $this->info('Available sizes: '.implode(', ', array_keys($this->modelSizes)));

            return Command::FAILURE;
        }

        // Get configured paths
        $binaryPath = config('video-tools.transcription.binary');
        $modelPath = config('video-tools.transcription.model');

        // Always derive the model filename from the requested size so that a previously
        // downloaded model with a different name (e.g. ggml-large-v3-turbo.bin) in the
        // config path doesn't confuse the target path for a different model.
        $modelDir  = dirname($modelPath);
        $modelPath = $modelDir.DIRECTORY_SEPARATOR."ggml-{$modelSize}.bin";

        $binaryDir = dirname($binaryPath);

        $this->info("Target binary path: {$binaryPath}");
        $this->info("Target model path: {$modelPath}");
        $this->info("Model size: {$modelSize} ({$this->modelSizes[$modelSize]})");
        $this->newLine();

        // Check existing files
        $binaryExists = File::exists($binaryPath);
        $modelExists = File::exists($modelPath);

        if ($binaryExists && $modelExists && ! $force) {
            $this->warn('Whisper binary and model already exist. Use --force to overwrite.');

            return Command::SUCCESS;
        }

        // Ensure directories exist
        File::ensureDirectoryExists($binaryDir);
        File::ensureDirectoryExists($modelDir);

        $success = true;

        // Download binary if needed
        if (! $binaryExists || $force) {
            $this->info('Downloading whisper.cpp binary...');

            try {
                $this->downloadBinary($binaryDir, $binaryPath);
                $this->info('Binary downloaded successfully.');
            } catch (Exception $e) {
                Log::error('[VideoTools] Failed to download whisper binary: '.$e->getMessage(), ['exception' => $e]);
                $this->error('Failed to download binary: '.$e->getMessage());
                $success = false;
            }
        } else {
            $this->info('Binary already exists, skipping. Use --force to re-download.');
        }

        $this->newLine();

        // Download model if needed
        if (! $modelExists || $force) {
            $this->info("Downloading whisper model (ggml-{$modelSize}.bin)...");

            try {
                $this->downloadModel($modelSize, $modelPath);
                $this->info('Model downloaded successfully.');
            } catch (Exception $e) {
                Log::error('[VideoTools] Failed to download whisper model: '.$e->getMessage(), ['exception' => $e]);
                $this->error('Failed to download model: '.$e->getMessage());
                $success = false;
            }
        } else {
            $this->info('Model already exists, skipping. Use --force to re-download.');
        }

        $this->newLine();

        if ($success && File::exists($binaryPath) && File::exists($modelPath)) {
            $this->info('Whisper setup complete!');
            $this->info('To enable transcription, set WHISPER_ENABLED=true in your .env file');
            $this->info('or update config/video-tools.php:');
            $this->line("  'transcription' => ['enabled' => true, ...]");

            return Command::SUCCESS;
        }

        return Command::FAILURE;
    }

    /**
     * Download or compile the whisper.cpp binary.
     *
     * Linux (default):   compile the latest whisper.cpp from source via cmake + make.
     *                    Requires: git, g++, cmake. Install with: apt-get install cmake build-essential
     * Linux (--prebuilt): extract from the whisper.cpp-cli PyPI wheel by Charlie Marsh.
     *                    No build tools required but ships whisper.cpp v1.5.5 (May 2024).
     * Windows/macOS:     downloaded from the official ggml-org/whisper.cpp GitHub releases.
     */
    protected function downloadBinary(string $downloadDir, string $binaryPath): void
    {
        $os = $this->getOS();
        $arch = $this->getArch();

        $this->info("Detected platform: {$os}-{$arch}");

        if ($os === 'linux') {
            if ($this->option('prebuilt')) {
                $this->warn('Using pre-built binary (whisper.cpp v1.5.5, May 2024).');
                $this->warn('Run without --prebuilt to compile the latest version from source.');
                $this->downloadLinuxBinaryFromPyPI($downloadDir, $binaryPath, $arch);
            } else {
                $this->compileBinaryFromSource($downloadDir, $binaryPath);
            }

            return;
        }

        // Windows / macOS — use official GitHub releases
        $releaseData = $this->getLatestReleaseData();
        $asset = $this->findMatchingBinaryAsset($releaseData, $os, $arch);

        if (! $asset) {
            throw new Exception("Could not find a whisper.cpp build for {$os}-{$arch}. Visit https://github.com/ggml-org/whisper.cpp/releases to download manually.");
        }

        $this->info("Found asset: {$asset['name']} ({$this->formatBytes($asset['size'])})");
        $archivePath = $downloadDir.'/'.basename($asset['name']);

        $this->info("Downloading from {$asset['browser_download_url']}...");
        $this->downloadFile($asset['browser_download_url'], $archivePath);

        $this->info('Extracting binary...');
        $tempExtractDir = $downloadDir.'/temp_extract_'.time();
        File::ensureDirectoryExists($tempExtractDir);

        try {
            $this->extractArchive($archivePath, $tempExtractDir);
            $binaryFound = $this->findAndMoveBinary($tempExtractDir, $binaryPath);

            if (! $binaryFound) {
                throw new Exception('Could not find whisper binary in the extracted archive.');
            }

            chmod($binaryPath, 0755);
            $this->info("Binary installed at: {$binaryPath}");

        } finally {
            if (File::exists($archivePath)) {
                File::delete($archivePath);
            }
            if (File::exists($tempExtractDir)) {
                File::deleteDirectory($tempExtractDir);
            }
        }
    }

    /**
     * Compile whisper.cpp from source using cmake + make.
     * Requires: git, g++, cmake.
     */
    protected function compileBinaryFromSource(string $installDir, string $binaryPath): void
    {
        $required = ['git', 'g++', 'cmake'];
        $missing = [];

        foreach ($required as $tool) {
            $check = new Process(['which', $tool]);
            $check->run();
            if (! $check->isSuccessful()) {
                $missing[] = $tool;
            }
        }

        if (! empty($missing)) {
            $list = implode(', ', $missing);
            throw new Exception(
                "Missing build tools: {$list}.\n".
                "  Install with:  apt-get install cmake build-essential git\n".
                '  Or use the pre-built binary (whisper.cpp v1.5.5) by adding --prebuilt to this command.'
            );
        }

        $buildDir = $installDir.'/whisper-build-'.time();

        $this->info('Compiling whisper.cpp from source (this takes 1-3 minutes)...');

        try {
            $this->info('Cloning whisper.cpp repository...');
            $clone = new Process(['git', 'clone', '--depth=1', 'https://github.com/ggml-org/whisper.cpp.git', $buildDir]);
            $clone->setTimeout(120);
            $clone->run();
            if (! $clone->isSuccessful()) {
                throw new Exception('git clone failed: '.$clone->getErrorOutput());
            }

            $cpuCount = max(1, min((int) trim(shell_exec('nproc 2>/dev/null || echo 2')), 8));

            $this->info('Running cmake configure...');
            $configure = new Process([
                'cmake', '-B', $buildDir.'/build',
                '-DCMAKE_BUILD_TYPE=Release',
                '-DWHISPER_BUILD_TESTS=OFF',
                '-DBUILD_SHARED_LIBS=OFF',  // static linking — no runtime .so dependencies
                '-S', $buildDir,
            ]);
            $configure->setTimeout(120);
            $configure->run();
            if (! $configure->isSuccessful()) {
                throw new Exception('cmake configure failed: '.$configure->getErrorOutput());
            }

            $this->info("Building whisper-cli (using {$cpuCount} CPU cores)...");
            $build = new Process([
                'cmake', '--build', $buildDir.'/build',
                '--config', 'Release',
                '--target', 'whisper-cli',
                '-j', (string) $cpuCount,
            ]);
            $build->setTimeout(300);
            $build->run();
            if (! $build->isSuccessful()) {
                throw new Exception('cmake build failed: '.$build->getErrorOutput());
            }

            $builtBinary = $buildDir.'/build/bin/whisper-cli';
            if (! File::exists($builtBinary)) {
                throw new Exception('Build succeeded but whisper-cli not found at: '.$builtBinary);
            }

            File::copy($builtBinary, $binaryPath);
            chmod($binaryPath, 0755);
            $this->info("Binary compiled and installed at: {$binaryPath}");

        } finally {
            if (File::exists($buildDir)) {
                File::deleteDirectory($buildDir);
            }
        }
    }

    /**
     * Download a pre-built Linux whisper binary from the whisper.cpp-cli PyPI package.
     *
     * The PyPI wheel is just a ZIP archive — we download it and extract the binary
     * directly. No Python or pip required.
     *
     * Source: https://github.com/charliermarsh/whisper.cpp-cli (by Charlie Marsh,
     * creator of uv and ruff — well-trusted in the Python/OSS ecosystem).
     */
    protected function downloadLinuxBinaryFromPyPI(string $downloadDir, string $binaryPath, string $arch): void
    {
        // Resolve the wheel URL from PyPI API
        $pypiUrl = 'https://pypi.org/pypi/whisper.cpp-cli/json';
        $response = Http::timeout(30)->get($pypiUrl);

        if (! $response->successful()) {
            throw new Exception("Failed to fetch wheel info from PyPI. Status: {$response->status()}");
        }

        $data = $response->json();
        $version = $data['info']['version'];
        $releases = $data['releases'][$version] ?? [];

        // Pick the right wheel for this arch
        $archTag = ($arch === 'arm64') ? 'aarch64' : 'x86_64';
        $wheelUrl = null;
        $wheelFilename = null;

        foreach ($releases as $release) {
            if (str_contains($release['filename'], $archTag) && str_contains($release['filename'], 'manylinux')) {
                $wheelUrl = $release['url'];
                $wheelFilename = $release['filename'];
                break;
            }
        }

        if (! $wheelUrl) {
            throw new Exception("Could not find a Linux {$arch} wheel on PyPI for whisper.cpp-cli {$version}.");
        }

        $this->info("Downloading whisper.cpp-cli {$version} for linux-{$arch} from PyPI...");
        $wheelPath = $downloadDir.'/'.basename($wheelFilename);
        $this->downloadFile($wheelUrl, $wheelPath);

        // Extract binary from the wheel (it's a ZIP)
        $zip = new ZipArchive;
        if ($zip->open($wheelPath) !== true) {
            throw new Exception('Failed to open the downloaded wheel as a ZIP archive.');
        }

        // Binary lives at: whisper_cpp_cli-{version}.data/scripts/whisper-cpp
        $innerPath = "whisper_cpp_cli-{$version}.data/scripts/whisper-cpp";
        $binaryContent = $zip->getFromName($innerPath);
        $zip->close();

        if ($binaryContent === false) {
            throw new Exception("Could not find binary at '{$innerPath}' inside the wheel. The package structure may have changed.");
        }

        file_put_contents($binaryPath, $binaryContent);
        chmod($binaryPath, 0755);
        File::delete($wheelPath);

        $this->info("Binary installed at: {$binaryPath}");
    }

    /**
     * Download the whisper model from Hugging Face.
     */
    protected function downloadModel(string $modelSize, string $modelPath): void
    {
        $modelUrl = "https://huggingface.co/ggerganov/whisper.cpp/resolve/main/ggml-{$modelSize}.bin";

        $this->info('Downloading from Hugging Face...');
        $this->downloadFile($modelUrl, $modelPath);
        $this->info("Model saved to: {$modelPath}");
    }

    /**
     * Get the operating system identifier.
     */
    protected function getOS(): string
    {
        $os = strtolower(PHP_OS_FAMILY);

        if ($os === 'windows') {
            return 'win';
        }
        if ($os === 'darwin') {
            return 'macos';
        }

        return 'linux';
    }

    /**
     * Get the architecture identifier.
     */
    protected function getArch(): string
    {
        $arch = php_uname('m');

        if (str_contains($arch, 'x86_64') || str_contains($arch, 'amd64')) {
            return 'x64';
        }
        if (str_contains($arch, 'aarch64') || str_contains($arch, 'arm64')) {
            return 'arm64';
        }

        return 'x64'; // Default fallback
    }

    /**
     * Fetch latest release data from GitHub API.
     */
    protected function getLatestReleaseData(): array
    {
        $url = 'https://api.github.com/repos/ggerganov/whisper.cpp/releases/latest';
        $response = Http::timeout(30)
            ->withHeaders(['Accept' => 'application/vnd.github+json'])
            ->get($url);

        if (! $response->successful()) {
            throw new Exception("Failed to fetch release data from GitHub. Status: {$response->status()}");
        }

        return $response->json();
    }

    /**
     * Find a matching binary asset for the current platform.
     */
    protected function findMatchingBinaryAsset(array $releaseData, string $os, string $arch): ?array
    {
        // whisper.cpp release assets follow patterns like:
        // whisper-bin-x64.zip (Windows x64)
        // whisper-bin-linux.zip (Linux)
        // whisper-bin-linux-arm.zip (Linux ARM)
        // whisper-bin-macos.zip (macOS)

        $patterns = [];

        if ($os === 'linux') {
            if ($arch === 'arm64') {
                $patterns[] = '/whisper.*linux.*arm/i';
            }
            $patterns[] = '/whisper.*bin.*linux/i';
        } elseif ($os === 'macos') {
            $patterns[] = '/whisper.*bin.*macos/i';
            $patterns[] = '/whisper.*darwin/i';
        } elseif ($os === 'win') {
            if ($arch === 'arm64') {
                $patterns[] = '/whisper.*win.*arm/i';
            }
            $patterns[] = '/whisper.*bin.*x64/i';
            $patterns[] = '/whisper.*win/i';
        }

        foreach ($patterns as $pattern) {
            foreach ($releaseData['assets'] ?? [] as $asset) {
                $name = $asset['name'];
                // Only match archives (zip, tar.gz, etc.)
                if (preg_match($pattern, $name) && preg_match('/\.(zip|tar\.gz|tar\.xz)$/i', $name)) {
                    return $asset;
                }
            }
        }

        return null;
    }

    /**
     * Find and move the whisper binary from extracted files.
     */
    protected function findAndMoveBinary(string $extractDir, string $targetPath): bool
    {
        $isWindows = $this->getOS() === 'win';
        $binaryNames = $isWindows
            ? ['whisper-cli.exe', 'whisper.exe', 'main.exe']
            : ['whisper-cli', 'whisper', 'main'];

        $finder = new Finder;
        $finder->files()->in($extractDir);

        foreach ($finder as $file) {
            $basename = $file->getBasename();
            if (in_array($basename, $binaryNames, true)) {
                File::move($file->getRealPath(), $targetPath);

                return true;
            }
        }

        return false;
    }

    /**
     * Extract archive contents.
     */
    protected function extractArchive(string $archivePath, string $extractToDir): void
    {
        $extension = strtolower(pathinfo($archivePath, PATHINFO_EXTENSION));

        if ($extension === 'zip') {
            $this->extractZip($archivePath, $extractToDir);
        } elseif ($extension === 'xz' || preg_match('/\.tar\.xz$/i', $archivePath)) {
            $this->extractTarXz($archivePath, $extractToDir);
        } elseif ($extension === 'gz' || preg_match('/\.tar\.gz$/i', $archivePath)) {
            $this->extractTarGz($archivePath, $extractToDir);
        } else {
            throw new Exception("Unsupported archive format: {$extension}");
        }
    }

    /**
     * Extract a ZIP archive.
     */
    protected function extractZip(string $archivePath, string $extractToDir): void
    {
        $zip = new ZipArchive;
        if ($zip->open($archivePath) !== true) {
            throw new Exception('Failed to open ZIP archive.');
        }

        $zip->extractTo($extractToDir);
        $zip->close();
    }

    /**
     * Extract a .tar.xz archive.
     */
    protected function extractTarXz(string $archivePath, string $extractToDir): void
    {
        $process = new Process(['tar', '-xf', $archivePath, '-C', $extractToDir]);
        $process->setTimeout(300);
        $process->run();

        if (! $process->isSuccessful()) {
            throw new Exception('Failed to extract .tar.xz archive: '.$process->getErrorOutput());
        }
    }

    /**
     * Extract a .tar.gz archive.
     */
    protected function extractTarGz(string $archivePath, string $extractToDir): void
    {
        $phar = new PharData($archivePath);
        $phar->extractTo($extractToDir, null, true);
    }

    /**
     * Download a file using streaming with progress bar.
     */
    protected function downloadFile(string $url, string $destination): void
    {
        $response = Http::timeout(600)->withOptions(['stream' => true])->get($url);

        if (! $response->successful()) {
            throw new Exception("Failed to download from {$url}. Status: {$response->status()}");
        }

        $stream = $response->toPsrResponse()->getBody();
        $fileHandle = fopen($destination, 'w');

        if ($fileHandle === false) {
            throw new Exception("Could not open {$destination} for writing.");
        }

        $contentLength = $response->header('Content-Length');
        $progressBar = $this->output->createProgressBar($contentLength ? (int) $contentLength : 0);
        $progressBar->start();

        while (! $stream->eof()) {
            $bytes = $stream->read(1024 * 64); // 64KB chunks for large files
            if (fwrite($fileHandle, $bytes) === false) {
                fclose($fileHandle);
                throw new Exception("Failed to write to {$destination}.");
            }
            $progressBar->advance(strlen($bytes));
        }

        fclose($fileHandle);
        $progressBar->finish();
        $this->output->newLine();
    }

    /**
     * Format bytes to human-readable string.
     */
    protected function formatBytes(int $bytes, int $precision = 2): string
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $bytes = max($bytes, 0);
        $pow = floor(($bytes ? log($bytes) : 0) / log(1024));
        $pow = min($pow, count($units) - 1);
        $bytes /= pow(1024, $pow);

        return round($bytes, $precision).' '.$units[$pow];
    }
}
