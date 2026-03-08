<?php

use Eminos\StatamicVideoTools\Jobs\GenerateTranscriptionJob;
use Mockery as m;

// ---------------------------------------------------------------------------
// Helpers
// ---------------------------------------------------------------------------

/**
 * Call a private method on an object via reflection.
 */
function callPrivate(object $obj, string $method, array $args = []): mixed
{
    $ref = new ReflectionMethod($obj, $method);
    $ref->setAccessible(true);

    return $ref->invoke($obj, ...$args);
}

function makeAsset(array $meta = []): \Statamic\Assets\Asset
{
    $asset = m::mock(\Statamic\Assets\Asset::class);
    $asset->shouldReceive('get')->andReturnUsing(function (string $key) use ($meta) {
        return $meta[$key] ?? null;
    });

    return $asset;
}

// ---------------------------------------------------------------------------
// applySubstitutions
// ---------------------------------------------------------------------------

describe('applySubstitutions', function () {
    it('returns content unchanged when no substitutions configured', function () {
        config(['video-tools.transcription.substitutions' => []]);

        $job     = new GenerateTranscriptionJob('assets::test.mp4');
        $content = 'Pellin is a great platform.';

        expect(callPrivate($job, 'applySubstitutions', [$content]))->toBe($content);
    });

    it('replaces a known misspelling with the correct spelling', function () {
        config(['video-tools.transcription.substitutions' => [
            'Pelion' => ['Pellin'],
        ]]);

        $job    = new GenerateTranscriptionJob('assets::test.mp4');
        $result = callPrivate($job, 'applySubstitutions', ['Welcome to Pellin.']);

        expect($result)->toBe('Welcome to Pelion.');
    });

    it('replaces multiple misspellings of the same word', function () {
        config(['video-tools.transcription.substitutions' => [
            'Pelion' => ['Pellin', 'Pelean', 'Pellion'],
        ]]);

        $job = new GenerateTranscriptionJob('assets::test.mp4');

        expect(callPrivate($job, 'applySubstitutions', ['Pellin here and Pelean there and Pellion again.']))
            ->toBe('Pelion here and Pelion there and Pelion again.');
    });

    it('is case-insensitive', function () {
        config(['video-tools.transcription.substitutions' => [
            'Pelion' => ['pellin'],
        ]]);

        $job = new GenerateTranscriptionJob('assets::test.mp4');

        expect(callPrivate($job, 'applySubstitutions', ['pellin, PELLIN, Pellin']))
            ->toBe('Pelion, Pelion, Pelion');
    });

    it('does not replace partial word matches', function () {
        config(['video-tools.transcription.substitutions' => [
            'ion' => ['lin'],
        ]]);

        $job    = new GenerateTranscriptionJob('assets::test.mp4');
        $result = callPrivate($job, 'applySubstitutions', ['Wellington billion']);

        // 'lin' appears inside 'Wellington' and 'billion' — whole-word match should NOT fire
        expect($result)->toBe('Wellington billion');
    });

    it('handles multiple correction entries', function () {
        config(['video-tools.transcription.substitutions' => [
            'Pelion'   => ['Pellin'],
            'Statamic' => ['Statamik'],
        ]]);

        $job    = new GenerateTranscriptionJob('assets::test.mp4');
        $result = callPrivate($job, 'applySubstitutions', ['Pellin and Statamik are great.']);

        expect($result)->toBe('Pelion and Statamic are great.');
    });

    it('accepts a scalar string instead of an array for misspellings', function () {
        config(['video-tools.transcription.substitutions' => [
            'Pelion' => 'Pellin', // not wrapped in array
        ]]);

        $job    = new GenerateTranscriptionJob('assets::test.mp4');
        $result = callPrivate($job, 'applySubstitutions', ['Pellin rocks']);

        expect($result)->toBe('Pelion rocks');
    });
});

// ---------------------------------------------------------------------------
// resolvePrompt — prompt_fields (asset field auto-inclusion)
// ---------------------------------------------------------------------------

describe('resolvePrompt prompt_fields', function () {
    it('includes asset alt text in the prompt when prompt_fields contains alt', function () {
        config([
            'video-tools.transcription.prompt'        => '',
            'video-tools.transcription.prompt_fields' => ['alt'],
        ]);

        $asset = makeAsset(['alt' => 'Pelion brand video']);
        $job   = new GenerateTranscriptionJob('assets::test.mp4');

        expect(callPrivate($job, 'resolvePrompt', [$asset]))->toBe('Pelion brand video');
    });

    it('returns empty string when prompt_fields is empty and no other prompt set', function () {
        config([
            'video-tools.transcription.prompt'        => '',
            'video-tools.transcription.prompt_fields' => [],
        ]);

        $asset = makeAsset(['alt' => 'Pelion brand video']);
        $job   = new GenerateTranscriptionJob('assets::test.mp4');

        expect(callPrivate($job, 'resolvePrompt', [$asset]))->toBe('');
    });

    it('combines asset field and global prompt without duplicates', function () {
        config([
            'video-tools.transcription.prompt'        => 'BrandXYZ',
            'video-tools.transcription.prompt_fields' => ['alt'],
        ]);

        $asset = makeAsset(['alt' => 'Pelion brand video']);
        $job   = new GenerateTranscriptionJob('assets::test.mp4');

        $result = callPrivate($job, 'resolvePrompt', [$asset]);

        expect($result)->toBe('Pelion brand video, BrandXYZ');
    });

    it('field-level prompt takes priority and is included', function () {
        config([
            'video-tools.transcription.prompt'        => 'GlobalPrompt',
            'video-tools.transcription.prompt_fields' => ['alt'],
        ]);

        $asset = makeAsset(['alt' => 'Alt text']);
        $job   = new GenerateTranscriptionJob('assets::test.mp4', false, 'FieldPrompt');

        $result = callPrivate($job, 'resolvePrompt', [$asset]);

        expect($result)->toContain('Alt text');
        expect($result)->toContain('FieldPrompt');
        expect($result)->toContain('GlobalPrompt');
    });

    it('skips empty asset field values', function () {
        config([
            'video-tools.transcription.prompt'        => 'Global',
            'video-tools.transcription.prompt_fields' => ['alt'],
        ]);

        $asset = makeAsset(['alt' => '']); // empty alt
        $job   = new GenerateTranscriptionJob('assets::test.mp4');

        expect(callPrivate($job, 'resolvePrompt', [$asset]))->toBe('Global');
    });
});

// ---------------------------------------------------------------------------
// resolvePrompt — PromptResolver class
// ---------------------------------------------------------------------------

describe('resolvePrompt PromptResolver class', function () {
    it('instantiates and calls a PromptResolver class', function () {
        $resolver = new class implements \Eminos\StatamicVideoTools\Contracts\PromptResolver {
            public function resolve(\Statamic\Assets\Asset $asset): string
            {
                return 'resolved-from-class';
            }
        };

        $resolverClass = get_class($resolver);
        app()->instance($resolverClass, $resolver);

        config([
            'video-tools.transcription.prompt'        => $resolverClass,
            'video-tools.transcription.prompt_fields' => [],
        ]);

        $asset = makeAsset();
        $job   = new GenerateTranscriptionJob('assets::test.mp4');

        expect(callPrivate($job, 'resolvePrompt', [$asset]))->toBe('resolved-from-class');
    });
});
