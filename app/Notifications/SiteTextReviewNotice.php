<?php

namespace App\Notifications;

use App\Models\SiteTextSuggestion;
use Illuminate\Notifications\Notification;

/**
 * Tells whoever suggested a change to the site's own text — or asked about a
 * line — what became of it: accepted, not accepted, answered, or on the site.
 * Shown in the admin panel's Translation notices, never in the site's bell:
 * it is about the administration's work, in the administration's English.
 * An acceptance taken back takes its notice with it; one replaced by another
 * change, or a change on the site reverted, is told too. Deleted with the
 * suggestions, 12 months on (translations:purge-reviews).
 *
 * Stored as what happened, to which line, in which language, never as a
 * sentence: the panel says it when it is read.
 */
final class SiteTextReviewNotice extends Notification
{
    public const string ACCEPTED = 'accepted';

    public const string REJECTED = 'rejected';

    public const string ANSWERED = 'answered';

    public const string LIVE = 'live';

    /** An accepted change closed because another change to its line was accepted instead. */
    public const string REPLACED = 'replaced';

    /** A change on the site taken back by an administrator, the line to read as before. */
    public const string REVERTED = 'reverted';

    /** $reverse: for REVERTED, the accepted change that puts the line back, which an Undo accept takes the notice back with. */
    public function __construct(
        public readonly SiteTextSuggestion $suggestion,
        public readonly string $event,
        public readonly ?int $reverse = null,
        public readonly ?string $decision = null,
    ) {}

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        return [
            'event' => $this->event,
            'suggestion_id' => $this->suggestion->id,
            'kind' => $this->suggestion->kind->value,
            'key' => $this->suggestion->key,
            'locale' => $this->suggestion->locale,
            'reverse_id' => $this->reverse,
            // Which decision it tells of, so it is told once.
            'decision' => $this->decision,
            // Why it was not accepted, or the answer: the administrator's words, read with the notice.
            'reason' => match ($this->event) {
                self::REJECTED => $this->suggestion->reason,
                self::ANSWERED => $this->suggestion->answer,
                default => null,
            },
        ];
    }
}
