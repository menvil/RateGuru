<?php

namespace App\Filament\Pages\Analytics;

use App\Actions\Analytics\RestoreFunnelAction;
use App\Enums\FunnelTemplate;
use App\Exceptions\Traffic\CannotManageTrafficException;
use App\Livewire\Admin\FunnelList;
use App\Models\User;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;

/**
 * What the Funnels tab keeps in the page's address, and what its list and its
 * editor ask the page for: whether goals alone are listed, and the funnel
 * whose editor is open. The list (FunnelList) and the editor (FunnelEditor)
 * are components of their own, so nothing typed or counted there reads the
 * page again.
 */
trait BuildsFunnels
{
    /** Funnels: `goals` for the goals alone; every funnel while it is empty. */
    #[Url(except: '')]
    public mixed $only = '';

    /** Funnels: the funnel whose editor is open — `new`, its id, `copy-{id}` for a copy of one, or `from-{template}` for one started from a template — or none. */
    #[Url(except: '')]
    public mixed $build = '';

    #[On('list-funnels')]
    public function listFunnels(mixed $only = ''): void
    {
        $this->only = $only;
        $this->normalize();
    }

    #[On('build-funnel')]
    public function buildFunnel(mixed $what = ''): void
    {
        $this->build = $what;
        $this->normalize();
    }

    /** The editor's Cancel, Escape or scrim, once there is nothing in it to lose: closed, nothing saved. */
    #[On('close-funnel-editor')]
    public function closeFunnelEditor(): void
    {
        $this->build = '';
    }

    #[On('funnel-saved')]
    public function funnelSaved(mixed $message = ''): void
    {
        $this->build = '';
        $this->dispatch('funnels-changed')->to(FunnelList::class);
        $this->dispatch('rg-admin-toast', message: is_string($message) && $message !== '' ? $message : 'Funnel saved', tone: 'success');
    }

    /** Undo after a funnel was deleted: it is back as it was. */
    #[On('restore-funnel')]
    public function restoreFunnel(mixed $id = null): void
    {
        $user = auth()->user();

        if (! config('analytics.funnels.enabled') || ! self::isId($id) || ! $user instanceof User) {
            return;
        }

        try {
            $funnel = app(RestoreFunnelAction::class)->handle($user, (int) $id);
        } catch (CannotManageTrafficException $exception) {
            $this->dispatch('rg-admin-toast', message: $exception->getMessage(), tone: 'error');

            return;
        }

        $this->dispatch('funnels-changed')->to(FunnelList::class);
        $this->dispatch('rg-admin-toast', message: '“'.$funnel->name.'” is back', tone: 'success');
    }

    /** Both are the Funnels tab's alone, and nothing it can't read stays in the address. */
    private function settleFunnels(): void
    {
        $open = $this->tab === 'funnels';
        $build = is_int($this->build) || is_string($this->build) ? (string) $this->build : '';
        $known = preg_match('/^(new|(copy-)?[1-9]\d{0,17})$/D', $build) === 1
            || (str_starts_with($build, 'from-') && FunnelTemplate::tryFrom(substr($build, 5)) !== null);

        $this->only = $open && $this->only === 'goals' ? 'goals' : '';
        $this->build = $open && $known ? $build : '';
    }
}
