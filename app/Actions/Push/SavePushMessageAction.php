<?php

namespace App\Actions\Push;

use App\Actions\Push\Concerns\LocksPushSettings;
use App\Enums\PushKind;
use App\Exceptions\Push\CannotManagePushException;
use App\Models\PushMessage;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Saves one kind of push's English texts and whether it is sent at all
 * (docs/architecture/push.md, "Texts"). Its translations are Translation
 * Center's and stay as they are: one made from older English keeps going
 * out until it is updated there, which Translation Center marks.
 */
final class SavePushMessageAction
{
    use LocksPushSettings;

    /** @throws CannotManagePushException */
    public function handle(User $admin, PushKind $kind, string $title, string $body, bool $enabled, int $expectedLockVersion): PushMessage
    {
        return DB::transaction(function () use ($admin, $kind, $title, $body, $enabled, $expectedLockVersion): PushMessage {
            $locked = $this->lockAdministrator($admin);
            $message = PushMessage::query()->where('kind', $kind->value)->lockForUpdate()->first();

            if ($message === null || ! in_array($kind, PushKind::messages(), true)) {
                throw CannotManagePushException::because('This push has no texts to save.');
            }

            if ($message->lock_version !== $expectedLockVersion) {
                throw CannotManagePushException::because('Someone saved this push after you opened it. Reload to see their changes.');
            }

            $message->forceFill([
                'title' => trim($title),
                'body' => trim($body),
                'enabled' => $enabled,
                'updated_by_user_id' => (int) $locked->id,
                'lock_version' => $message->lock_version + 1,
            ])->save();

            return $message;
        });
    }
}
