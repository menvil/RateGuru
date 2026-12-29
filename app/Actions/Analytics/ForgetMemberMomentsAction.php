<?php

namespace App\Actions\Analytics;

use App\Enums\AnalyticsStep;
use App\Models\AccountAttribution;
use App\Models\AnalyticsMoment;
use App\Queries\Analytics\AnalyticsMomentsQuery;
use App\Support\Analytics\AnalyticsVisitRow;
use App\Support\Analytics\VisitSteps;
use Illuminate\Database\Eloquent\Builder;

/**
 * What becomes of the moments of each step (analytics_moments) a member took
 * when the account goes. What the account did goes with one that never
 * confirmed; of a member who deletes theirs it stays, as somebody's no
 * browser leads to. What their visits recorded stays with the visits, each
 * whose it is without the account. Runs inside the caller's transaction,
 * once the browsers the account is known by are deleted
 * (account_browsers) and while its attribution still names the one it signed
 * up in.
 */
final class ForgetMemberMomentsAction
{
    /** Visits, sessions or rows named in one statement. */
    private const int BLOCK = 500;

    public function __construct(
        private readonly AnalyticsMomentsQuery $moments,
        private readonly IdentifyVisitorsAction $visitors,
    ) {}

    /** An account that never confirmed. */
    public function erase(int $userId): void
    {
        $number = AccountAttribution::query()->where('user_id', $userId)->lockForUpdate()->value('person_key');
        $number = $number === null ? NumberMembersAction::ofAccount($userId) : (int) $number;

        $this->steps($number)->delete();
        $this->releaseVisits($number);
    }

    /**
     * The medals and the streak of an account whose Engagement is forgotten
     * (ForgetAccountEngagementAction): deleted, never confirmed, or taken
     * back by the owner of its address from whoever created it.
     */
    public function forgetEngagement(int $userId): void
    {
        $number = AccountAttribution::query()->where('user_id', $userId)->value('person_key');

        AnalyticsMoment::query()
            ->where('person_key', $number === null ? NumberMembersAction::ofAccount($userId) : (int) $number)
            ->whereIn('step', AnalyticsStep::ofEngagement())
            ->delete();
    }

    /**
     * An account its member deleted. Its number changes everywhere it is
     * kept: to that of the new hash their browser was given, when theirs was
     * that browser's, so they stay one person with its visits; else to a
     * random one. Nothing they did names any more a visit that isn't that
     * person's — done on a browser another account is known by, or on another
     * of theirs — but for the visit the account itself stays credited to.
     *
     * @param  array<string, string>  $renamed  the new hash of each browser forgotten, by the old one (ForgetAccountBrowsersAction)
     */
    public function anonymize(int $userId, array $renamed): void
    {
        // Locked, so a refresh doesn't number it by the browser between here and that browser forgotten.
        $account = AccountAttribution::query()->where('user_id', $userId)->lockForUpdate()->first(['id', 'visitor_hash', 'person_key']);

        // Numbered the first time a moment of theirs was to be written: none is.
        if ($account !== null && $account->person_key === null) {
            return;
        }

        $old = $account->person_key ?? NumberMembersAction::ofAccount($userId);
        $this->releaseVisits($old);

        // The number of a member no sign-up is recorded of is their id's: it says nothing of a browser, and nothing else keeps it.
        $new = $old;

        if ($account !== null) {
            $browser = (string) $account->visitor_hash;
            $new = AnalyticsVisitRow::key(isset($renamed[$browser]) && AnalyticsVisitRow::key($browser) === $old ? $renamed[$browser] : hash('sha256', random_bytes(32)));
            $this->steps($old)->update(['person_key' => $new]);
            AccountAttribution::query()->whereKey($account->id)->toBase()->update(['person_key' => $new]);
        }

        $visits = AnalyticsMoment::query()->where('person_key', $new)->whereIn('step', AnalyticsStep::ofVisits());

        foreach (array_chunk($this->foreign($this->steps($new), $visits, 'session_id'), self::BLOCK) as $sessions) {
            $this->steps($new)->whereIn('session_id', $sessions)->update(['session_id' => null]);
        }

        foreach (array_chunk($this->foreign($this->steps($new)->whereNotIn('step', AnalyticsStep::ofAccounts()), $visits, 'visit_id'), self::BLOCK) as $ids) {
            $this->steps($new)->whereNotIn('step', AnalyticsStep::ofAccounts())->whereIn('visit_id', $ids)->update(['visit_id' => null]);
        }
    }

    /**
     * The moments the visits of the number given recorded, given to whoever
     * each visit is now: the browser, or another account known by it.
     */
    private function releaseVisits(int $number): void
    {
        $moments = fn (): Builder => AnalyticsMoment::query()->where('person_key', $number)->whereIn('step', AnalyticsStep::ofVisits());

        foreach (array_chunk(self::ids($moments(), 'visit_id'), self::BLOCK) as $ids) {
            $visits = $this->moments->visitsById($ids);
            $steps = [];

            foreach ($moments()->whereIn('visit_id', $ids)->toBase()->get(['visit_id', 'step', 'happened_at', 'session_id']) as $moment) {
                $visit = $visits[(int) $moment->visit_id];
                $steps[(int) $visit['id']][] = [
                    'step' => AnalyticsStep::from((string) $moment->step),
                    'at' => (int) $moment->happened_at,
                    'own' => (int) $moment->session_id === (int) ($visit['entry_visit_id'] ?? $visit['id']),
                ];
            }

            $last = array_filter(array_map(VisitSteps::lastOf(...), $steps));

            $visitsOf = [];

            foreach ($this->visitors->handle($visits, $last)['persons'] as $visit => $person) {
                $visitsOf[$person][] = $visit;
            }

            unset($visitsOf[$number]);

            foreach ($visitsOf as $person => $visits) {
                $moments()->whereIn('visit_id', $visits)->update(['person_key' => $person]);
            }
        }
    }

    /**
     * The visits or sessions the member's steps name that none of the
     * person's own visits do.
     *
     * @param  Builder<AnalyticsMoment>  $steps
     * @param  Builder<AnalyticsMoment>  $visits
     * @return list<int>
     */
    private function foreign(Builder $steps, Builder $visits, string $column): array
    {
        return array_values(array_diff(self::ids($steps, $column), self::ids($visits, $column)));
    }

    /**
     * @param  Builder<AnalyticsMoment>  $moments
     * @return list<int>
     */
    private static function ids(Builder $moments, string $column): array
    {
        return array_values((clone $moments)->whereNotNull($column)->distinct()->pluck($column)->map(fn (mixed $id): int => (int) $id)->all());
    }

    /** @return Builder<AnalyticsMoment> what the account of the number given did */
    private function steps(int $number): Builder
    {
        return AnalyticsMoment::query()->where('person_key', $number)->whereIn('step', AnalyticsStep::ofMembers());
    }
}
