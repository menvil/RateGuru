<?php

namespace App\Actions\Analytics;

use App\Actions\Analytics\Concerns\ChangesFunnels;
use App\Enums\FunnelEventKind;
use App\Exceptions\Traffic\CannotManageTrafficException;
use App\Models\Funnel;
use App\Models\TrafficPostbackRule;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Archives a funnel: its figures are still read, and nothing offers it any
 * more. UnarchiveFunnelAction offers it again. Only at the version it was shown
 * at, when the caller names one; archiving one already archived changes
 * nothing. The postbacks of a goal are switched off with it, and stay off
 * once it is offered again: nothing is told to a network without somebody
 * switching it on.
 */
final class ArchiveFunnelAction
{
    use ChangesFunnels;

    /** @throws CannotManageTrafficException */
    public function handle(User $admin, int $funnelId, ?int $lockVersion = null): Funnel
    {
        return DB::transaction(function () use ($admin, $funnelId, $lockVersion): Funnel {
            $locked = $this->lockAdministrator($admin);
            $funnel = $this->lockFunnel($funnelId, $lockVersion);

            if ($funnel->isArchived()) {
                return $funnel;
            }

            $off = TrafficPostbackRule::query()->where('goal_id', $funnel->id)->where('enabled', true)->update(['enabled' => false, 'told_since' => null]);

            return $this->change($funnel, $locked, ['archived_at' => now()], FunnelEventKind::Archived, 'Archived'.($off > 0 ? ', its postbacks switched off' : ''));
        });
    }
}
