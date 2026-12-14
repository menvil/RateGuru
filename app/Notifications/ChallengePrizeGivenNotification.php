<?php

namespace App\Notifications;

use App\Models\EngagementChallenge;
use App\Models\EngagementChallengeEntry;
use App\Support\Engagement\EngagementOnSite;
use App\Support\Settings\ProjectSettingsManager;
use App\Support\Translations\TranslatableField;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\HtmlString;

/**
 * A member's challenge prize given (docs/architecture/engagement.md,
 * "Challenges"): in the bell, the way to their journey, where its code is; and
 * by email, the code itself, in the member's language — the email even while
 * Engagement is off. Queued once the decision commits (DecideChallengePrizeAction).
 */
final class ChallengePrizeGivenNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public const string TYPE = 'challenge_prize_given';

    /** Inside the Redis queue's retry window, like every class the application queues. */
    public int $timeout = 80;

    public function __construct(public readonly int $challengeId) {}

    /**
     * The email always — a prize won is theirs, Engagement switched on or off — and the bell while members see it.
     *
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return app(EngagementOnSite::class)->isOn() ? ['database', 'mail'] : ['mail'];
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        return [
            'type' => self::TYPE,
            'challenge_id' => $this->challengeId,
            'message_key' => 'engagement.challenge_prize_given',
            'message_params' => [],
            'url' => route('account.journey'),
        ];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $siteName = app(ProjectSettingsManager::class)->current()->siteName();
        $challenge = EngagementChallenge::query()->find($this->challengeId);
        $code = EngagementChallengeEntry::query()->with('code')->where('challenge_id', $this->challengeId)->where('user_id', $notifiable->getKey())->first()?->code?->code;
        $name = $challenge === null ? '' : TranslatableField::resolve($challenge->name_translations, $challenge->name);

        $mail = (new MailMessage)
            ->subject(__('mail.challenge_prize.subject', ['site' => $siteName]))
            ->greeting(__('mail.fallback_greeting'))
            ->line(__('mail.challenge_prize.line', ['challenge' => $name]));

        // The code as it is, never read as Markdown: a block of HTML on a line of its own is passed through whole, where
        // text inside an inline tag is still read — so a code with * or _ in it is copied as written.
        if ($code !== null) {
            $mail->line(new HtmlString('<div style="font-size: 18px; font-weight: bold; word-break: break-all;">'.e($code).'</div>'));
        }

        return $mail->action(__('mail.challenge_prize.action'), route('account.journey'))
            ->salutation(__('mail.salutation', ['app' => $siteName]));
    }
}
