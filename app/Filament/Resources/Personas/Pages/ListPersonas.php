<?php

namespace App\Filament\Resources\Personas\Pages;

use App\Enums\UserStatus;
use App\Filament\Resources\Personas\PersonaResource;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Filament\Resources\Users\UserResource;
use App\Filament\Support\ListPageNumber;
use App\Filament\Support\ModerationListFormat;
use App\Filament\Support\UsersAreaTabs;
use App\Models\User;
use App\Queries\Personas\PersonasQuery;
use App\Support\Media\AvatarUrlResolver;
use Filament\Resources\Pages\Page;
use Filament\Support\Enums\Width;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;

/**
 * The Personas in Admin v2, the last tab of the Users area: every living
 * Persona, searched and narrowed by status and by a language it writes in on
 * the server, 25 at a time, each with its languages, what it has done on the
 * site, its public profile and its moderation in Users. Status changes
 * there, through the moderation actions; this list only shows it. The tabs
 * over it are the Users list's, Personas chosen, so the two read as one
 * area; the members' tabs lead back there.
 *
 * A Persona is made and edited in the drawer over the list (PersonaEditor),
 * never on a page of its own: Create persona in the top bar opens it empty,
 * a row's Edit on that Persona, and the address says which (`?persona=new`,
 * `?persona=12`), so a link or a reload opens it again.
 */
final class ListPersonas extends Page
{
    protected static string $resource = PersonaResource::class;

    protected string $view = 'filament.pages.personas';

    // A screen drawn in Admin v2 brings its own header band and gutter.
    protected Width|string|null $maxContentWidth = 'rg-admin-main';

    /** The search over the username, the names and the codes of the languages. */
    #[Url(except: '')]
    public mixed $q = '';

    /** A living status, or every one. Typed loosely: whatever a link puts here reads as a filter. */
    #[Url(except: '')]
    public mixed $status = '';

    /** A language some Persona writes in, by its code, or every one. */
    #[Url(except: '')]
    public mixed $language = '';

    #[Url(as: 'page', except: 1)]
    public mixed $pageNumber = 1;

    /** The Persona open in the drawer: 'new', a living Persona's id, or none. */
    #[Url(as: 'persona', except: '')]
    public mixed $editing = '';

    public static function canAccess(array $parameters = []): bool
    {
        return PersonaResource::canAccess();
    }

    public function getTitle(): string
    {
        return 'Personas';
    }

    public function mount(): void
    {
        $this->normalize();
    }

    /** A new search or filter starts again from the first page. */
    public function updated(string $property): void
    {
        if (in_array($property, ['q', 'status', 'language'], true)) {
            $this->pageNumber = 1;
        }

        $this->normalize();
    }

    public function goToPage(mixed $page): void
    {
        $this->pageNumber = ListPageNumber::from($page);
    }

    #[On('create-persona')]
    public function createPersona(): void
    {
        $this->editing = PersonaResource::canCreate() ? 'new' : '';
    }

    public function editPersona(mixed $id): void
    {
        $this->editing = is_numeric($id) ? (string) (int) $id : '';
        $this->normalize();
    }

    #[On('close-persona')]
    public function closePersona(): void
    {
        $this->editing = '';
    }

    /** Saved in the drawer: it closes — or opens on the Persona just made, when its photo is still to choose — and the list shows the save. */
    #[On('persona-saved')]
    public function personaSaved(mixed $message = '', mixed $tone = 'success', mixed $reopen = null): void
    {
        $this->editing = is_numeric($reopen) ? (string) (int) $reopen : '';
        $this->normalize();
        $this->dispatch('rg-admin-toast', message: (string) $message, tone: $tone === 'error' ? 'error' : 'success');
    }

    public function clearFilters(): void
    {
        $this->q = '';
        $this->status = '';
        $this->language = '';
        $this->pageNumber = 1;
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $query = app(PersonasQuery::class);
        $stats = $query->stats();
        $languages = $query->languages();
        $status = UserStatus::tryFrom((string) $this->status);
        $language = array_key_exists((string) $this->language, $languages) ? (string) $this->language : null;
        // A language no Persona writes in is not offered: the address drops it.
        $this->language = $language ?? '';
        $paginator = $query->paginate((string) $this->q, $status, $language, (int) $this->pageNumber);

        // A page past the end — an old link, or personas gone since the list
        // was drawn — shows the last one there is instead, and says so in the address.
        if ($paginator->currentPage() > $paginator->lastPage()) {
            $this->pageNumber = $paginator->lastPage();
            $paginator = $query->paginate((string) $this->q, $status, $language, $this->pageNumber);
        }

        return [
            'tabs' => app(UsersAreaTabs::class)->items(UsersAreaTabs::PERSONAS, personas: $stats['total']),
            'stats' => [
                'total' => number_format($stats['total']),
                'languages' => number_format(count($languages)),
                'activeToday' => number_format($stats['activeToday']),
            ],
            'statuses' => [
                ['value' => '', 'label' => 'All statuses', 'trigger' => 'All'],
                ...array_map(fn (UserStatus $status): array => ['value' => $status->value, 'label' => ModerationListFormat::statusBadge($status)['label']], PersonasQuery::STATUSES),
            ],
            'languageOptions' => [
                ['value' => '', 'label' => 'All languages', 'trigger' => 'All'],
                ...array_map(fn (string $code, int $count): array => [
                    'value' => $code,
                    'label' => self::languageName($code).' ('.$code.')',
                    'trigger' => $code,
                    'count' => number_format($count),
                ], array_keys($languages), array_values($languages)),
            ],
            'statusName' => $status !== null ? ModerationListFormat::statusBadge($status)['label'] : null,
            'languageName' => $language,
            'paginator' => $paginator,
            'rows' => array_map(fn (User $persona): array => $this->row($persona), $paginator->items()),
            'filtered' => trim((string) $this->q) !== '' || $status !== null || $language !== null,
            'empty' => $stats['total'] === 0,
            'canCreate' => PersonaResource::canCreate(),
        ];
    }

    /**
     * One Persona as its row shows it.
     *
     * @return array<string, mixed>
     */
    private function row(User $persona): array
    {
        $name = (string) ($persona->display_name ?: $persona->name);

        return [
            'id' => (int) $persona->id,
            'name' => $name,
            'username' => (string) $persona->username,
            'initials' => ModerationListFormat::initials($name !== '' ? $name : (string) $persona->username),
            'avatar' => app(AvatarUrlResolver::class)->url($persona),
            'languages' => $persona->personaProfile?->languageCodes() ?? [],
            'languageNames' => implode(', ', array_map(self::languageName(...), $persona->personaProfile?->languageCodes() ?? [])),
            'status' => ModerationListFormat::personStatus($persona),
            'posts' => (int) $persona->getAttribute('posts_count'),
            'comments' => (int) $persona->getAttribute('comments_count'),
            'votes' => (int) $persona->getAttribute('post_votes_count') + (int) $persona->getAttribute('comment_votes_count'),
            'lastActive' => PersonasQuery::lastActivityOf($persona)?->format('d M Y, H:i'),
            'editUrl' => self::getUrl(['persona' => $persona->id]),
            'profileUrl' => route('profile.show', ['username' => $persona->username]),
            'usersUrl' => UserResource::canEdit($persona) ? ListUsers::getUrl(['user' => $persona->id]) : null,
        ];
    }

    /** A language as the list names it: its English name, or its code where the site has no such language. */
    private static function languageName(string $code): string
    {
        return (string) config("locales.supported.{$code}.label", $code);
    }

    /** Whatever a link or a forged update put here, read as something the page offers. */
    private function normalize(): void
    {
        $status = is_string($this->status) ? UserStatus::tryFrom($this->status) : null;

        $this->status = $status !== null && in_array($status, PersonasQuery::STATUSES, true) ? $status->value : '';
        // A code of the site's languages; whether any Persona writes it is the list's to say.
        $this->language = is_string($this->language) && array_key_exists($this->language, (array) config('locales.supported')) ? $this->language : '';
        $this->q = is_string($this->q) ? mb_substr($this->q, 0, 100) : '';
        $this->pageNumber = ListPageNumber::from($this->pageNumber);
        $this->editing = $this->openable($this->editing);
    }

    /** What the drawer may open: a new Persona for whoever may make one, or a living Persona; nothing else. */
    private function openable(mixed $editing): string
    {
        if ($editing === 'new') {
            return PersonaResource::canCreate() ? 'new' : '';
        }

        $persona = is_numeric($editing) ? User::query()->find((int) $editing) : null;

        return $persona !== null && PersonaResource::canEdit($persona) ? (string) $persona->id : '';
    }
}
