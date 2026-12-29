<?php

namespace App\Actions\Analytics;

use App\Actions\Analytics\Concerns\ChangesFunnels;
use App\Enums\FunnelEventKind;
use App\Exceptions\Traffic\CannotManageTrafficException;
use App\Models\Funnel;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Deletes a funnel: it is only marked, so Undo (RestoreFunnelAction) brings
 * it back as it was. Only at the version it was shown at, when the caller
 * names one; deleting one already deleted changes nothing.
 */
final class DeleteFunnelAction
{
    use ChangesFunnels;

    /** @throws CannotManageTrafficException */
    public function handle(User $admin, int $funnelId, ?int $lockVersion = null): Funnel
    {
        return DB::transaction(function () use ($admin, $funnelId, $lockVersion): Funnel {
            $locked = $this->lockAdministrator($admin);
            $funnel = $this->lockFunnel($funnelId, deleted: true);

            if ($funnel->trashed()) {
                return $funnel;
            }

            if ($lockVersion !== null && $funnel->lock_version !== $lockVersion) {
                throw CannotManageTrafficException::becauseItChanged('this funnel');
            }

            return $this->change($funnel, $locked, ['deleted_at' => now()], FunnelEventKind::Deleted, 'Deleted');
        });
    }
}
