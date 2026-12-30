<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\MediaEmbeds\Podcasts\HealthTalk;

/**
 * What one episode's public item page supplies beyond the feed (UAMS-Web/uams-statamic-archive#1803).
 */
final readonly class HealthTalkItemPage
{
    /**
     * A name suffix, which is not the last name it follows.
     */
    private const string SUFFIX = '/^(?:jr\.?|sr\.?|ii|iii|iv)$/iu';

    /**
     * @param  list<HealthTalkSpeaker>  $speakers  Featured speakers, in page order
     * @param  string|null  $transcriptHtml  The rendered transcript's HTML, or null when the page has none
     * @param  bool  $guestNamesRead  Whether the episode's guest-list names were read, paired or not
     */
    public function __construct(
        public array $speakers,
        public ?string $transcriptHtml,
        public bool $guestNamesRead = false
    ) {}

    /**
     * This page with each speaker given the guest-list name at its position, or
     * null when the lists cannot be paired: they differ in length, or a pair
     * does not share a last name (UAMS-Web/aether-media-embeds#70).
     *
     * @param  list<string>  $guestNames  `Last, First` names, in the order the episode lists them
     */
    public function withGuestNames(
        array $guestNames
    ): ?self {
        if (\count($guestNames) !== \count($this->speakers)) {
            return null;
        }

        $speakers = [];

        foreach ($this->speakers as $index => $speaker) {
            $guestName = $guestNames[$index];
            $last = self::nameWords($guestName);

            if ($last === [] || \array_slice(self::nameWords($speaker->name), -\count($last)) !== $last) {
                return null;
            }

            $speakers[] = new HealthTalkSpeaker($speaker->name, $speaker->providerSlug, $guestName);
        }

        return new self($speakers, $this->transcriptHtml, true);
    }

    /**
     * The words before a name's first comma, lowercased, without a trailing suffix.
     *
     * @return list<string>
     */
    private static function nameWords(
        string $name
    ): array {
        $words = \preg_split('/\s+/u', \mb_strtolower(\explode(',', $name)[0]), flags: PREG_SPLIT_NO_EMPTY) ?: [];

        while ($words !== [] && \preg_match(self::SUFFIX, $words[\count($words) - 1]) === 1) {
            \array_pop($words);
        }

        return $words;
    }
}
