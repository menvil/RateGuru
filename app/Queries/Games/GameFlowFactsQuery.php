<?php

namespace App\Queries\Games;

use App\Enums\GameFlowStepType;
use App\Models\GameContentSet;
use App\Models\GameRoundPersonaPick;
use App\Models\Post;
use App\Models\Tag;
use App\Models\User;
use App\Queries\Categories\ActiveCategorySlugsQuery;
use App\Support\Games\Flow\DuelStepSettings;
use App\Support\Games\Flow\FlowFacts;
use App\Support\Games\Flow\FlowStepDraft;
use App\Support\Games\Flow\InternalPath;
use App\Support\Rating\RatingConfigurationManager;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Throwable;

/**
 * What the flow rules need to know of the site about a flow's steps: the
 * posts they link to, the rating groups, categories and tags that are active,
 * whether the page addresses they name are pages of this site, and the
 * content sets and Personas a Duel's ladder names — a set only when it is the
 * game's.
 */
final class GameFlowFactsQuery
{
    public function __construct(
        private readonly RatingConfigurationManager $ratings,
        private readonly ActiveCategorySlugsQuery $categories,
    ) {}

    /** @param  list<FlowStepDraft>  $steps */
    public function for(array $steps, int $gameId): FlowFacts
    {
        $postIds = [];
        $paths = [];
        $setIds = [];
        $personaIds = [];

        foreach ($steps as $step) {
            if ($step->type !== GameFlowStepType::Duel) {
                continue;
            }

            $duel = DuelStepSettings::of($step->settings);

            foreach ($duel->rungs as $rung) {
                $setIds[] = $rung['set'];
                $personaIds[] = $rung['persona'];
            }

            array_push($setIds, ...$duel->rematchSets);
        }

        foreach ($steps as $step) {
            $postId = $step->setting('post_id');

            if (is_int($postId)) {
                $postIds[] = $postId;
            }

            $path = (string) $step->setting('path');

            if ($path !== '') {
                $paths[$path] = $this->isPage($path);
            }
        }

        $posts = [];

        if ($postIds !== []) {
            $postIds = array_values(array_unique($postIds));
            // Which of them are published, read at once; a deleted one never is.
            $published = Post::query()->published()->whereIn('id', $postIds)->pluck('id')->map(fn (mixed $id): int => (int) $id)->flip()->all();
            $posts = Post::withTrashed()->whereIn('id', $postIds)->get(['id', 'title', 'deleted_at'])
                ->mapWithKeys(fn (Post $post): array => [(int) $post->id => ['title' => (string) $post->title, 'published' => ! $post->trashed() && isset($published[(int) $post->id])]])
                ->all();
        }

        return new FlowFacts(
            posts: $posts,
            ratingGroups: $this->ratings->activeGroups()->pluck('key')->map(fn ($key): string => (string) $key)->values()->all(),
            categories: $this->categories->get(),
            tags: Tag::query()->pluck('slug')->map(fn ($slug): string => (string) $slug)->values()->all(),
            paths: $paths,
            sets: $this->sets(array_values(array_unique($setIds)), $gameId),
            personas: $this->personas(array_values(array_unique($personaIds))),
        );
    }

    /**
     * The content sets named, each with the Personas who chose in every one
     * of its rounds; a set of another game is left out, as if it were gone.
     *
     * @param  list<int>  $ids
     * @return array<int, array{name: string, archived: bool, rounds: int, scored: int, answered: list<int>}>
     */
    private function sets(array $ids, int $gameId): array
    {
        if ($ids === []) {
            return [];
        }

        $sets = GameContentSet::query()->whereKey($ids)->where('game_id', $gameId)
            ->withCount(['rounds', 'rounds as scored_rounds_count' => fn ($query) => $query->where('unscored', false)])
            ->get();
        // How many rounds each Persona chose in, by set: counted here, a few thousand rows at most.
        $chosen = GameRoundPersonaPick::query()
            ->join('game_rounds', 'game_rounds.id', '=', 'game_round_persona_picks.round_id')
            ->whereIn('game_rounds.content_set_id', $sets->modelKeys())
            ->get(['game_rounds.content_set_id', 'game_round_persona_picks.persona_user_id'])
            ->countBy(fn (GameRoundPersonaPick $pick): string => $pick->getAttribute('content_set_id').':'.$pick->persona_user_id);
        $facts = [];

        foreach ($sets as $set) {
            $rounds = (int) $set->getAttribute('rounds_count');
            $facts[(int) $set->id] = [
                'name' => $set->name,
                'archived' => $set->isArchived(),
                'rounds' => $rounds,
                'scored' => (int) $set->getAttribute('scored_rounds_count'),
                'answered' => $chosen
                    ->filter(fn (int $count, string $place): bool => $rounds > 0 && $count === $rounds && str_starts_with($place, $set->id.':'))
                    ->keys()
                    ->map(fn (string $place): int => (int) explode(':', $place)[1])
                    ->values()
                    ->all(),
            ];
        }

        return $facts;
    }

    /**
     * @param  list<int>  $ids
     * @return array<int, array{name: string, persona: bool}>
     */
    private function personas(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return User::query()->whereKey($ids)->get(['id', 'username', 'role'])
            ->mapWithKeys(fn (User $user): array => [(int) $user->id => ['name' => '@'.$user->username, 'persona' => $user->isPersona()]])
            ->all();
    }

    /** Whether a local path is one of the site's pages a flow may send a visitor to. */
    public function isPage(string $path): bool
    {
        if (! InternalPath::isLocal($path)) {
            return false;
        }

        try {
            return InternalPath::allows(Route::getRoutes()->match(Request::create((string) parse_url($path, PHP_URL_PATH)))->getName());
        } catch (Throwable) {
            return false;
        }
    }
}
