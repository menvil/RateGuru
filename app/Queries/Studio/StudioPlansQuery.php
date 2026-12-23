<?php

namespace App\Queries\Studio;

use App\Contracts\Persistence\RawSqlPersistenceBoundary;
use App\Contracts\Persistence\StablePaginationBoundary;
use App\Enums\StudioPlanKind;
use App\Enums\StudioPlanStatus;
use App\Models\StudioPlan;
use App\Support\Database\LikePattern;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletingScope;

/**
 * Content Studio's publication plans, as Publications & plans reads them:
 * the most recently saved first, narrowed by their status, by their kind —
 * a new post, or comments for a post already published — and by whether
 * they have a photo, and searched over their title, their id (`#123` or
 * `123`) and their author's username and names. A deleted author is never
 * found by what its account was called.
 */
final class StudioPlansQuery implements RawSqlPersistenceBoundary, StablePaginationBoundary
{
    public const PER_PAGE = 25;

    /**
     * A page of plans, each with its author, the author's avatar and its
     * photo — everything a row draws, loaded once for the page.
     *
     * @return LengthAwarePaginator<int, StudioPlan>
     */
    public function paginate(string $search, ?StudioPlanStatus $status, ?bool $withImage, int $page, ?StudioPlanKind $kind = null): LengthAwarePaginator
    {
        return $this->narrowed($search, $status, $withImage, $kind)
            // A boost's picture and name are its post's, read once for the page, a post deleted since among them.
            ->with(['author.avatarAsset.variants', 'imageAsset.variants', 'targetPost' => fn ($post) => $post->withTrashed()->with('imageAsset.variants')])
            // Plans saved at the same moment keep their place across pages.
            ->orderByDesc('studio_plans.updated_at')
            ->orderByDesc('studio_plans.id')
            ->paginate(self::PER_PAGE, ['studio_plans.*'], 'page', max(1, $page));
    }

    /**
     * The figures the list's header shows: every plan, the drafts, and how
     * many have a photo and an author so far.
     *
     * @return array{total: int, drafts: int, withImage: int, withAuthor: int}
     */
    public function stats(): array
    {
        return [
            'total' => StudioPlan::query()->count(),
            'drafts' => StudioPlan::query()->where('status', StudioPlanStatus::Draft)->count(),
            'withImage' => self::pictured(StudioPlan::query(), true)->count(),
            'withAuthor' => StudioPlan::query()->whereNotNull('author_user_id')->count(),
        ];
    }

    /** @return Builder<StudioPlan> */
    private function narrowed(string $search, ?StudioPlanStatus $status, ?bool $withImage, ?StudioPlanKind $kind): Builder
    {
        $query = StudioPlan::query();
        $search = trim($search);

        if ($status !== null) {
            $query->where('studio_plans.status', $status);
        }

        if ($kind !== null) {
            $query->where('studio_plans.kind', $kind);
        }

        if ($withImage !== null) {
            self::pictured($query, $withImage);
        }

        if ($search !== '') {
            $id = self::idIn($search);
            $title = LikePattern::containing($search);
            $name = LikePattern::containing(ltrim($search, '@'));

            $query->where(fn (Builder $matching) => $matching
                ->when($id !== null, fn (Builder $byId) => $byId->orWhere('studio_plans.id', $id))
                ->orWhereRaw("LOWER(studio_plans.title) LIKE LOWER(?) ESCAPE '!'", [$title])
                // A boost goes by its post's title.
                ->orWhere(fn (Builder $boosts) => $boosts->where('studio_plans.kind', StudioPlanKind::Boost)
                    ->whereHas('targetPost', fn (Builder $post) => $post->withoutGlobalScope(SoftDeletingScope::class)->whereRaw("LOWER(posts.title) LIKE LOWER(?) ESCAPE '!'", [$title])))
                ->orWhereHas('author', fn (Builder $author) => $author
                    ->withoutTombstoned()
                    ->where(fn (Builder $called) => $called
                        ->whereRaw("LOWER(users.username) LIKE LOWER(?) ESCAPE '!'", [$name])
                        ->orWhereRaw("LOWER(users.display_name) LIKE LOWER(?) ESCAPE '!'", [$name])
                        ->orWhereRaw("LOWER(users.name) LIKE LOWER(?) ESCAPE '!'", [$name]))));
        }

        return $query;
    }

    /** `#123` or `123` names a plan; anything else — or a number too long to be an id — names none. */
    /**
     * The plans with a picture, or without one: a publication's own, a
     * boost's its post's — a post deleted since too. The count and the
     * filter read it alike.
     *
     * @param  Builder<StudioPlan>  $query
     * @return Builder<StudioPlan>
     */
    private static function pictured(Builder $query, bool $with): Builder
    {
        $boostPicture = fn (Builder $boosts) => $boosts->where('studio_plans.kind', StudioPlanKind::Boost)
            ->whereHas('targetPost', fn (Builder $post) => $post->withoutGlobalScope(SoftDeletingScope::class)->whereNotNull('posts.image_asset_id'));

        return $with
            ? $query->where(fn (Builder $pictured) => $pictured->whereNotNull('studio_plans.image_asset_id')->orWhere($boostPicture))
            : $query->whereNull('studio_plans.image_asset_id')->whereNot($boostPicture);
    }

    private static function idIn(string $search): ?int
    {
        $digits = ltrim($search, '#');

        return preg_match('/\A[0-9]{1,18}\z/', $digits) === 1 ? (int) $digits : null;
    }
}
