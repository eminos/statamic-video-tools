<?php

namespace Eminos\StatamicVideoTools\Contracts;

use Statamic\Assets\Asset;

/**
 * Implement this interface to dynamically build a Whisper transcription prompt.
 *
 * Register your class in config/video-tools.php:
 *
 *   'transcription' => [
 *       'prompt' => \App\VideoTranscriptionPrompt::class,
 *   ],
 *
 * The resolve() method receives the asset being transcribed, so you can look up
 * related entries, custom fields, tags, or any other application data to
 * construct a context-aware prompt for better brand name / vocabulary recognition.
 *
 * Example:
 *
 *   class VideoTranscriptionPrompt implements PromptResolver
 *   {
 *       public function resolve(Asset $asset): string
 *       {
 *           // Fetch brand names from a globals set or collection
 *           $brands = GlobalSet::find('brand')?->inDefaultSite()?->get('names', []);
 *           return implode(', ', $brands);
 *       }
 *   }
 */
interface PromptResolver
{
    /**
     * Return the initial prompt string to pass to whisper.cpp via --prompt.
     *
     * The prompt biases transcription towards the vocabulary you provide.
     * Typical use: brand names, proper nouns, technical terms, speaker names.
     *
     * Return an empty string to skip the --prompt flag entirely.
     */
    public function resolve(Asset $asset): string;
}
