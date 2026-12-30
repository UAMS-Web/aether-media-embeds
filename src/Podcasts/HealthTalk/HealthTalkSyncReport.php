<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\MediaEmbeds\Podcasts\HealthTalk;

use Carbon\CarbonImmutable;

/**
 * What one UAMS Health Talk sync run did (UAMS-Web/uams-statamic-archive#1803).
 *
 * The command prints it, and the dashboard widget reads its cached array form,
 * so the widget never fetches the feed inside a request.
 */
final class HealthTalkSyncReport
{
    /**
     * Source ids of entries created this run.
     *
     * @var list<string>
     */
    public array $created = [];

    /**
     * Source ids of entries whose feed-owned fields were rewritten this run.
     *
     * @var list<string>
     */
    public array $updated = [];

    /**
     * Source ids of entries withdrawn from the feed and unpublished this run.
     *
     * @var list<string>
     */
    public array $unpublished = [];

    /**
     * Source ids of withdrawn entries that returned to the feed and were re-published.
     *
     * @var list<string>
     */
    public array $republished = [];

    /**
     * Episodes not imported because a speaker is unresolved, as source id to those speakers.
     *
     * @var array<string, list<string>>
     */
    public array $deferred = [];

    /**
     * Existing entries that kept their previous guests because a new speaker is unresolved, as source id to those speakers.
     *
     * @var array<string, list<string>>
     */
    public array $heldCredits = [];

    /**
     * Item pages that could not be fetched, as source id to the reason.
     *
     * @var array<string, string>
     */
    public array $pageErrors = [];

    /**
     * Source ids of episodes whose guest-list names could not be paired with
     * their speakers, which therefore have none (UAMS-Web/aether-media-embeds#70).
     *
     * @var list<string>
     */
    public array $unpairedGuests = [];

    /**
     * How many mapping rows this run added for newly seen speakers.
     */
    // A property default is never a covered line, so the mutation runner skips it as uncovered.
    // Applied by hand, 1 and -1 each fail `reads a new report as completed with nothing done`.
    // @pest-mutate-ignore: DecrementInteger, IncrementInteger
    public int $mappingRowsAdded = 0;

    /**
     * How many episodes the feed carried.
     */
    // A property default is never a covered line, so the mutation runner skips it as uncovered.
    // Applied by hand, 1 and -1 each fail `reads a new report as completed with nothing done`.
    // @pest-mutate-ignore: DecrementInteger, IncrementInteger
    public int $feedItems = 0;

    /**
     * Why the run changed nothing, when it did not complete.
     */
    public ?string $aborted = null;

    /**
     * @param  CarbonImmutable  $ranAt  When the run started
     */
    public function __construct(
        public readonly CarbonImmutable $ranAt
    ) {}

    /**
     * Whether the run completed without a whole-run failure.
     */
    public function completed(): bool
    {
        return $this->aborted === null;
    }

    /**
     * The distinct unresolved speaker strings behind every deferred episode or held credit.
     *
     * @return list<string>
     */
    public function unresolvedSpeakers(): array
    {
        $names = [];

        foreach ([$this->deferred, $this->heldCredits] as $episodes) {
            foreach ($episodes as $speakers) {
                foreach ($speakers as $speaker) {
                    $names[$speaker] = $speaker;
                }
            }
        }

        return \array_values($names);
    }

    /**
     * The report as a serializable array, the form cached for the widget.
     *
     * @return array{ran_at: string, completed: bool, aborted: string|null, feed_items: int, created: list<string>, updated: list<string>, unpublished: list<string>, republished: list<string>, deferred: array<string, list<string>>, held_credits: array<string, list<string>>, page_errors: array<string, string>, unpaired_guests: list<string>, mapping_rows_added: int}
     */
    public function toArray(): array
    {
        return [
            'ran_at' => $this->ranAt->toIso8601String(),
            'completed' => $this->completed(),
            'aborted' => $this->aborted,
            'feed_items' => $this->feedItems,
            'created' => $this->created,
            'updated' => $this->updated,
            'unpublished' => $this->unpublished,
            'republished' => $this->republished,
            'deferred' => $this->deferred,
            'held_credits' => $this->heldCredits,
            'page_errors' => $this->pageErrors,
            'unpaired_guests' => $this->unpairedGuests,
            'mapping_rows_added' => $this->mappingRowsAdded,
        ];
    }
}
