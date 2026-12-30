<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\MediaEmbeds\Podcasts\HealthTalk;

/**
 * A featured speaker as an item page names them (UAMS-Web/uams-statamic-archive#1803).
 *
 * The name is kept exactly as the source spells it, credentials and missing
 * periods included (`Casey Holt, M.D`), because it is the key a speaker
 * mapping row matches on.
 */
final readonly class HealthTalkSpeaker
{
    /**
     * @param  string  $name  Raw speaker string from the item page
     * @param  string|null  $providerSlug  The `uamshealth.com/provider/<slug>/` slug the page links for this speaker, if any
     * @param  string|null  $guestName  The same speaker as the player's guest list spells them, `Last, First`, when the two could be paired (UAMS-Web/aether-media-embeds#70)
     */
    public function __construct(
        public string $name,
        public ?string $providerSlug,
        public ?string $guestName = null
    ) {}
}
