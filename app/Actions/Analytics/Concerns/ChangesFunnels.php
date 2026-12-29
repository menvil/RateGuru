<?php

namespace App\Actions\Analytics\Concerns;

use App\Actions\Traffic\Concerns\LocksTrafficRecords;
use App\Enums\BuiltInGoal;
use App\Enums\FunnelEventKind;
use App\Exceptions\Traffic\CannotManageTrafficException;
use App\Models\Funnel;
use App\Models\FunnelEvent;
use App\Models\User;
use Normalizer;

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
     * One at a time for whatever takes a name or adds to how many funnels
     * there are: two administrators at once would each find the name free.
     * A row of the site's own, which is always there and never changes.
     */
    private function lockNames(): void
    {
        Funnel::query()->where('built_in', BuiltInGoal::Account->value)->lockForUpdate()->value('id');
    }

    /** Whether a funnel, but the one given, has the name, in whatever case: two alike couldn't be told apart where one is picked. Read under lockNames(). */
    private function isNamed(string $name, ?int $except = null): bool
    {
        // Few enough to compare here, as no engine folds every script's case alike.
        $fold = fn (string $text): string => mb_convert_case($text, MB_CASE_FOLD, 'UTF-8');

        return Funnel::query()->whereKeyNot($except)->pluck('name')->contains(fn (string $taken): bool => $fold($taken) === $fold($name));
    }

    /** A name as it is kept: whatever looks the same is the same — one space between words, no character nobody sees, each letter written one way. */
    private static function tidyName(string $name): string
    {
        // Spaces are made one before what nobody sees goes, as a tab and a line break are both, and again after it, as it may have stood between two.
        $tidy = trim((string) preg_replace(['/[\s\p{Z}]+/u', '/[\x00-\x1F\x7F\x{200B}\x{2060}\x{FEFF}]/u', '/ {2,}/'], [' ', '', ' '], $name));

        // False of what is no text at all, which is no name.
        return (string) Normalizer::normalize($tidy);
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
