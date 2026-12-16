<?php

namespace App\Filament\Pages;

use App\Actions\Engagement\SaveEngagementChallengeAction;
use App\Exceptions\Engagement\CannotManageEngagementException;
use App\Filament\Pages\Concerns\ChangesEngagement;
use App\Filament\Support\AdminNavigationGroup;
use App\Models\EngagementChallenge;
use App\Models\EngagementChallengeEntry;
use Carbon\CarbonImmutable;
use Filament\Pages\Page;
use Filament\Support\Enums\Width;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\On;
use UnitEnum;

/**
 * Engagement → Challenges (docs/admin/engagement.md, "Challenges"): every
 * challenge — when it runs, its prize, how many joined against its seats, did
 * it, and its prizes given or waiting — and a new one, made as a draft.
 */
final class EngagementChallengesPage extends Page
{
    use ChangesEngagement;

    protected string $view = 'filament.pages.engagement-challenges';

    // A screen drawn in Admin v2 brings its own header band and gutter.
    protected Width|string|null $maxContentWidth = 'rg-admin-main';

    protected static string|UnitEnum|null $navigationGroup = AdminNavigationGroup::ENGAGEMENT;

    protected static ?string $navigationLabel = 'Challenges';

    protected static ?string $title = 'Challenges';

    protected static ?string $slug = 'engagement/challenges';

    protected static ?int $navigationSort = 46;

    public static function canAccess(): bool
    {
        return Gate::allows('manage-engagement');
    }

    /** The list's item stays the one in the navigation, and in the breadcrumb, on a challenge's own page. */
    public static function getNavigationItemActiveRoutePattern(): array
    {
        return [self::getRouteName(), EngagementChallengePage::getRouteName()];
    }

    /** A new challenge, from the top bar's Create challenge: a draft, opened. */
    #[On('create-challenge')]
    public function create(): void
    {
        try {
            $challenge = app(SaveEngagementChallengeAction::class)->create($this->engagementAdmin());
        } catch (CannotManageEngagementException $exception) {
            $this->refused($exception);

            return;
        }

        $this->redirect(EngagementChallengePage::getUrl(['challenge' => $challenge->key]));
    }

    /** What a challenge's status says now: a live one before it opens is scheduled, past its closing it is closed. */
    public static function stage(EngagementChallenge $challenge, CarbonImmutable $now): string
    {
        return match (true) {
            $challenge->status !== EngagementChallenge::LIVE => $challenge->status,
            $challenge->opens_at !== null && $challenge->opens_at->gt($now) => 'scheduled',
            $challenge->closes_at !== null && $challenge->closes_at->lte($now) => 'closed',
            default => EngagementChallenge::LIVE,
        };
    }

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        $now = CarbonImmutable::now();
        $challenges = EngagementChallenge::query()
            ->withCount([
                'entries as joined' => fn ($query) => $query->whereNotNull('joined_at'),
                // Its seats are held by those doing its tasks and those whose prize is given or waiting — never by
                // everyone who ever joined, out of time and refused too, who left room for others.
                'entries as seated' => fn ($query) => $query->seated(),
                'entries as completed' => fn ($query) => $query->whereNotNull('completed_at'),
                'entries as prized' => fn ($query) => $query->whereIn('prize', EngagementChallengeEntry::CLAIMED),
                'codes as given_away' => fn ($query) => $query->givenAway(),
            ])
            ->orderByDesc('opens_at')->orderByDesc('id')->get();

        return [
            'rows' => $challenges->map(fn (EngagementChallenge $challenge): array => [
                'name' => $challenge->name,
                'href' => EngagementChallengePage::getUrl(['challenge' => $challenge->key]),
                'when' => ($challenge->opens_at?->format('j M Y') ?? 'Not set').' to '.($challenge->closes_at?->format('j M Y') ?? 'no end').' · '.$challenge->days.' '.($challenge->days === 1 ? 'day' : 'days').' each',
                'prize' => $challenge->prizes > 0 ? number_format($challenge->prizes).' × '.($challenge->prize ?? 'a prize not named yet') : 'No prize',
                'joined' => (int) $challenge->getAttribute('joined'),
                'seats' => $challenge->seats(),
                'seated' => (int) $challenge->getAttribute('seated'),
                'completed' => (int) $challenge->getAttribute('completed'),
                // A prize given to an account since deleted among them (EngagementChallenge::claimedPrizes()).
                'prized' => (int) $challenge->getAttribute('prized') + (int) $challenge->getAttribute('given_away'),
                'stage' => self::stage($challenge, $now),
            ])->all(),
            'live' => $challenges->filter(fn (EngagementChallenge $challenge): bool => self::stage($challenge, $now) === EngagementChallenge::LIVE)->count(),
            'waiting' => EngagementChallengeEntry::query()->where('prize', EngagementChallengeEntry::IN_REVIEW)->count(),
        ];
    }
}
