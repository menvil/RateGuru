<?php

namespace App\Filament\Pages\Analytics;

use App\Actions\Analytics\RestoreFunnelAction;
use App\Enums\FunnelStart;
use App\Enums\FunnelTemplate;
use App\Enums\TrafficDevice;
use App\Exceptions\Traffic\CannotManageTrafficException;
use App\Livewire\Admin\FunnelList;
use App\Livewire\Admin\FunnelScreen;
use App\Models\User;
use App\Support\Analytics\CampaignKey;
use App\Support\Analytics\FunnelLanding;
use App\Support\Analytics\Funnels\FunnelAudience;
use App\Support\Analytics\Funnels\FunnelPeopleChoice;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;

/**
 * What the Funnels tab keeps in the page's address, and what its list, its
 * screens and its editor ask the page for: whether goals alone are listed;
 * the funnel whose screen is open and what is looked at in it — what who
 * entered is split by, the period before, the funnel it is compared with, of
 * whose traffic and how both are drawn, the game unfolded in one of its
 * steps, and the people of one of them (FunnelPeople) —; and the funnel whose editor is open. Each is a component
 * of its own, so nothing typed or counted there reads the page again. A
 * journey opened from the people keeps all of it, for the way back.
 */
trait BuildsFunnels
{
    /** Funnels: `goals` for the goals alone; every funnel while it is empty. */
    #[Url(except: '')]
    public mixed $only = '';

    /** Funnels: the funnel whose editor is open — `new`, its id, `copy-{id}` for a copy of one, `from-{template}` for one started from a template, `game-{id}` for one with that game, or `as-{start}` for a card or a row of another tab as one (FunnelStart) — or none. */
    #[Url(except: '')]
    public mixed $build = '';

    /**
     * Funnels: who a funnel built as a card or a row of another tab is of,
     * as FunnelAudience is saved; nothing of any other.
     *
     * @var array<string, int|string|bool>|mixed
     */
    #[Url(as: 'for', except: [])]
    public mixed $builtFor = [];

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

    /** Funnels: the step of the one open whose game is unfolded, by its number, and with a dash the version looked at when one was chosen; none while it is empty. */
    #[Url(except: '')]
    public mixed $inside = '';

    /**
     * Funnels: the people of a step looked at over the screen of the one
     * open, as FunnelPeopleChoice reads it; none while it is empty. Journeys
     * keeps it, and all of the above, while it shows one of them.
     *
     * @var array<string, string>|mixed
     */
    #[Url(except: [])]
    public mixed $people = [];

    /** The person whose journey was last come back from to the people it was opened from. */
    #[Locked]
    public string $cameBackFrom = '';

    /** The ID the people were looked for by when that journey was opened: looked for again on the way back. */
    #[Locked]
    public string $lookedFor = '';

    /** Its screen, or — none given — the list again. */
    #[On('open-funnel')]
    public function openFunnel(mixed $id = ''): void
    {
        [$this->funnel, $this->split, $this->with, $this->traffic, $this->over, $this->before, $this->inside, $this->people] = [$id, '', '', '', '', '', '', []];
        $this->normalize();
    }

    /** What is looked at on its screen, each as it is given; what isn't stays as it was. */
    #[On('look-at-funnel')]
    public function lookAtFunnel(mixed $split = null, mixed $with = null, mixed $traffic = null, mixed $over = null, mixed $before = null, mixed $inside = null, mixed $people = null): void
    {
        $this->split = $split ?? $this->split;
        $this->with = $with ?? $this->with;
        $this->traffic = $traffic ?? $this->traffic;
        $this->over = $over ?? $this->over;
        $this->before = $before ?? $this->before;
        $this->inside = $inside ?? $this->inside;
        $this->people = $people ?? $this->people;
        [$this->cameBackFrom, $this->lookedFor] = ['', ''];
        $this->normalize();
    }

    /** One of the people of a step, or whoever was looked for among them: their journey, looked up, with the way back to the same people. */
    #[On('open-funnel-journey')]
    public function openFunnelJourney(mixed $who = '', mixed $people = null, mixed $q = ''): void
    {
        if ($this->tab !== 'funnels' || $this->funnel === '') {
            return;
        }

        [$this->tab, $this->who, $this->people, $this->lookedFor] = ['journeys', $who, $people ?? $this->people, is_string($q) ? $q : ''];
        $this->normalize();
        $this->logJourneyLookup('funnel');
    }

    /** Back from a journey to the people it was opened from, on the same page of them. */
    public function backToFunnel(): void
    {
        if ($this->tab === 'journeys' && $this->funnel !== '') {
            [$this->cameBackFrom, $this->tab] = [(string) $this->who, 'funnels'];
            $this->normalize();
        }
    }

    /** Somebody else is looked up: what funnel the one before was opened from is nothing to them. */
    private function leaveFunnel(): void
    {
        [$this->funnel, $this->lookedFor] = ['', ''];
        $this->settleFunnels();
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

    /**
     * A card of another tab as a funnel, or — given its key — a campaign's
     * row: the editor of a new one opens on the Funnels tab, of the people
     * the tab is narrowed to now.
     */
    public function openAsFunnel(mixed $start, mixed $campaign = null): void
    {
        $start = is_string($start) ? FunnelStart::tryFrom($start) : null;
        $campaign = $start === FunnelStart::Campaign ? CampaignKey::read($campaign) : ($this->campaign === '' ? null : (string) $this->campaign);

        if ($start === null || ($start === FunnelStart::Campaign && $campaign === null) || ! isset(self::tabs()['funnels'])) {
            return;
        }

        $landing = $start === FunnelStart::Registration ? FunnelLanding::fromKey(is_string($this->landing) ? $this->landing : null) : FunnelLanding::any();
        $who = new FunnelAudience(
            source: $this->source === '' ? null : (string) $this->source,
            campaign: $campaign,
            device: TrafficDevice::tryFrom((string) $this->device),
            landing: $landing->kind,
            landingId: $landing->postId,
            newOnly: $start === FunnelStart::Registration,
        );

        $this->openFunnel();
        [$this->tab, $this->only, $this->build, $this->builtFor] = ['funnels', '', 'as-'.$start->value, self::inAddress($who)];
        $this->normalize();
    }

    /** The editor's Cancel, Escape or scrim, once there is nothing in it to lose: closed, nothing saved. */
    #[On('close-funnel-editor')]
    public function closeFunnelEditor(): void
    {
        [$this->build, $this->builtFor] = ['', []];
    }

    /** Saved in the editor: it closes on the funnel's own screen. */
    #[On('funnel-saved')]
    public function funnelSaved(mixed $message = '', mixed $id = ''): void
    {
        [$this->build, $this->builtFor] = ['', []];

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
        $people = FunnelPeopleChoice::read($this->people);
        // A journey opened from the people of a step keeps the way back to them.
        $open = $this->tab === 'funnels' || ($this->tab === 'journeys' && $this->who !== '' && $people !== null && isset(self::tabs()['funnels']));
        $build = is_int($this->build) || is_string($this->build) ? (string) $this->build : '';
        $known = preg_match('/^(new|((copy|game)-)?[1-9]\d{0,17})$/D', $build) === 1
            || (str_starts_with($build, 'from-') && FunnelTemplate::tryFrom(substr($build, 5)) !== null)
            || (str_starts_with($build, 'as-') && FunnelStart::tryFrom(substr($build, 3)) !== null);

        $this->funnel = $open && self::isId($this->funnel) ? (string) $this->funnel : '';
        $this->only = ($this->tab === 'funnels' || $this->funnel !== '') && $this->only === 'goals' ? 'goals' : '';
        $this->split = $this->funnel !== '' && is_string($this->split) && isset(FunnelScreen::SPLITS[$this->split]) ? $this->split : '';
        $this->with = $this->funnel !== '' && self::isId($this->with) && (string) $this->with !== $this->funnel ? (string) $this->with : '';
        $this->traffic = $this->with !== '' && is_string($this->traffic) && isset(FunnelScreen::TRAFFIC[$this->traffic]) ? $this->traffic : '';
        $this->over = $this->with !== '' && in_array($this->over, [true, 1, '1'], true) ? '1' : '';
        $this->before = $this->funnel !== '' && in_array($this->before, [true, 1, '1'], true) ? '1' : '';
        // Two funnels compared have no steps of their own on screen.
        $this->inside = $this->funnel !== '' && $this->with === '' && preg_match('/^[1-9](-[1-9]\d{0,17})?$/D', is_int($this->inside) || is_string($this->inside) ? (string) $this->inside : '') === 1 ? (string) $this->inside : '';
        $this->people = $this->funnel === '' ? [] : $people?->toArray() ?? [];
        $this->build = $this->tab === 'funnels' && $known ? $build : '';
        $this->builtFor = str_starts_with($this->build, 'as-') && is_array($this->builtFor) ? rescue(fn (): array => self::inAddress(FunnelAudience::fromArray($this->builtFor)), [], report: false) : [];
    }

    /** @return array<string, int|string> an audience as an address can say it: a switch that is on is 1 */
    private static function inAddress(FunnelAudience $who): array
    {
        return array_map(fn (int|string|bool $value): int|string => is_bool($value) ? '1' : $value, $who->toArray());
    }
}
