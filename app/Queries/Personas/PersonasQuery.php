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
use Closure;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Arr;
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
     * The Personas a publication plan's author is chosen from, with their
     * profiles: every living one matching the search as the list's does, at
     * most $limit of them — never every Persona at once. Those that write
     * the post's language come first, newest first, then the others, newest
     * first: the post's own cohort is offered before anyone else, and anyone
     * may still be chosen — the one whose username the search is exactly
     * before them all.
     *
     * @return Collection<int, User>
     */
    public function choices(string $search, int $limit, ?string $language = null): Collection
    {
        return $this->writersFirst(fn (?string $writing): Builder => $this->narrowed($search, null, $writing), $search, $limit, $language);
    }

    /**
     * The active Personas a new choice in a plan — a comment's Persona, a
     * voter chosen by hand — or a game's set is made from, matching the
     * search as choices() does, with their profiles, at most $limit of them:
     * those that write the post's language first when one is given, newest
     * first, then the others, newest first. A Limited, Shadowbanned or Banned
     * one is not offered for a new choice, though a discussion saved by hand
     * may still have one.
     *
     * @return Collection<int, User>
     */
    public function activeChoices(string $search, int $limit, ?string $language = null): Collection
    {
        return $this->writersFirst(fn (?string $writing): Builder => $this->narrowed($search, UserStatus::Active, $writing), $search, $limit, $language);
    }

    /**
     * One active Persona drawn at random — one that writes the language when
     * one is given — none of those left out; none when none is left. A
     * bounded draw, never every Persona read to pick one: what a post's
     * author is drawn from.
     *
     * @param  list<int>  $leftOut
     */
    public function randomActiveId(?string $language, array $leftOut = []): ?int
    {
        $id = $this->personas()
            ->where('users.status', UserStatus::Active)
            ->when($language !== null && $language !== '', fn (Builder $writing) => $writing
                ->whereHas('personaProfile', fn (Builder $profile) => $profile->whereJsonContains('persona_profiles.languages', $language)))
            ->whereKeyNot($leftOut)
            ->inRandomOrder()
            ->value('users.id');

        return $id !== null ? (int) $id : null;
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
     * The ids of every active Persona, ascending: what a plan's random
     * voters are drawn from and counted among, on the server — those that
     * write the post's language first (activeIdsWriting()). Never sent to a
     * browser.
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
     * The ids of the active Personas that write a language — their own or
     * another — ascending: the post's cohort, who its author, its commenters
     * and its voters are drawn from first. Read as activeWriting() reads a
     * language, so it means the same on every database the site runs on.
     *
     * @return list<int>
     */
    public function activeIdsWriting(string $language): array
    {
        return $this->personas()
            ->where('users.status', UserStatus::Active)
            ->whereHas('personaProfile', fn (Builder $profile) => $profile->whereJsonContains('persona_profiles.languages', $language))
            ->orderBy('users.id')
            ->pluck('users.id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();
    }

    /**
     * The ids of every active Persona, those that write the language first
     * and the others after: a post's cohort, and everyone else only once it
     * is exhausted. Each part is in the order `$order` puts it — given the
     * part's ids ascending — or at random when none is given; a caller whose
     * draw must repeat passes the seeded order it draws with. Of no
     * language, every active Persona in that order.
     *
     * @param  (Closure(list<int>): list<int>)|null  $order
     * @return list<int>
     */
    public function activeIdsWritingFirst(?string $language, ?Closure $order = null): array
    {
        $order ??= fn (array $ids): array => Arr::shuffle($ids);
        $everyone = $this->activeIds();
        $writing = $language !== null && $language !== '' ? $this->activeIdsWriting($language) : [];

        return [...$order($writing), ...$order(array_values(array_diff($everyone, $writing)))];
    }

    /** Whether this account is a living Persona that writes the language, its own or another: an author that may stay a post's in it. */
    public function writes(int $id, string $language): bool
    {
        return $this->personas()
            ->whereKey($id)
            ->whereHas('personaProfile', fn (Builder $profile) => $profile->whereJsonContains('persona_profiles.languages', $language))
            ->exists();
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

    /**
     * At most $limit of the Personas `$narrowed` gives, those that write the
     * language first, newest first, then the others, newest first — of no
     * language, newest first alone: the post's own cohort offered before
     * anyone else, and anyone still to be chosen. The one whose username the
     * search is exactly — an `@` before it or not, in any case — leads
     * whatever it writes: a search that also reads as a language code
     * (`ru`) never has the cohort push the Persona asked for out of the list.
     *
     * @param  Closure(?string): Builder<User>  $narrowed  the Personas to choose among, of those that write a language when given one
     * @return Collection<int, User>
     */
    private function writersFirst(Closure $narrowed, string $search, int $limit, ?string $language): Collection
    {
        $limit = max(1, $limit);
        $username = ltrim(trim($search), '@');
        $found = $username !== ''
            ? $this->newestChoices($narrowed(null)->whereRaw('LOWER(users.username) = LOWER(?)', [$username]), $limit)
            : (new User)->newCollection();

        // Each part only while there is room; one in hand already is never listed twice. With fewer than the
        // limit writing the language, every one of them is in hand: the others are everyone else.
        foreach ($language !== null && $language !== '' ? [$language, null] : [null] as $writing) {
            if ($found->count() >= $limit) {
                break;
            }

            $found = $found->concat($this->newestChoices($narrowed($writing)->whereKeyNot($found->modelKeys()), $limit - $found->count()));
        }

        return $found;
    }

    /**
     * At most $limit of these Personas, newest first, each with its avatar
     * and its profile: a part of what choices() and activeChoices() offer.
     *
     * @param  Builder<User>  $query
     * @return Collection<int, User>
     */
    private function newestChoices(Builder $query, int $limit): Collection
    {
        return $query
            ->with(['avatarAsset.variants', 'personaProfile'])
            ->orderByDesc('users.created_at')
            ->orderByDesc('users.id')
            ->limit($limit)
            ->get(['users.*']);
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
