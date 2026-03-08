<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Asset Containers
    |--------------------------------------------------------------------------
    |
    | Map each Statamic asset container handle to the list of preset names
    | that should run when a video is uploaded to that container.
    |
    | Only containers listed here will trigger conversion jobs. Containers
    | not listed are silently ignored.
    |
    | Each 'presets' array is a list of preset names defined in the 'presets'
    | section below. This lets different containers use different subsets of
    | presets — for example, a 'hero_videos' container might include HLS and
    | alpha presets, while a general 'assets' container only needs H.264.
    |
    | Transcription can be enabled or disabled per container, overriding the
    | global 'transcription.enabled' setting. Omit the key to inherit global.
    |
    | Example:
    |
    |   'containers' => [
    |       'hero_videos' => [
    |           'presets'       => ['av1_1080p', 'mp4_1080p'],
    |           'transcription' => false,  // never transcribe hero videos
    |       ],
    |       'talks' => [
    |           'presets'       => ['av1_1080p', 'mp4_1080p'],
    |           'transcription' => true,   // always transcribe, even if global is off
    |       ],
    |       'assets' => [
    |           'presets'       => ['av1_720p', 'mp4_720p'],
    |           // no 'transcription' key → inherits global transcription.enabled
    |       ],
    |   ],
    |
    */

    'containers' => [
        // 'assets' => [
        //     'presets' => ['av1_720p', 'mp4_720p'],
        // ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Storage Filesystem
    |--------------------------------------------------------------------------
    |
    | Specify which Laravel filesystem to use for storing converted videos.
    | This can be any filesystem configured in your filesystems.php config.
    | By default, it will use the 'public' filesystem.
    |
    | Example: 'public', 's3', 'assets'
    |
    */

    'storage_filesystem' => env('VIDEO_TOOLS_STORAGE_FILESYSTEM', 'public'),

    /*
    |--------------------------------------------------------------------------
    | Enable Detailed Logging
    |--------------------------------------------------------------------------
    |
    | Set to true to enable detailed info and debug logging for video
    | conversion jobs. Error logs are always enabled regardless of this setting.
    | It is recommended to set this to true in local environments and false
    | in production environments.
    |
    */

    'enable_detailed_logging' => env('VIDEO_TOOLS_DETAILED_LOGGING', env('APP_ENV') !== 'production'),

    /*
    |--------------------------------------------------------------------------
    | Poster Settings
    |--------------------------------------------------------------------------
    |
    | Configure automatic poster/frame extraction for uploaded videos.
    | A single poster image is generated per video (not per preset) and stored
    | as the asset's `video_poster` metadata.
    |
    | The poster is extracted at full resolution — resizing is handled by Glide
    | at render time via {{ video }} tag params (poster:width, poster:height).
    |
    | Set 'enabled' => false to disable poster generation entirely.
    |
    */

    'poster' => [
        'enabled' => true,
        'at' => 1,           // Seconds (float) or timecode string e.g. '00:00:01'
        'quality' => 90,     // JPEG quality 1-100
    ],

    /*
    |--------------------------------------------------------------------------
    | Control Panel Thumbnail Settings
    |--------------------------------------------------------------------------
    |
    | Configure how video thumbnails appear in the Statamic control panel
    | (asset browser, asset editor preview).
    |
    | When 'animated' is false (default), the static poster is served through
    | Glide at CP thumbnail size for optimal performance.
    |
    | When 'animated' is true, an animated WebP is generated via FFmpeg at
    | 400×400 pixels. The animation extracts ~10 evenly-spaced frames from
    | the video and cycles through them at ~2fps, giving users a quick preview
    | of the video content. The file is used directly (no Glide processing).
    |
    | Note: Animated WebP is generated entirely by FFmpeg, so it works on any
    | server regardless of your PHP image driver (GD, Imagick, or libvips).
    |
    | Set 'enabled' => false to disable CP thumbnail injection entirely,
    | leaving videos with the default "no preview" icon.
    |
    */

    'cp_thumbnail' => [
        'enabled' => true,
        'animated' => false,
    ],

    /*
    |--------------------------------------------------------------------------
    | Transcription Settings (whisper.cpp)
    |--------------------------------------------------------------------------
    |
    | Configure automatic transcription of uploaded videos using whisper.cpp.
    | This generates subtitles (VTT/SRT) and text transcripts from audio.
    |
    | Run `php artisan video-tools:download-whisper` to download the whisper
    | binary and model files to the default storage paths.
    |
    | Formats:
    |   - vtt        WebVTT subtitles for <track> in the video tag
    |   - srt        SubRip subtitles for video editors / external players
    |   - txt        Plain text transcript, no timestamps
    |   - transcript Formatted paragraphs with [H:MM:SS] timestamp markers
    |   - json       Full word-level data with confidence scores
    |
    */

    'transcription' => [
        'enabled' => false,
        'binary' => env('WHISPER_BINARY', storage_path('app/whisper/whisper-cpp')),
        'model' => env('WHISPER_MODEL', storage_path('app/whisper/models/ggml-base.bin')),
        'language' => 'auto', // 'auto' = detect, or ISO code e.g. 'en', 'sv'
        'formats' => ['vtt', 'srt', 'txt', 'transcript', 'json'],

        // Maximum seconds the whisper-cli process may run before it is killed.
        // Larger models (large-v2, large-v3) on long videos can take 20–60+ minutes.
        // Set to 0 for no limit.
        'timeout' => env('WHISPER_TIMEOUT', 3600),

        // Initial prompt passed to whisper.cpp via --prompt to improve recognition of
        // brand names, proper nouns, and technical vocabulary.
        //
        // Can be a plain string:
        //   'prompt' => 'Statamic, Laravel, kiwikiwi',
        //
        // Or a class implementing \Eminos\StatamicVideoTools\Contracts\PromptResolver
        // for dynamic prompts (look up entry data, globals, etc.):
        //   'prompt' => \App\VideoTranscriptionPrompt::class,
        //
        // Leave empty to skip the --prompt flag entirely.
        'prompt' => '',

        // Pass any additional whisper-cli flags directly.
        // Each flag and its value must be a separate array entry.
        // Full flag reference: https://github.com/ggml-org/whisper.cpp/tree/master/examples/cli
        'extra_args' => [
            // '--suppress-nst',        // strip [MUSIC PLAYING], [APPLAUSE] etc. from output
            // '--max-len', '42',       // max characters per subtitle segment
            // '--split-on-word',       // break segments on word boundaries (use with --max-len)
            // '--beam-size', '8',      // larger beam search — slower but more accurate
            // '--best-of', '8',        // number of candidates to consider per segment
            // '--no-fallback',         // disable temperature fallback (faster, less robust)
        ],

        // Post-processing substitutions applied to all transcription output files after
        // whisper.cpp runs. Use this to correct brand names, proper nouns, and technical
        // terms that the model consistently misspells.
        //
        // Format: correct spelling => array of known misspellings (case-insensitive, whole-word match)
        //
        // 'substitutions' => [
        //     'Pelion'   => ['Pellin', 'Pelean', 'Pellion'],
        //     'Statamic' => ['Statamik', 'Staticmic'],
        // ],
        'substitutions' => [],

        // Asset fields whose values are automatically prepended to the prompt.
        // Useful for giving Whisper per-video context without manual configuration —
        // e.g. the 'alt' field often contains brand names and descriptive text.
        // Set to false or an empty array to disable.
        'prompt_fields' => ['alt'],
    ],

    /*
    |--------------------------------------------------------------------------
    | Conversion Presets
    |--------------------------------------------------------------------------
    |
    | Define the encoding presets available for use by containers. Each preset
    | requires a unique 'name'. Regular presets also need an 'extension' and
    | either an 'options' string (raw FFmpeg flags) or a 'handler' class.
    | HLS presets use 'type' => 'hls' with a 'streams' array instead.
    |
    | Presets are only executed for containers that reference them by name.
    | Unused presets in this list are harmless.
    |
    | Output path:
    |   conversions/{original_filename}/{original_filename}_{preset_name}.{ext}
    |
    | Conditions (optional):
    |   Skip a preset entirely when any condition evaluates to false.
    |   All conditions in the array must pass for the preset to run.
    |
    |   Available properties:
    |     height          Video height in pixels          'height >= 720'
    |     width           Video width in pixels           'width > 1920'
    |     duration        Duration in seconds             'duration > 60'
    |     size            File size in bytes              'size > 10485760'
    |     codec           Video codec name                'codec != hevc'
    |     pix_fmt         Pixel format string             'pix_fmt = yuv420p'
    |     has_alpha       Boolean — transparent channel   'has_alpha = false'
    |
    |   Operators: >  <  >=  <=  =  ==  !=  in
    |   The 'in' operator takes a JSON array:   'codec in ["h264","hevc"]'
    |
    |   Examples:
    |     Only encode 1080p if the source is at least 1080p tall:
    |       'conditions' => ['height >= 1080']
    |
    |     Only run HLS for videos longer than 60 seconds:
    |       'conditions' => ['duration > 60']
    |
    |     Skip alpha presets for opaque videos:
    |       'conditions' => ['has_alpha = true']
    |
    |     Only encode WebM for non-alpha, ≥720p sources:
    |       'conditions' => ['has_alpha = false', 'height >= 720']
    |
    |   For complex logic, use a custom handler class instead:
    |   'condition_handler' => App\VideoConditions\MyCondition::class
    |
    */
    'presets' => [

        // ── AV1 / WebM ────────────────────────────────────────────────────────
        // Modern browsers: Chrome 70+, Firefox 67+, Edge 79+, Safari 17+ (macOS Sonoma / iOS 17).
        // Best quality-per-bit. Recommended primary format for all new projects.

        // 4K — only runs when source is at least 3840px wide (catches 16:9 and widescreen/cinemascope 4K)
        [
            'name'       => 'av1_4k',
            'extension'  => 'webm',
            'options'    => '-c:v libsvtav1 -preset 6 -crf 32 -vf scale=3840:-2 -c:a libopus',
            'conditions' => ['width >= 3840', 'has_alpha = false'],
        ],

        // 1440p — only runs when source is at least 1440p tall
        [
            'name'       => 'av1_1440p',
            'extension'  => 'webm',
            'options'    => '-c:v libsvtav1 -preset 6 -crf 33 -vf scale=-2:1440 -c:a libopus',
            'conditions' => ['height >= 1440', 'has_alpha = false'],
        ],

        // 1080p — only runs when source is at least 1080p tall
        [
            'name'       => 'av1_1080p',
            'extension'  => 'webm',
            'options'    => '-c:v libsvtav1 -preset 6 -crf 35 -vf scale=-2:1080 -c:a libopus',
            'conditions' => ['height >= 1080', 'has_alpha = false'],
        ],

        // 720p — general purpose; good default for most web video
        [
            'name'       => 'av1_720p',
            'extension'  => 'webm',
            'options'    => '-c:v libsvtav1 -preset 6 -crf 35 -vf scale=-2:720 -c:a libopus',
            'conditions' => ['has_alpha = false'],
        ],

        // 480p — mobile and slow connections
        [
            'name'       => 'av1_480p',
            'extension'  => 'webm',
            'options'    => '-c:v libsvtav1 -preset 6 -crf 38 -vf scale=-2:480 -c:a libopus',
            'conditions' => ['has_alpha = false'],
        ],


        // ── H.264 / MP4 ───────────────────────────────────────────────────────
        // Universal fallback: every browser and device since ~2010.
        // Required for Safari < 17, iOS < 17, and any browser that doesn't support AV1.

        // 4K — only runs when source is at least 3840px wide (catches 16:9 and widescreen/cinemascope 4K)
        [
            'name'       => 'mp4_4k',
            'extension'  => 'mp4',
            'options'    => '-c:v libx264 -preset medium -crf 20 -vf scale=3840:-2 -c:a aac -b:a 192k -movflags +faststart',
            'conditions' => ['width >= 3840', 'has_alpha = false'],
        ],

        // 1440p — only runs when source is at least 1440p tall
        [
            'name'       => 'mp4_1440p',
            'extension'  => 'mp4',
            'options'    => '-c:v libx264 -preset medium -crf 21 -vf scale=-2:1440 -c:a aac -b:a 160k -movflags +faststart',
            'conditions' => ['height >= 1440', 'has_alpha = false'],
        ],

        // 1080p — only runs when source is at least 1080p tall
        [
            'name'       => 'mp4_1080p',
            'extension'  => 'mp4',
            'options'    => '-c:v libx264 -preset medium -crf 23 -vf scale=-2:1080 -c:a aac -b:a 128k -movflags +faststart',
            'conditions' => ['height >= 1080', 'has_alpha = false'],
        ],

        // 720p — general purpose fallback
        [
            'name'       => 'mp4_720p',
            'extension'  => 'mp4',
            'options'    => '-c:v libx264 -preset medium -crf 23 -vf scale=-2:720 -c:a aac -b:a 128k -movflags +faststart',
            'conditions' => ['has_alpha = false'],
        ],

        // 480p — mobile and slow connections
        [
            'name'       => 'mp4_480p',
            'extension'  => 'mp4',
            'options'    => '-c:v libx264 -preset medium -crf 25 -vf scale=-2:480 -c:a aac -b:a 96k -movflags +faststart',
            'conditions' => ['has_alpha = false'],
        ],


        // ── Alpha / Transparency ──────────────────────────────────────────────
        // Use BOTH presets together for full browser coverage of transparent video.
        // The tag automatically renders alpha sources when any alpha_ preset is present,
        // suppressing non-alpha sources.

        // Safari / iOS 13+ — HEVC with alpha channel (hvc1 tag required for Safari)
        [
            'name'       => 'alpha_mp4_hevc',
            'extension'  => 'mp4',
            'options'    => '-c:v libx265 -crf 20 -pix_fmt yuva420p -tag:v hvc1 -movflags +faststart',
            'conditions' => ['has_alpha = true'],
        ],

        // Chrome / Firefox / Edge — AV1 with alpha channel in WebM container
        [
            'name'       => 'alpha_webm_av1',
            'extension'  => 'webm',
            'options'    => '-c:v libsvtav1 -preset 6 -crf 30 -b:v 0 -pix_fmt yuva420p -c:a libopus',
            'conditions' => ['has_alpha = true'],
        ],


        // ── HLS Adaptive Streaming ────────────────────────────────────────────
        // Recommended for long-form content (talks, courses, interviews).
        // Requires hls.js for Chrome/Firefox/Edge — Safari plays natively.
        // Use the `hls` param on the tag: {{ video :asset="field" hls controls }}
        // Add a duration condition to skip HLS for short clips: 'duration > 60'
        // [
        //     'name'             => 'hls_adaptive',
        //     'type'             => 'hls',
        //     'segment_duration' => 6,
        //     'streams'          => [
        //         ['width' => 1920, 'height' => 1080, 'bitrate' => 3000, 'audio_bitrate' => 128],
        //         ['width' => 1280, 'height' => 720,  'bitrate' => 1500, 'audio_bitrate' => 128],
        //         ['width' => 854,  'height' => 480,  'bitrate' => 800,  'audio_bitrate' => 96],
        //     ],
        //     'conditions'       => ['has_alpha = false'],
        // ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Blade Component Name
    |--------------------------------------------------------------------------
    |
    | The name used to register the <x-video> Blade component. The component
    | works in both Blade and Antlers templates. Change this if you already
    | have a component named "video" in your project, or set to false/null
    | to disable the component entirely.
    |
    | Default: 'video'  →  <x-video :asset="$field" controls autoplay />
    | Custom:  'my-vid' →  <x-my-vid :asset="$field" controls autoplay />
    |
    */

    'blade_component' => 'video',

];
