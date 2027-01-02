<?php

namespace App\Livewire\Admin;

use App\Enums\UserRole;
use App\Filament\Support\AdminShellNavigation;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * The Admin v2 sidebar, registered with the panel's sidebarLivewireComponent().
 *
 * One markup serves every width: the 300px sidebar from 1280px up, the 68px
 * icon rail between 1024px and 1280px, and the same sidebar as an overlay
 * drawer when the rail is expanded or below 1024px. Under the workspace sits
 * the admin search (GlobalSearch), which ⌘K / Ctrl+K focuses from anywhere,
 * opening the drawer first when the sidebar is collapsed. What it lists comes from
 * Filament's navigation through AdminShellNavigation, so a destination the
 * user may not open is never drawn. It runs no queries of its own: the
 * workspace is the panel's brand — the project's site name, read once per
 * request with the rest of its settings — and leads to the site's home page;
 * the account block reads the user already authenticated for this request.
 */
final class Sidebar extends Component
{
    /** Filament dispatches this when navigation, such as a badge, changes. */
    #[On('refresh-sidebar')]
    public function refresh(): void {}

    public function render(): View
    {
        $workspace = AdminShellNavigation::text(filament()->getBrandName());

        return view('livewire.admin.sidebar', [
            'workspace' => $workspace,
            'workspaceMark' => Str::upper(Str::substr($workspace, 0, 1)),
            'siteUrl' => route('feed'),
            'sections' => AdminShellNavigation::sections(),
            'account' => $this->account(),
            'logoutUrl' => filament()->getLogoutUrl(),
            // It searches posts, comments and people, none of which a translator may open.
            'hasGlobalSearch' => filament()->isGlobalSearchEnabled() && Gate::allows('moderate-content'),
        ]);
    }

    /**
     * @return array{name: string, email: string, role: ?string, initials: string}|null
     */
    private function account(): ?array
    {
        $user = filament()->auth()->user();

        if (! $user instanceof User) {
            return null;
        }

        $name = filament()->getUserName($user);

        return [
            'name' => $name,
            'email' => (string) $user->email,
            'role' => match ($user->role) {
                UserRole::Admin => 'Administrator',
                UserRole::Moderator => 'Moderator',
                UserRole::Translator => 'Translator',
                default => null,
            },
            'initials' => Str::of($name)
                ->explode(' ')
                ->filter()
                ->take(2)
                ->map(fn (string $part): string => Str::upper(Str::substr($part, 0, 1)))
                ->implode(''),
        ];
    }
}
