<?php

namespace App\Queries\Users;

use App\Actions\Moderation\MarkUserTrustedAction;
use App\Contracts\Persistence\RawSqlPersistenceBoundary;
use App\Contracts\Persistence\StablePaginationBoundary;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\Comment;
use App\Models\Post;
use App\Models\Report;
use App\Models\TrafficVisit;
use App\Models\User;
use App\Support\Database\LikePattern;
use App\Support\Privacy\IpAddressHash;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletingScope;

/**
 * The people moderation lists, a tab at a time: by status, or the trusted
 * ones, narrowed to a role, to the suspicious — the dashboard's Suspicious
 * users: shadowbanned, or with reported posts or comments — and by a search
 * over the username, the name and the email address, or for an IP address
 * (or its hash) the accounts that signed up or last visited from it. Newest
 * accounts first.
 *
 * Members only: a Persona is an account the site runs, not a member, so
 * none is listed or counted here — not in a tab's count, the restricted, the
 * suspicious nor a page. Personas have their own list (PersonasQuery), and
 * one is still moderated in the person's editor, which opens on any account.
 */
final class ModerationUsersQuery implements RawSqlPersistenceBoundary, StablePaginationBoundary
{
    /** The lists, in the order the tabs show them. */
    public const TABS = ['all', 'active', 'limited', 'banned', 'shadowbanned', 'deleted', 'trusted'];

    public const PER_PAGE = 25;

    /**
     * A page of one list, with each person's posts and comments, the votes
     * they cast on each, the reports they filed and those on their posts and
     * comments, and — for an account made before it kept where it was made
     * from — the place of the visit its sign-up was credited to.
     *
     * @return LengthAwarePaginator<int, User>
     */
    public function paginate(string $tab, string $search, ?UserRole $role, bool $suspicious, int $page): LengthAwarePaginator
    {
        $credited = fn (string $column): Builder => TrafficVisit::query()
            ->select("traffic_visits.{$column}")
            ->join('account_attributions', 'account_attributions.credited_visit_id', '=', 'traffic_visits.id')
            ->whereColumn('account_attributions.user_id', 'users.id')
            ->limit(1);

        return $this->narrowed($tab, $search, $role, $suspicious)
            ->addSelect([
                'users.*',
                'reports_on_content' => $this->reportsOnContent(),
                'credited_visit_country' => $credited('country'),
                'credited_visit_city' => $credited('city'),
            ])
            ->withCount(['posts', 'comments', 'postVotes', 'ratingVotes', 'commentVotes', 'filedReports as reports_filed_count'])
            // Accounts made at the same moment keep their place across pages.
            ->orderByDesc('users.created_at')
            ->orderByDesc('users.id')
            ->paginate(self::PER_PAGE, ['*'], 'page', max(1, $page));
    }

    /**
     * How many people each tab lists, before any search.
     *
     * @return array<string, int>
     */
    public function counts(): array
    {
        $counts = [];

        foreach (self::TABS as $tab) {
            $counts[$tab] = $this->onTab($this->members(), $tab)->count();
        }

        return $counts;
    }

    /** People under a living sanction: limited, banned or shadowbanned. */
    public function restricted(): int
    {
        return $this->members()->whereIn('users.status', [UserStatus::Limited, UserStatus::Banned, UserStatus::Shadowbanned])->count();
    }

    /** The people the Suspicious filter lists, as the dashboard card counts them. */
    public function suspicious(): int
    {
        return $this->narrowed('all', '', null, true)->count();
    }

    /** Moderators and administrators. */
    public function staff(): int
    {
        return User::query()->whereIn('role', [UserRole::Moderator, UserRole::Admin])->count();
    }

    /** How many reports there are on this person's posts and comments. */
    public function reportsOnContentOf(User $person): int
    {
        return (int) User::query()->whereKey($person->id)->addSelect(['reports_on_content' => $this->reportsOnContent()])->value('reports_on_content');
    }

    /**
     * The reports on the posts and comments of the person in the outer row,
     * their authors' deleted ones included.
     *
     * @return Builder<Report>
     */
    private function reportsOnContent(): Builder
    {
        return Report::query()
            ->selectRaw('count(*)')
            ->where(fn (Builder $targets) => $targets
                ->where(fn (Builder $posts) => $posts
                    ->where('reports.target_type', Post::class)
                    ->whereIn('reports.target_id', Post::query()->withoutGlobalScope(SoftDeletingScope::class)->select('posts.id')->whereColumn('posts.user_id', 'users.id')))
                ->orWhere(fn (Builder $comments) => $comments
                    ->where('reports.target_type', Comment::class)
                    ->whereIn('reports.target_id', Comment::query()->withoutGlobalScope(SoftDeletingScope::class)->select('comments.id')->whereColumn('comments.user_id', 'users.id'))));
    }

    /**
     * Every account but the Personas.
     *
     * @return Builder<User>
     */
    private function members(): Builder
    {
        return User::query()->where('users.role', '!=', UserRole::Persona);
    }

    /** @return Builder<User> */
    private function narrowed(string $tab, string $search, ?UserRole $role, bool $suspicious): Builder
    {
        $query = $this->onTab($this->members(), $tab);
        $search = trim($search);

        if ($role !== null) {
            $query->where('users.role', $role);
        }

        if ($suspicious) {
            // Reported content counts once its author has deleted it, too:
            // deleting what was reported is no way off this list.
            $query->where(fn (Builder $suspect) => $suspect
                ->where('users.status', UserStatus::Shadowbanned)
                ->orWhereHas('posts', fn (Builder $posts) => $posts->withoutGlobalScope(SoftDeletingScope::class)->where('reports_count', '>', 0))
                ->orWhereHas('comments', fn (Builder $comments) => $comments->withoutGlobalScope(SoftDeletingScope::class)->where('reports_count', '>', 0)));
        }

        $address = IpAddressHash::fromSearch($search, (string) config('app.key'));

        if ($address !== null) {
            $query->where(fn (Builder $shared) => $shared->where('users.signup_ip_hash', $address)->orWhere('users.visit_ip_hash', $address));
        } elseif ($search !== '') {
            $pattern = LikePattern::containing($search);

            $query->where(fn (Builder $matching) => $matching
                ->whereRaw("LOWER(users.username) LIKE LOWER(?) ESCAPE '!'", [$pattern])
                ->orWhereRaw("LOWER(users.name) LIKE LOWER(?) ESCAPE '!'", [$pattern])
                ->orWhereRaw("LOWER(users.email) LIKE LOWER(?) ESCAPE '!'", [$pattern]));
        }

        return $query;
    }

    /**
     * Trusted is the active people at or above the trusted level, as the
     * mark-trusted action and post publishing read it.
     *
     * @param  Builder<User>  $query
     * @return Builder<User>
     */
    private function onTab(Builder $query, string $tab): Builder
    {
        return match ($tab) {
            'active' => $query->where('users.status', UserStatus::Active),
            'limited' => $query->where('users.status', UserStatus::Limited),
            'banned' => $query->where('users.status', UserStatus::Banned),
            'shadowbanned' => $query->where('users.status', UserStatus::Shadowbanned),
            'deleted' => $query->where('users.status', UserStatus::Deleted),
            'trusted' => $query->where('users.status', UserStatus::Active)->where('users.trust_level', '>=', MarkUserTrustedAction::TRUSTED_LEVEL),
            default => $query,
        };
    }
}
