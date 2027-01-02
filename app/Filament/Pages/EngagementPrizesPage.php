<?php

namespace App\Filament\Pages;

use App\Actions\Engagement\DecideChallengePrizeAction;
use App\Exceptions\Engagement\CannotManageEngagementException;
use App\Filament\Pages\Concerns\ChangesEngagement;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Filament\Support\AdminNavigationGroup;
use App\Models\EngagementChallengeCode;
use App\Models\EngagementChallengeEntry;
use App\Queries\Engagement\ChallengeRiskQuery;
use Carbon\CarbonImmutable;
use Filament\Pages\Page;
use Filament\Support\Enums\Width;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use UnitEnum;

/**
 * Engagement → Prizes (docs/admin/engagement.md, "Challenges"): the challenge
 * prizes waiting for a check — each member, their challenge and country, how
 * long it waits, and what to weigh before giving it — given with a code, or
 * refused with a reason; and the log of those given and refused, by whom and
 * when.
 */
final class EngagementPrizesPage extends Page
{
    use ChangesEngagement;

    /** The tabs, by their state. */
    public const array TABS = ['review' => 'Waiting', 'approved' => 'Given', 'rejected' => 'Refused'];

    /** The most rows a tab shows: the oldest waiting first, the latest decided first. */
    public const int ROWS = 100;

    protected string $view = 'filament.pages.engagement-prizes';

    // A screen drawn in Admin v2 brings its own header band and gutter.
    protected Width|string|null $maxContentWidth = 'rg-admin-main';

    protected static string|UnitEnum|null $navigationGroup = AdminNavigationGroup::ENGAGEMENT;

    protected static ?string $navigationLabel = 'Prizes';

    protected static ?string $title = 'Prizes';

    protected static ?string $slug = 'engagement/prizes';

    protected static ?int $navigationSort = 47;

    /** The tab shown, in the address. Typed loosely: anything else shows the prizes waiting. */
    #[Url(except: 'review')]
    public mixed $tab = 'review';

    /** The entry whose prize is being decided, and how: give or refuse. */
    #[Locked]
    public ?int $deciding = null;

    #[Locked]
    public string $decision = '';

    /** A code typed to give in place of the next loaded one. */
    public string $code = '';

    public string $reason = '';

    public static function canAccess(): bool
    {
        return Gate::allows('manage-engagement');
    }

    public function mount(): void
    {
        $this->updatedTab();
    }

    public function updatedTab(): void
    {
        $this->tab = is_string($this->tab) && array_key_exists($this->tab, self::TABS) ? $this->tab : 'review';
    }

    /** A waiting prize opened to give or to refuse. */
    public function decide(int $entry, string $decision): void
    {
        if (! in_array($decision, ['give', 'refuse'], true) || ! EngagementChallengeEntry::query()->whereKey($entry)->where('prize', EngagementChallengeEntry::IN_REVIEW)->exists()) {
            return;
        }

        $this->deciding = $entry;
        $this->decision = $decision;
        $this->code = '';
        $this->reason = '';
        $this->resetErrorBag();
    }

    public function closeDecision(): void
    {
        $this->deciding = null;
        $this->decision = '';
    }

    public function confirmDecision(): void
    {
        $entry = $this->deciding === null ? null : EngagementChallengeEntry::query()->find($this->deciding);

        if ($entry === null) {
            $this->closeDecision();

            return;
        }

        try {
            $this->decision === 'give'
                ? app(DecideChallengePrizeAction::class)->give($this->engagementAdmin(), $entry, $this->code)
                : app(DecideChallengePrizeAction::class)->refuse($this->engagementAdmin(), $entry, $this->reason);
        } catch (CannotManageEngagementException $exception) {
            if ($exception->isNotAllowed()) {
                $this->refused($exception);

                return;
            }

            $this->addError('decision', $exception->getMessage());

            return;
        }

        $this->dispatch('rg-admin-toast', message: $this->decision === 'give' ? 'Prize given.' : 'Prize refused: it goes back to the challenge.', tone: 'success');
        $this->closeDecision();
    }

    /**
     * What to weigh for each prize waiting: held a few minutes an entry, as it reads the members' browsers and visits and
     * the page draws on every click — those not held read together.
     *
     * @param  list<EngagementChallengeEntry>  $entries
     * @return array<int, array{level: string, factors: list<string>}> by entry id
     */
    private static function risks(array $entries, CarbonImmutable $now): array
    {
        $risks = [];
        $unknown = [];

        foreach ($entries as $entry) {
            $held = self::riskHeld(Cache::get("engagement.prize_risk.{$entry->id}"));

            if ($held !== null) {
                $risks[(int) $entry->id] = $held;
            } else {
                $unknown[] = $entry;
            }
        }

        foreach (app(ChallengeRiskQuery::class)->ofMany($unknown, $now) as $id => $risk) {
            Cache::put("engagement.prize_risk.{$id}", $risk, 300);
            $risks[$id] = $risk;
        }

        return $risks;
    }

    /** @return array{level: string, factors: list<string>}|null a risk as it is held, or none for anything else */
    private static function riskHeld(mixed $held): ?array
    {
        return is_array($held) && is_string($held['level'] ?? null) && is_array($held['factors'] ?? null)
            ? ['level' => $held['level'], 'factors' => array_values(array_filter($held['factors'], is_string(...)))]
            : null;
    }

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        $now = CarbonImmutable::now();
        $entries = EngagementChallengeEntry::query()->with(['challenge', 'user', 'decidedBy'])->where('prize', $this->tab)
            ->when($this->tab === EngagementChallengeEntry::IN_REVIEW, fn ($query) => $query->orderBy('completed_at')->orderBy('id'), fn ($query) => $query->orderByDesc('decided_at')->orderByDesc('id'))
            ->limit(self::ROWS)->get();
        $deciding = $this->deciding === null ? null : EngagementChallengeEntry::query()->with(['challenge', 'user'])->find($this->deciding);
        $risks = $this->tab === EngagementChallengeEntry::IN_REVIEW ? self::risks(array_values($entries->all()), $now) : [];

        return [
            'tabs' => collect(self::TABS)->map(fn (string $label, string $tab): array => [
                'id' => $tab,
                'label' => $label,
                'count' => EngagementChallengeEntry::query()->where('prize', $tab)->count(),
                'href' => self::getUrl($tab === 'review' ? [] : ['tab' => $tab]),
                'attributes' => ['x-on:click' => "if (! (\$event.metaKey || \$event.ctrlKey || \$event.shiftKey || \$event.altKey)) { \$event.preventDefault(); \$wire.\$set('tab', '{$tab}') }"],
            ])->values()->all(),
            'rows' => $entries->map(fn (EngagementChallengeEntry $entry): array => [
                'id' => (int) $entry->id,
                'member' => (string) $entry->user->username,
                'memberUrl' => ListUsers::getUrl(['user' => $entry->user_id]),
                'country' => $entry->user->signup_country ?? '—',
                'challenge' => $entry->challenge->name,
                'challengeUrl' => EngagementChallengePage::getUrl(['challenge' => $entry->challenge->key]),
                'prize' => $entry->challenge->prize ?? 'A prize',
                'done' => $entry->completed_at?->format('j M Y, H:i') ?? '—',
                'waiting' => $entry->completed_at === null ? '—' : $entry->completed_at->diffForHumans($now, ['parts' => 1, 'syntax' => CarbonImmutable::DIFF_ABSOLUTE]),
                'risk' => $risks[(int) $entry->id] ?? null,
                'decided' => $entry->decided_at === null ? null : $entry->decided_at->format('j M Y, H:i').' by '.($entry->decided_by_user_id === null ? 'an administrator no longer here' : $entry->decidedBy->name),
                'reason' => $entry->decision_reason,
            ])->all(),
            'decidingPrize' => $deciding === null ? null : [
                'member' => (string) $deciding->user->username,
                'challenge' => $deciding->challenge->name,
                'prize' => $deciding->challenge->prize ?? 'A prize',
                'codesLeft' => EngagementChallengeCode::query()->where('challenge_id', $deciding->challenge_id)->whereNull('given_at')->count(),
            ],
        ];
    }
}
