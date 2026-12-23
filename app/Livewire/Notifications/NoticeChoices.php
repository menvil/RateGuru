<?php

namespace App\Livewire\Notifications;

use App\Actions\Users\SetNoticeChoiceAction;
use App\Enums\NoticeKind;
use App\Models\User;
use App\Support\Engagement\EngagementOnSite;
use App\Support\Settings\ProjectSettingsManager;
use Illuminate\Contracts\View\View;
use Livewire\Component;

/**
 * What a member's bell tells them of (docs/architecture/notifications.md, "Choices"): a switch for each kind, kept as
 * it is turned. On the Notifications page, for members alone.
 */
final class NoticeChoices extends Component
{
    /** Whether the last change was written, for the page to say so. */
    public bool $saved = false;

    public function choose(mixed $kind, mixed $wanted): void
    {
        $this->saved = false;
        $chosen = is_string($kind) ? NoticeKind::tryFrom($kind) : null;
        $member = auth()->user();

        if ($chosen !== null && is_bool($wanted) && $member instanceof User && in_array($chosen, $this->offered($member), true)) {
            $this->saved = app(SetNoticeChoiceAction::class)->handle($member, $chosen, $wanted);
        }
    }

    public function render(): View
    {
        /** @var User $member */
        $member = auth()->user();

        return view('livewire.notifications.notice-choices', [
            'kinds' => collect($this->offered($member))->mapWithKeys(fn (NoticeKind $kind): array => [$kind->value => $member->wantsNotice($kind)])->all(),
        ]);
    }

    /**
     * The kinds the site has: none of following or of Engagement while they are off.
     *
     * @return list<NoticeKind>
     */
    private function offered(User $member): array
    {
        $follows = app(ProjectSettingsManager::class)->featureEnabled('show_follow_buttons');
        $engagement = app(EngagementOnSite::class)->isForMember($member);

        return array_values(array_filter(NoticeKind::cases(), fn (NoticeKind $kind): bool => match ($kind) {
            NoticeKind::Followers, NoticeKind::FollowedPosts => $follows,
            NoticeKind::Engagement => $engagement,
            default => true,
        }));
    }
}
