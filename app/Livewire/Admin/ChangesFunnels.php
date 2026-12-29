<?php

namespace App\Livewire\Admin;

use App\Actions\Analytics\ArchiveFunnelAction;
use App\Actions\Analytics\DeleteFunnelAction;
use App\Actions\Analytics\UnarchiveFunnelAction;
use App\Exceptions\Traffic\CannotManageTrafficException;
use App\Models\Funnel;
use App\Models\User;
use Closure;

/**
 * A funnel archived, taken out of the archive and deleted, from the list of
 * them (FunnelList) and from its own screen (FunnelScreen), at the version it
 * was drawn at: one somebody changed meanwhile is refused, and drawn as it is
 * now.
 */
trait ChangesFunnels
{
    public function archive(mixed $id, mixed $version): void
    {
        $this->change($id, $version, fn (User $admin, int $funnel, int $version): Funnel => app(ArchiveFunnelAction::class)->handle($admin, $funnel, $version), 'archived');
    }

    public function unarchive(mixed $id, mixed $version): void
    {
        $this->change($id, $version, fn (User $admin, int $funnel, int $version): Funnel => app(UnarchiveFunnelAction::class)->handle($admin, $funnel, $version), 'is out of the archive');
    }

    /** Only marked, so the page offers Undo. */
    public function delete(mixed $id, mixed $version): void
    {
        $deleted = $this->change($id, $version, fn (User $admin, int $funnel, int $version): Funnel => app(DeleteFunnelAction::class)->handle($admin, $funnel, $version), 'deleted', undo: true);

        if ($deleted) {
            $this->funnelDeleted();
        }
    }

    /** What is left to do where a funnel was just deleted. */
    protected function funnelDeleted(): void {}

    /**
     * @param  Closure(User, int, int): Funnel  $change
     */
    private function change(mixed $id, mixed $version, Closure $change, string $done, bool $undo = false): bool
    {
        $admin = auth()->user();

        if (! is_int($id) || ! is_int($version) || ! $admin instanceof User) {
            return false;
        }

        try {
            $funnel = $change($admin, $id, $version);
        } catch (CannotManageTrafficException $exception) {
            // Drawn anew with it: what somebody else changed is on screen from now on.
            $this->dispatch('rg-admin-toast', message: $exception->isStale() ? 'Someone changed this funnel meanwhile. It is shown as it is now.' : $exception->getMessage(), tone: 'error');

            return false;
        }

        $this->dispatch('rg-admin-toast',
            message: '“'.$funnel->name.'” '.$done,
            tone: 'success',
            action: $undo ? ['label' => 'Undo', 'event' => 'restore-funnel', 'params' => ['id' => $funnel->id]] : null,
        );

        return true;
    }
}
