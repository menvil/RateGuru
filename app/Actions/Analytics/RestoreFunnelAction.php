<?php

namespace App\Actions\Analytics;

use App\Actions\Analytics\Concerns\ChangesFunnels;
use App\Enums\FunnelEventKind;
use App\Exceptions\Traffic\CannotManageTrafficException;
use App\Models\Funnel;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Undoes the deleting of a funnel: it is back as it was, archived still if it
 * was so. Not while another has taken its name, nor past
 * SaveFunnelAction::MOST_FUNNELS. One not deleted — brought back already —
 * changes nothing. Taking one out of the archive is UnarchiveFunnelAction's.
 */
final class RestoreFunnelAction
{
    use ChangesFunnels;

    /** @throws CannotManageTrafficException */
    public function handle(User $admin, int $funnelId): Funnel
    {
        return DB::transaction(function () use ($admin, $funnelId): Funnel {
            $locked = $this->lockAdministrator($admin);
            $this->lockNames();
            $funnel = $this->lockFunnel($funnelId, deleted: true);

            if (! $funnel->trashed()) {
                return $funnel;
            }

            if ($this->isNamed($funnel->name)) {
                throw CannotManageTrafficException::because('Another funnel has taken the name “'.$funnel->name.'”, so it stays deleted.');
            }

            if (Funnel::query()->whereNull('built_in')->count() >= SaveFunnelAction::MOST_FUNNELS) {
                throw CannotManageTrafficException::because('There are already '.SaveFunnelAction::MOST_FUNNELS.' funnels, the most there can be, so it stays deleted.');
            }

            return $this->change($funnel, $locked, ['deleted_at' => null], FunnelEventKind::Restored, 'Brought back after being deleted');
        });
    }
}
