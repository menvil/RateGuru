<?php

namespace App\Filament\Resources\Users\Pages;

use App\Actions\Moderation\RestoreUserAccessAction;
use App\Enums\UserRole;
use App\Filament\Resources\Posts\Pages\ListPosts;
use App\Filament\Resources\Users\Concerns\ModeratesUsers;
use App\Filament\Resources\Users\UserResource;
use App\Filament\Support\ListPageNumber;
use App\Filament\Support\ModerationListFormat;
use App\Filament\Support\UsersAreaTabs;
use App\Livewire\Admin\UserEditor;
use App\Models\User;
use App\Queries\Users\ModerationUsersQuery;
use Filament\Resources\Pages\Page;
use Filament\Support\Enums\Width;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;

/**
 * Users in Admin v2: every member with an account — Personas are not
 * members, and are neither listed nor counted here — a tab at a time by
 * status or trust, narrowed to a role or to the suspicious and searched on
 * the server, 25 at a time. Status changes only through the moderation
 * actions in each row's menu or in the person's editor. The tab strip ends
 * with Personas (UsersAreaTabs) for whoever may manage them, which leads to
 * their own list.
 *
 * A person is edited in the drawer over the list (UserEditor), never on a
 * page of its own: a row's Edit opens it, and the address says on whom
 * (`?user=12`), so a link or a reload opens it again.
 */
final class ListUsers extends Page
{
    use ModeratesUsers;

    /** The tabs, in order, and their labels. */
    public const TABS = [
        'all' => 'All',
        'active' => 'Active',
        'limited' => 'Limited',
        'banned' => 'Banned',
        'shadowbanned' => 'Shadowbanned',
        'deleted' => 'Deleted',
        'trusted' => 'Trusted',
    ];

    protected static string $resource = UserResource::class;

    protected string $view = 'filament.pages.users';

    // A screen drawn in Admin v2 brings its own header band and gutter.
    protected Width|string|null $maxContentWidth = 'rg-admin-main';

    /** The open tab. Typed loosely: whatever a link puts here reads as a tab. */
    #[Url(except: 'all')]
    public mixed $status = 'all';

    /** The search over the username, the name and the email address. */
    #[Url(except: '')]
    public mixed $q = '';

    /** A member's role, or every role: never Persona, since Personas are not listed here. */
    #[Url(except: '')]
    public mixed $role = '';

    /** Only the suspicious: shadowbanned, or with reported posts or comments. */
    #[Url(except: false)]
    public mixed $suspicious = false;

    #[Url(as: 'page', except: 1)]
    public mixed $pageNumber = 1;

    /** The person open in the drawer: the id of someone the viewer may edit, or none. */
    #[Url(as: 'user', except: '')]
    public mixed $editing = '';

    public function getTitle(): string
    {
        return 'Users';
    }

    public function mount(): void
    {
        $this->normalize();
    }

    /** A new tab, search or filter starts again from the first page. */
    public function updated(string $property): void
    {
        if (in_array($property, ['status', 'q', 'role', 'suspicious'], true)) {
            $this->pageNumber = 1;
        }

        $this->normalize();
    }

    public function goToPage(mixed $page): void
    {
        $this->pageNumber = ListPageNumber::from($page);
    }

    public function editUser(mixed $id): void
    {
        $this->editing = is_numeric($id) ? (string) (int) $id : '';
        $this->normalize();
    }

    #[On('close-user')]
    public function closeUser(): void
    {
        $this->editing = '';
    }

    /** Saved in the drawer: it closes, and the list shows the save. */
    #[On('user-saved')]
    public function userSaved(mixed $message = ''): void
    {
        $this->editing = '';
        $this->dispatch('rg-admin-toast', message: (string) $message, tone: 'success');
    }

    /** Moderated in the drawer: the list shows the person as they are now. */
    #[On('user-changed')]
    public function userChanged(): void {}

    /** Undo after a sanction — here, or in the drawer: access is restored. */
    #[On('restore-user-access')]
    public function undoSanction(int $id): void
    {
        $person = User::query()->find($id);

        if ($person !== null && $this->attemptModeration(fn () => app(RestoreUserAccessAction::class)->handle($this->moderatingAdmin(), $person))) {
            $this->moderationToast('Access restored for '.$person->username);
            $this->dispatch('user-changed')->to(UserEditor::class);
        }
    }

    /** Undo after restoring access: the sanction it lifted applies again. */
    #[On('sanction-user-again')]
    public function sanctionAgain(int $id, string $kind): void
    {
        $person = User::query()->find($id);

        if ($person !== null && in_array($kind, ['ban', 'limit', 'shadowban'], true)
            && $this->attemptModeration(fn () => $this->sanctionAction($kind)->handle($this->moderatingAdmin(), $person))) {
            $this->moderationToast($person->username.' is '.['ban' => 'banned', 'limit' => 'limited', 'shadowban' => 'shadowbanned'][$kind].' again');
            $this->dispatch('user-changed')->to(UserEditor::class);
        }
    }

    public function clearFilters(): void
    {
        $this->q = '';
        $this->role = '';
        $this->suspicious = false;
        $this->pageNumber = 1;
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $query = app(ModerationUsersQuery::class);
        $counts = $query->counts();
        $paginator = $query->paginate((string) $this->status, (string) $this->q, UserRole::tryFrom((string) $this->role), (bool) $this->suspicious, (int) $this->pageNumber);

        // The last page emptied while earlier ones still have rows: show the
        // last one there is, not an empty list, and say so in the address.
        if ($paginator->total() > 0 && $paginator->currentPage() > $paginator->lastPage()) {
            $this->pageNumber = $paginator->lastPage();
            $paginator = $query->paginate((string) $this->status, (string) $this->q, UserRole::tryFrom((string) $this->role), (bool) $this->suspicious, $this->pageNumber);
        }

        return [
            'tabs' => app(UsersAreaTabs::class)->items((string) $this->status, $counts),
            'stats' => [
                'total' => number_format($counts['all']),
                'restricted' => number_format($query->restricted()),
                'staff' => number_format($query->staff()),
            ],
            'roles' => [
                ['value' => '', 'label' => 'All roles', 'trigger' => 'All'],
                ...array_map(fn (UserRole $role): array => ['value' => $role->value, 'label' => $role->label()], self::roles()),
            ],
            'roleName' => UserRole::tryFrom((string) $this->role)?->label(),
            'paginator' => $paginator,
            'rows' => array_map(fn (User $person): array => $this->row($person), $paginator->items()),
            'filtered' => trim((string) $this->q) !== '' || $this->role !== '' || (bool) $this->suspicious,
            'dialog' => $this->sanctionDialog(),
        ];
    }

    /**
     * One person as their row shows them.
     *
     * @return array<string, mixed>
     */
    private function row(User $person): array
    {
        $deleted = $person->isTombstoned();
        $options = $this->moderationOptions($person);
        $editUrl = UserResource::canEdit($person) ? self::getUrl(['user' => $person->id]) : null;
        $postsUrl = $person->username !== null ? ListPosts::getUrl(['status' => 'all', 'q' => $person->username]) : null;

        return [
            'id' => (int) $person->id,
            'username' => (string) ($person->username ?? '—'),
            'initials' => ModerationListFormat::initials((string) ($person->username ?? $person->name)),
            'meta' => ($deleted ? 'Deleted account' : (string) $person->name).($person->created_at !== null ? ' · joined '.$person->created_at->format('d M Y, H:i') : ''),
            'email' => $deleted ? 'Removed on deletion' : (string) $person->email,
            ...self::location($person),
            // Members only are listed: a Persona's synthetic address never reaches this column.
            'unconfirmed' => ! $deleted && $person->email_verified_at === null,
            'role' => (string) $person->role?->label(),
            'staff' => $person->role?->isStaff() ?? false,
            'status' => ModerationListFormat::personStatus($person),
            'trust' => ModerationListFormat::trust($person),
            'posts' => (int) $person->posts_count,
            'postVotes' => (int) $person->getAttribute('post_votes_count'),
            'answers' => (int) $person->getAttribute('rating_votes_count'),
            'comments' => (int) $person->getAttribute('comments_count'),
            'commentVotes' => (int) $person->getAttribute('comment_votes_count'),
            'reportsFiled' => (int) $person->getAttribute('reports_filed_count'),
            'reports' => (int) $person->getAttribute('reports_on_content'),
            'editUrl' => $editUrl,
            'postsUrl' => $postsUrl,
            'deleted' => $deleted,
            'options' => $options,
            // Anything to do on the row: open the person, see their posts, or
            // a moderation action on offer. A row with none — a deleted
            // account — shows neither Edit nor the menu, only its labels.
            'actionable' => ! $deleted && ($editUrl !== null || $postsUrl !== null || $options['restore']
                || $options['trust']['available'] || $options['limit']['available'] || $options['shadowban']['available'] || $options['ban']['available']),
        ];
    }

    /**
     * Where the person signed up from, as their account keeps it or else as the visit their sign-up was credited
     * to shows it; and where their latest visit started from, when that was somewhere else. A deleted account's
     * places went with it: none is read back from the visit it was credited to.
     *
     * @return array{location: string, locationFromVisits: bool, lastVisit: ?string, lastVisitTitle: ?string}
     */
    private static function location(User $person): array
    {
        $kept = $person->signup_ip_hash !== null || $person->signup_country !== null;
        $fromVisits = ! $kept && ! $person->isTombstoned();
        $country = $kept ? $person->signup_country : ($fromVisits ? $person->getAttribute('credited_visit_country') : null);
        $city = $kept ? $person->signup_city : ($fromVisits ? $person->getAttribute('credited_visit_city') : null);
        $elsewhere = $person->visit_started_at !== null && $person->visit_country !== null
            && ($person->visit_country !== $country || $person->visit_city !== $city);

        return [
            'location' => ModerationListFormat::place(is_string($country) ? $country : null, is_string($city) ? $city : null),
            'locationFromVisits' => $fromVisits && is_string($country),
            'lastVisit' => $elsewhere ? 'Last visit: '.ModerationListFormat::place($person->visit_country, $person->visit_city, short: true).' · '.$person->visit_started_at->format('d M') : null,
            'lastVisitTitle' => $elsewhere ? 'Last visit: '.ModerationListFormat::place($person->visit_country, $person->visit_city).' · '.$person->visit_started_at->format('d M Y, H:i') : null,
        ];
    }

    /**
     * The roles the list is narrowed to: every member's, never Persona.
     *
     * @return list<UserRole>
     */
    private static function roles(): array
    {
        return array_values(array_filter(UserRole::cases(), fn (UserRole $role): bool => $role !== UserRole::Persona));
    }

    /** Whatever a link or a forged update put here, read as something the page offers. */
    private function normalize(): void
    {
        $this->status = is_string($this->status) && array_key_exists($this->status, self::TABS) ? $this->status : 'all';
        $this->role = is_string($this->role) && in_array(UserRole::tryFrom($this->role), self::roles(), true) ? $this->role : '';
        $this->suspicious = filter_var($this->suspicious, FILTER_VALIDATE_BOOL);
        $this->q = is_string($this->q) ? mb_substr($this->q, 0, 100) : '';
        $this->pageNumber = ListPageNumber::from($this->pageNumber);

        $person = is_numeric($this->editing) ? User::query()->find((int) $this->editing) : null;
        $this->editing = $person !== null && UserResource::canEdit($person) ? (string) $person->id : '';
    }
}
