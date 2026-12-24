<?php

declare(strict_types=1);

use UAMSWeb\Aether\MediaEmbeds\Rules\BoxSharedStaticAudioUrl;

covers(BoxSharedStaticAudioUrl::class);

const AUDIO_MUTATE_BOX_MP3 = 'https://app.box.com/shared/static/1mmqmafq8s8mmnlml2h6c0z5yqm67ara.mp3';
const AUDIO_MUTATE_BOX_MP4 = 'https://app.box.com/shared/static/1mmqmafq8s8mmnlml2h6c0z5yqm67ara.mp4';

/**
 * @covers \UAMSWeb\Aether\MediaEmbeds\Rules\BoxSharedStaticAudioUrl
 *
 * @command  vendor/bin/pest tests/Integration/Rules/BoxSharedStaticAudioUrlMutationTest.php
 */
function audioMutateRuleFails(string $value): bool
{
    $failed = false;

    (new BoxSharedStaticAudioUrl)->validate(
        'url',
        $value,
        function () use (&$failed): void {
            $failed = true;
        },
    );

    return $failed;
}

it('accepts a Box shared-static audio URL', function (): void {
    expect(audioMutateRuleFails(AUDIO_MUTATE_BOX_MP3))->toBeFalse();
});

it('rejects a Box shared-static video URL', function (): void {
    expect(audioMutateRuleFails(AUDIO_MUTATE_BOX_MP4))->toBeTrue();
});

it('rejects a non-Box URL', function (): void {
    expect(audioMutateRuleFails('https://example.com/file.mp3'))->toBeTrue();
});
