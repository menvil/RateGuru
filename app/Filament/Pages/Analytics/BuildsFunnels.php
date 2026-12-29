<?php

namespace App\Filament\Pages\Analytics;

use App\Actions\Analytics\RestoreFunnelAction;
use App\Enums\FunnelTemplate;
use App\Exceptions\Traffic\CannotManageTrafficException;
use App\Livewire\Admin\FunnelList;
use App\Livewire\Admin\FunnelScreen;
use App\Models\User;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;

/**
 * What the Funnels tab keeps in the page's address, and what its list, its
 * screens and its editor ask the page for: whether goals alone are listed;
 * the funnel whose screen is open and what is looked at in it — what who
 * entered is split by, the period before, the funnel it is compared with, of
 * whose traffic and how both are drawn —; and the funnel whose editor is
 * open. The list (FunnelList), the screen (FunnelScreen) and the editor
 * (FunnelEditor) are components of their own, so nothing typed or counted
 * there reads the page again.
 */
trait BuildsFunnels
{
    /** Funnels: `goals` for the goals alone; every funnel while it is empty. */
    #[Url(except: '')]
    public mixed $only = '';

    /** Funnels: the funnel whose editor is open — `new`, its id, `copy-{id}` for a copy of one, or `from-{template}` for one started from a template — or none. */
    #[Url(except: '')]
    public mixed $build = '';

    /** Funnels: the funnel whose screen is open, by its ID; the list while it is empty. */
    #[Url(except: '')]
    public mixed $funnel = '';

    /** Funnels: what who entered the one open is split by, one of FunnelScreen::SPLITS. */
    #[Url(except: '')]
    public mixed $split = '';

    /** Funnels: the funnel the one open is compared with, by its ID, or none. */
    #[Url(except: '')]
    public mixed $with = '';

    /** Funnels: whose traffic both funnels compared are of, one of FunnelScreen::TRAFFIC; all of it while it is empty. */
    #[Url(except: '')]
    public mixed $traffic = '';

    /** Funnels: `1` while two funnels compared are drawn one over the other rather than side by side. */
    #[Url(except: '')]
    public mixed $over = '';

    /** Funnels: `1` while the one open is shown with the period before. */
    #[Url(except: '')]
    public mixed $before = '';

    /** Its screen, or — none given — the list again. */
    #[On('open-funnel')]
    public function openFunnel(mixed $id = ''): void
    {
        [$this->funnel, $this->split, $this->with, $this->traffic, $this->over, $this->before] = [$id, '', '', '', '', ''];
        $this->normalize();
    }

    /** What is looked at on its screen, each as it is given; what isn't stays as it was. */
    #[On('look-at-funnel')]
    public function lookAtFunnel(mixed $split = null, mixed $with = null, mixed $traffic = null, mixed $over = null, mixed $before = null): void
    {
        $this->split = $split ?? $this->split;
        $this->with = $with ?? $this->with;
        $this->traffic = $traffic ?? $this->traffic;
        $this->over = $over ?? $this->over;
        $this->before = $before ?? $this->before;
        $this->normalize();
    }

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

    /** Saved in the editor: it closes on the funnel's own screen. */
    #[On('funnel-saved')]
    public function funnelSaved(mixed $message = '', mixed $id = ''): void
    {
        $this->build = '';

        if ((string) (self::isId($id) ? $id : '') !== $this->funnel) {
            $this->openFunnel($id);
        }

        $this->dispatch('funnels-changed')->to(FunnelScreen::class);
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

    /** All of it is the Funnels tab's alone, and nothing it can't read stays in the address. */
    private function settleFunnels(): void
    {
        $open = $this->tab === 'funnels';
        $build = is_int($this->build) || is_string($this->build) ? (string) $this->build : '';
        $known = preg_match('/^(new|(copy-)?[1-9]\d{0,17})$/D', $build) === 1
            || (str_starts_with($build, 'from-') && FunnelTemplate::tryFrom(substr($build, 5)) !== null);

        $this->only = $open && $this->only === 'goals' ? 'goals' : '';
        $this->funnel = $open && self::isId($this->funnel) ? (string) $this->funnel : '';
        $this->split = $this->funnel !== '' && is_string($this->split) && isset(FunnelScreen::SPLITS[$this->split]) ? $this->split : '';
        $this->with = $this->funnel !== '' && self::isId($this->with) && (string) $this->with !== $this->funnel ? (string) $this->with : '';
        $this->traffic = $this->with !== '' && is_string($this->traffic) && isset(FunnelScreen::TRAFFIC[$this->traffic]) ? $this->traffic : '';
        $this->over = $this->with !== '' && in_array($this->over, [true, 1, '1'], true) ? '1' : '';
        $this->before = $this->funnel !== '' && in_array($this->before, [true, 1, '1'], true) ? '1' : '';
        $this->build = $open && $known ? $build : '';
    }
}
