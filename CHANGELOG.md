# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/).

## [1.0.0] - 2026-03-08

### Added
- Multi-format video encoding via FFmpeg — AV1/WebM, H.264/MP4, HEVC/MP4, and custom presets
- HLS adaptive streaming with configurable quality streams and `{{ video :asset="x" hls }}` param
- AI-powered transcription via whisper.cpp — outputs VTT, SRT, TXT, formatted paragraphs, and word-level JSON
- Automatic poster extraction — static JPEG with Glide-compatible resizing
- Animated WebP thumbnails for the Statamic Control Panel
- `{{ video }}` Antlers tag — self-closing renders full `<video>` element; pair tag exposes `sources`, `poster_url`, and `transcript.*` context for custom markup
- `<x-video>` Blade component with identical feature set
- `VideoToolsStatus` fieldtype — real-time status polling, per-preset re-run buttons, transcription panel
- Preset conditions system — skip presets based on `height`, `width`, `duration`, `size`, `codec`, `pix_fmt`, `has_alpha`; custom condition handler classes supported
- Per-container transcription override — enable/disable transcription per asset container, independent of global setting
- Configurable source ordering — AV1 → VP9 → HEVC → H.264 → HLS
- Alpha/transparency video support — `alpha_mp4_hevc` (Safari) + `alpha_webm_av1` (Chrome/Firefox) preset pair; tag auto-suppresses non-alpha sources when alpha conversions are present
- Events — `VideoConversionCompleted` (per preset) and `VideoAssetProcessed` (all jobs done) for static cache integration and downstream automation
- `video-tools:process` Artisan command — batch-process existing assets with `--force`, `--preset`, `--container`, `--dry-run` flags
- `video-tools:download-ffmpeg` — downloads BtbN FFmpeg build with full codec support
- `video-tools:download-whisper` — downloads whisper.cpp binary and model files
- Distributed locking — prevents concurrent encodes of the same asset/preset pair
- Asset deletion cleanup — conversion files removed automatically on asset delete
