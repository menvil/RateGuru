<?php

namespace App\Actions\Analytics;

use App\Actions\Analytics\Concerns\ChangesFunnels;
use App\Enums\FunnelEventKind;
use App\Exceptions\Traffic\CannotManageTrafficException;
use App\Models\Funnel;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Archives a funnel: its figures are still read, and nothing offers it any
 * more. UnarchiveFunnelAction offers it again. Only at the version it was shown
 * at, when the caller names one; archiving one already archived changes
 * nothing.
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

            return $funnel->isArchived() ? $funnel : $this->change($funnel, $locked, ['archived_at' => now()], FunnelEventKind::Archived, 'Archived');
        });
    }
}
