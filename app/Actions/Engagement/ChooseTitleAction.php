<?php

namespace App\Actions\Engagement;

use App\Models\EngagementTitleHolder;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The title a member shows by their nickname (docs/architecture/engagement.md,
 * "Titles"): one they hold — unlocked, active, not passed on — or none.
 */
final class ChooseTitleAction
{
    /** @throws InvalidArgumentException when the member does not hold it */
    public function handle(User $member, ?int $titleId): void
    {
        DB::transaction(function () use ($member, $titleId): void {
            // The member first, then their holding, as an account's cleanup takes them: the two never wait on each
            // other the other way round. An account gone meanwhile chooses nothing.
            if (User::query()->whereKey($member->id)->whereNull('anonymized_at')->lockForUpdate()->first() === null) {
                throw new InvalidArgumentException('That title is not one you hold.');
            }

            // The holding held while it is chosen: a close passing the title on waits, and then takes it off the name.
            // Read as a row, not an EXISTS: a lock inside a subquery is one not every engine takes.
            if ($titleId !== null && EngagementTitleHolder::query()->held()->where('user_id', $member->id)->where('title_id', $titleId)->lockForUpdate()->first() === null) {
                throw new InvalidArgumentException('That title is not one you hold.');
            }

            User::query()->whereKey($member->id)->update(['shown_title_id' => $titleId]);
            $member->forceFill(['shown_title_id' => $titleId])->syncOriginalAttribute('shown_title_id');
        });
    }
}
