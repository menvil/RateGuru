<?php

namespace App\Actions\Analytics;

use App\Queries\Analytics\AnalyticsMomentsQuery;
use App\Support\Analytics\AnalyticsVisitRow;
use App\Support\Analytics\VisitSteps;

/**
 * Whose each visit is, by the number Analytics knows a person by: the latest
 * account its browser signed up or signed in with by the time the visit's
 * session was last seen — so the visit a member signs in on is theirs from
 * its start, and one person's on every device (NumberMembersAction) — else
 * the browser. What a guest did on the browser before stays the browser's.
 */
final class IdentifyVisitorsAction
{
    public function __construct(
        private readonly AnalyticsMomentsQuery $moments,
        private readonly NumberMembersAction $numbers,
    ) {}

    /**
     * @param  array<int, array<string, mixed>>  $visits  VisitSteps::COLUMNS, by id
     * @param  array<int, int>  $last  the moment of the last thing each recorded, by id, where it recorded any
     * @return array{persons: array<int, int>, users: list<int>} the person's number, by visit; and the accounts among them
     */
    public function handle(array $visits, array $last): array
    {
        $accounts = $this->moments->accountsOf(array_values(array_unique(array_column($visits, 'visitor_hash'))));
        $known = array_filter($visits, fn (array $visit): bool => isset($accounts[$visit['visitor_hash']]));
        $seen = $this->moments->sessionsSeen(array_values(array_unique(array_filter(array_column($known, 'entry_visit_id')))));
        $users = [];

        foreach ($known as $id => $visit) {
            $until = max(VisitSteps::seconds($visit['last_seen_at']), $seen[(int) $visit['entry_visit_id']] ?? 0, $last[$id] ?? 0);

            foreach ($accounts[$visit['visitor_hash']] as $account) {
                if ($account['linked'] <= $until) {
                    $users[$id] = $account['user_id'];
                }
            }
        }

        $numbers = $this->numbers->handle(array_values(array_unique($users)));
        $persons = [];

        foreach ($visits as $id => $visit) {
            $persons[$id] = isset($users[$id]) ? $numbers[$users[$id]] : AnalyticsVisitRow::key((string) $visit['visitor_hash']);
        }

        return ['persons' => $persons, 'users' => array_keys($numbers)];
    }
}
