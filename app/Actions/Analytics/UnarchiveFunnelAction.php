<?php

namespace App\Actions\Analytics;

use App\Actions\Analytics\Concerns\ChangesFunnels;
use App\Enums\FunnelEventKind;
use App\Exceptions\Traffic\CannotManageTrafficException;
use App\Models\Funnel;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Takes a funnel out of the archive: offered again wherever one is picked.
 * Only at the version it was shown at, when the caller names one, and never
 * one deleted meanwhile; one not archived changes nothing.
 */
final class UnarchiveFunnelAction
{
    use ChangesFunnels;

    /** @throws CannotManageTrafficException */
    public function handle(User $admin, int $funnelId, ?int $lockVersion = null): Funnel
    {
        return DB::transaction(function () use ($admin, $funnelId, $lockVersion): Funnel {
            $locked = $this->lockAdministrator($admin);
            $funnel = $this->lockFunnel($funnelId, $lockVersion);

            return $funnel->isArchived() ? $this->change($funnel, $locked, ['archived_at' => null], FunnelEventKind::Restored, 'Taken out of the archive') : $funnel;
        });
    }
}
