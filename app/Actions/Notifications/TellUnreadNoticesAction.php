<?php

namespace App\Actions\Notifications;

use App\Models\User;
use App\Queries\Notifications\BellNoticesQuery;
use App\Support\LiveUpdates\LiveUpdates;

/**
 * Tells the pages a member has open how many notices they have not read (docs/architecture/live-updates.md, "The
 * bell"): the number alone, never what a notice says — its words depend on the language a page is read in.
 */
final readonly class TellUnreadNoticesAction
{
    public const string EVENT = 'unread-notices';

    public function __construct(
        private LiveUpdates $live,
        private BellNoticesQuery $notices,
    ) {}

    /**
     * Once the work in hand is over — the answer sent, the job or the command done — so nobody waits for it, what a
     * transaction took back is not counted, and several notices at once are one message.
     */
    public function afterwards(int $memberId): void
    {
        if ($this->live->isOn()) {
            defer(fn () => $this->handle($memberId), "unread-notices:{$memberId}", always: true);
        }
    }

    public function handle(int $memberId): void
    {
        $member = User::query()->find($memberId);

        if ($member instanceof User) {
            $this->live->tellMember($member->id, self::EVENT, ['unread' => $this->notices->unreadCount($member)]);
        }
    }
}
