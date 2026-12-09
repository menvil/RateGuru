<?php

namespace App\Queries\Personas;

use App\Contracts\Persistence\RawSqlPersistenceBoundary;
use App\Contracts\Persistence\StablePaginationBoundary;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\PersonaProfile;
use App\Models\User;
use App\Support\Database\LikePattern;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;

/**
 * The Personas Content Studio runs, as their list reads them: every account with the
 * Persona role that is not deleted, newest first, narrowed by its status and
 * by a language it writes in, and searched over its username, its names and
 * the codes of its languages (`ru` finds every Persona that writes Russian).
 * A Persona without a profile yet writes in no language until its first save.
 */
final class PersonasQuery implements RawSqlPersistenceBoundary, StablePaginationBoundary
{
    public const PER_PAGE = 25;

    /** The statuses a Persona can be listed by: every living one. */
    public const STATUSES = [UserStatus::Active, UserStatus::Limited, UserStatus::Banned, UserStatus::Shadowbanned];

    /** What a language code looks like, as the site's locales name them. */
    private const LANGUAGE_CODE = '/\A[a-z]{2,3}\z/';

    /** What a Persona does on the site: what it posts, comments and votes on, each a row with the moment it was made. */
    public const ACTIVITY = ['posts', 'comments', 'postVotes', 'commentVotes'];

    /**
     * A page of Personas, each with its profile, its avatar, and what it has
     * done on the site: its posts and comments, the votes it cast on each,
     * and when it last did any of it (lastActivityOf()). A Persona never
     * signs in, so its last visit says nothing; what it last wrote or voted
     * on does.
     *
     * @return LengthAwarePaginator<int, User>
     */
    public function paginate(string $search, ?UserStatus $status, ?string $language, int $page): LengthAwarePaginator
    {
        $query = $this->narrowed($search, $status, $language)
            ->with(['personaProfile', 'avatarAsset.variants'])
            ->withCount(self::ACTIVITY);

        foreach (self::ACTIVITY as $relation) {
            $query->withMax($relation, 'created_at');
        }

        return $query
            // Personas made at the same moment keep their place across pages.
            ->orderByDesc('users.created_at')
            ->orderByDesc('users.id')
            ->paginate(self::PER_PAGE, ['users.*'], 'page', max(1, $page));
    }

    /**
     * The Personas a publication plan's author is chosen from: every living
     * one matching the search as the list's does, newest first, at most
     * $limit of them — never every Persona at once.
     *
     * @return Collection<int, User>
     */
    public function choices(string $search, int $limit): Collection
    {
        return $this->narrowed($search, null, null)
            ->with('avatarAsset.variants')
            ->orderByDesc('users.created_at')
            ->orderByDesc('users.id')
            ->limit(max(1, $limit))
            ->get(['users.*']);
    }

    /**
     * The active Personas a discussion's team is checked from, matching the
     * search as choices() does, newest first, at most $limit of them. A
     * Limited, Shadowbanned or Banned one is not offered for a new choice,
     * though a discussion saved by hand may still have one.
     *
     * @return Collection<int, User>
     */
    public function activeChoices(string $search, int $limit): Collection
    {
        return $this->narrowed($search, UserStatus::Active, null)
            ->with('avatarAsset.variants')
            ->orderByDesc('users.created_at')
            ->orderByDesc('users.id')
            ->limit(max(1, $limit))
            ->get(['users.*']);
    }

    /**
     * As many active Personas as asked for, at most, picked at random — the
     * team a discussion is written by when an administrator asks for a random
     * one, picked as the tree is generated. Never every Persona at once.
     *
     * @return Collection<int, User>
     */
    public function randomActive(int $count): Collection
    {
        return $this->personas()
            ->where('users.status', UserStatus::Active)
            ->with('avatarAsset.variants')
            ->inRandomOrder()
            ->limit(max(1, $count))
            ->get(['users.*']);
    }

    /**
     * The active Personas that write a language — their own or another — with
     * their profiles: who a thread's comment in that language may be given to.
     * Of any language when none is given, at most `$limit` drawn at random —
     * what a comment falls back on when nobody writes its language.
     *
     * @return Collection<int, User>
     */
    public function activeWriting(?string $language, int $limit = 200): Collection
    {
        $query = $this->personas()
            ->where('users.status', UserStatus::Active)
            ->with('personaProfile');

        if ($language === null) {
            return $query->inRandomOrder()->limit(max(1, $limit))->get(['users.*']);
        }

        return $query
            ->whereHas('personaProfile', fn (Builder $profile) => $profile->whereJsonContains('persona_profiles.languages', $language))
            ->orderBy('users.id')
            ->get(['users.*']);
    }

    /**
     * The ids of every active Persona, ascending: what a plan's random post
     * voters are drawn from, on the server. Never sent to a browser.
     *
     * @return list<int>
     */
    public function activeIds(): array
    {
        return $this->personas()
            ->where('users.status', UserStatus::Active)
            ->orderBy('users.id')
            ->pluck('users.id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();
    }

    /**
     * Which of these accounts are active Personas, in the order given: who
     * may join a game's content set.
     *
     * @param  list<int>  $ids
     * @return list<int>
     */
    public function activeAmong(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $active = $this->personas()
            ->where('users.status', UserStatus::Active)
            ->whereKey($ids)
            ->pluck('users.id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();

        return array_values(array_intersect($ids, $active));
    }

    /**
     * Which of these accounts are Personas still, whatever their status, in
     * the order given: who may stand on a duel's ladder.
     *
     * @param  list<int>  $ids
     * @return list<int>
     */
    public function personasAmong(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $personas = $this->personas()->whereKey($ids)->pluck('users.id')->map(fn (mixed $id): int => (int) $id)->all();

        return array_values(array_intersect($ids, $personas));
    }

    /** How many active Personas there are: what a random team is picked among. */
    public function activeCount(): int
    {
        return $this->personas()->where('users.status', UserStatus::Active)->count();
    }

    /** The active Persona with this id, if there is one: what a discussion's team, or a new comment's author, may be. */
    public function active(int $id): ?User
    {
        return $this->personas()->where('users.status', UserStatus::Active)->whereKey($id)->first();
    }

    /** The living Persona with this id, if there is one: what a publication plan's author may be. */
    public function choosable(int $id): ?User
    {
        return $this->personas()->whereKey($id)->first();
    }

    /** How many Personas there are, whatever their status: what the Users area's Personas tab counts. */
    public function count(): int
    {
        return $this->personas()->count();
    }

    /**
     * The figures the list's header shows besides the languages covered:
     * every Persona, and the ones that posted, commented or voted since
     * today began, in the application's timezone.
     *
     * @return array{total: int, activeToday: int}
     */
    public function stats(): array
    {
        $since = now()->startOfDay();

        return [
            'total' => $this->personas()->count(),
            'activeToday' => $this->personas()
                ->where(function (Builder $active) use ($since): void {
                    foreach (self::ACTIVITY as $relation) {
                        $active->orWhereHas($relation, fn (Builder $made) => $made->where('created_at', '>=', $since));
                    }
                })
                ->count(),
        ];
    }

    /**
     * When a Persona of a page (paginate()) last posted, commented or voted:
     * the newest of those moments, or none for one that has done nothing yet.
     */
    public static function lastActivityOf(User $persona): ?CarbonImmutable
    {
        $moments = array_filter(array_map(
            fn (string $relation): mixed => $persona->getAttribute(Str::snake($relation).'_max_created_at'),
            self::ACTIVITY,
        ));

        return $moments === [] ? null : max(array_map(fn (mixed $moment): CarbonImmutable => CarbonImmutable::parse($moment), $moments));
    }

    /**
     * How many Personas write in each language, a Persona counted in each of
     * its own: only the languages some Persona writes in, in the order the
     * site lists its languages (config/locales.php), any other code after.
     *
     * @return array<string, int>
     */
    public function languages(): array
    {
        $counts = [];

        PersonaProfile::query()
            ->whereIn('persona_profiles.user_id', $this->personas()->select('users.id'))
            ->pluck('languages')
            ->each(function (mixed $languages) use (&$counts): void {
                foreach (array_unique(array_filter((array) $languages, is_string(...))) as $code) {
                    $counts[$code] = ($counts[$code] ?? 0) + 1;
                }
            });

        $order = array_flip(array_map(strval(...), array_keys((array) config('locales.supported'))));
        uksort($counts, fn (string $a, string $b): int => [$order[$a] ?? PHP_INT_MAX, $a] <=> [$order[$b] ?? PHP_INT_MAX, $b]);

        return $counts;
    }

    /** @return Builder<User> */
    private function personas(): Builder
    {
        return User::query()
            ->where('users.role', UserRole::Persona)
            ->withoutTombstoned();
    }

    /** @return Builder<User> */
    private function narrowed(string $search, ?UserStatus $status, ?string $language): Builder
    {
        $query = $this->personas();
        $search = trim($search);

        if ($status !== null) {
            $query->where('users.status', $status);
        }

        if ($language !== null) {
            $query->whereHas('personaProfile', fn (Builder $profile) => $profile->whereJsonContains('persona_profiles.languages', $language));
        }

        if ($search !== '') {
            $term = ltrim($search, '@');
            $pattern = LikePattern::containing($term);
            $code = mb_strtolower($term);

            $query->where(fn (Builder $matching) => $matching
                ->whereRaw("LOWER(users.username) LIKE LOWER(?) ESCAPE '!'", [$pattern])
                ->orWhereRaw("LOWER(users.name) LIKE LOWER(?) ESCAPE '!'", [$pattern])
                ->orWhereRaw("LOWER(users.display_name) LIKE LOWER(?) ESCAPE '!'", [$pattern])
                ->when(preg_match(self::LANGUAGE_CODE, $code) === 1, fn (Builder $languages) => $languages
                    ->orWhereHas('personaProfile', fn (Builder $profile) => $profile->whereJsonContains('persona_profiles.languages', $code))));
        }

        return $query;
    }
}
