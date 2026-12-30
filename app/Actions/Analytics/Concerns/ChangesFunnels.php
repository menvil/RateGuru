<?php

namespace App\Actions\Analytics\Concerns;

use App\Actions\Traffic\Concerns\LocksTrafficRecords;
use App\Enums\BuiltInGoal;
use App\Enums\FunnelEventKind;
use App\Exceptions\Traffic\CannotManageTrafficException;
use App\Models\Funnel;
use App\Models\FunnelEvent;
use App\Models\User;
use App\Queries\Traffic\GoalUsesQuery;
use App\Support\Analytics\Funnels\FunnelName;

/**
 * How every change of a funnel takes its locks — the administrator's `users`
 * row, then the one two funnels' names are told apart under where the change
 * can take a name, then the funnel's — and leaves a line in the funnel's
 * history. A goal of the site itself is changed by nobody.
 */
trait ChangesFunnels
{
    use LocksTrafficRecords;

    /**
     * One deleted only when the caller asks for it, as Undo does.
     *
     * @throws CannotManageTrafficException
     */
    private function lockFunnel(int $funnelId, ?int $expectedLockVersion = null, bool $deleted = false): Funnel
    {
        $funnel = Funnel::query()->withTrashed()->whereKey($funnelId)->lockForUpdate()->first();

        if ($funnel === null || ($funnel->trashed() && ! $deleted)) {
            throw CannotManageTrafficException::becauseItIsGone('This funnel');
        }

        if ($funnel->built_in !== null) {
            throw CannotManageTrafficException::because('The site’s own goals don’t change. Duplicate it to make one of your own.');
        }

        if ($expectedLockVersion !== null && $funnel->lock_version !== $expectedLockVersion) {
            throw CannotManageTrafficException::becauseItChanged('this funnel');
        }

        return $funnel;
    }

    /**
     * Refuses what would take a goal away from the campaigns judged by it,
     * from the networks told of it, or from the prices. Under the goal's lock:
     * a campaign, a postback or a price given it at that moment waits for this
     * one, and finds it as it leaves it (SaveTrafficCampaignAction,
     * SaveTrafficSourceAction, SaveTrafficPricesAction).
     *
     * @param  string  $instead  what can be done of the campaigns
     *
     * @throws CannotManageTrafficException
     */
    private function refuseWhileInUse(Funnel $funnel, string $instead): void
    {
        $uses = app(GoalUsesQuery::class);
        $campaigns = $uses->campaigns([$funnel->id])[$funnel->id] ?? [];

        if ($campaigns !== []) {
            throw CannotManageTrafficException::because('“'.$funnel->name.'” is the goal of '.GoalUsesQuery::named($campaigns).'. '.$instead);
        }

        $flows = $uses->flows([$funnel->id])[$funnel->id] ?? [];

        if ($flows !== []) {
            throw CannotManageTrafficException::because('“'.$funnel->name.'” is the goal of the games’ flows '.GoalUsesQuery::named($flows).'. '.$instead);
        }

        $networks = $uses->networks([$funnel->id])[$funnel->id] ?? [];

        if ($networks !== []) {
            throw CannotManageTrafficException::because('“'.$funnel->name.'” has a postback to '.GoalUsesQuery::named($networks).'. Remove it in Traffic sources → Sources first.');
        }

        if (isset($uses->prices()[$funnel->id])) {
            throw CannotManageTrafficException::because('“'.$funnel->name.'” has a price. Take it off in Traffic sources → Value first.');
        }
    }

    /**
     * One at a time for whatever takes a name or adds to how many funnels
     * there are: two administrators at once would each find the name free.
     * A row of the site's own, which is always there and never changes.
     */
    private function lockNames(): void
    {
        Funnel::query()->where('built_in', BuiltInGoal::Account->value)->lockForUpdate()->value('id');
    }

    /** Whether a funnel, but the one given, has the name (FunnelName). Read under lockNames(). */
    private function isNamed(string $name, ?int $except = null): bool
    {
        return FunnelName::isTaken($name, Funnel::query()->whereKeyNot($except)->pluck('name'));
    }

    /** @param  array<string, mixed>  $changes */
    private function change(Funnel $funnel, User $admin, array $changes, FunnelEventKind $kind, string $summary): Funnel
    {
        $funnel->forceFill([...$changes, 'updated_by_user_id' => $admin->id, 'lock_version' => $funnel->lock_version + 1])->save();
        $this->tell($funnel, $admin, $kind, $summary);

        return $funnel;
    }

    private function tell(Funnel $funnel, User $admin, FunnelEventKind $kind, string $summary): void
    {
        FunnelEvent::query()->create(['funnel_id' => $funnel->id, 'kind' => $kind, 'summary' => mb_substr($summary, 0, 300), 'actor_user_id' => $admin->id, 'occurred_at' => now()]);
    }
}
