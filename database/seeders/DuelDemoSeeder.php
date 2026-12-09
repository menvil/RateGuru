<?php

namespace Database\Seeders;

use App\Actions\Games\ApplyGameTrafficAction;
use App\Actions\Games\ChangeGameFlowAction;
use App\Actions\Games\ChangeGameStatusAction;
use App\Actions\Games\CreateContentSetAction;
use App\Actions\Games\MoveGameAttemptAction;
use App\Actions\Games\PublishGameVersionAction;
use App\Actions\Games\RecordDuelAnswerAction;
use App\Actions\Games\RecordGameAnswerAction;
use App\Actions\Games\RecordGameInteractionAction;
use App\Actions\Games\SaveContentSetAction;
use App\Actions\Games\SaveGameFlowAction;
use App\Actions\Games\StartDuelAction;
use App\Actions\Games\StartGameAttemptAction;
use App\Actions\Personas\CreatePersonaAction;
use App\Data\Games\ContentSetDraft;
use App\Data\Games\GameFlowDraft;
use App\Data\Personas\PersonaData;
use App\Enums\GameAudience;
use App\Enums\GameDuelPhase;
use App\Enums\GameEventType;
use App\Enums\GameFlowStepType;
use App\Enums\GameOptionSource;
use App\Enums\GameRoundMode;
use App\Enums\GameStatus;
use App\Exceptions\Games\CannotPlayGameException;
use App\Models\Game;
use App\Models\GameAttempt;
use App\Models\GameContentSet;
use App\Models\GameDuel;
use App\Models\GameFlow;
use App\Models\GameVersion;
use App\Models\Post;
use App\Models\User;
use App\Queries\Personas\PersonasQuery;
use App\Support\Games\Duel\DuelLadderState;
use App\Support\Games\Flow\DuelStepSettings;
use App\Support\Games\Flow\FlowStepDraft;
use App\Support\Games\Flow\GameFlowRunner;
use App\Support\Games\Play\GameVisitor;
use App\Support\Games\Results\ResultProfileCoverage;
use App\Support\Settings\ProjectSettingsManager;
use Database\Seeders\Support\DecidedPostPairs;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * A Duel added to the demo game, “Trust Your Taste” (GamesDemoSeeder's,
 * made first when it isn't there), the way an administrator would add it:
 *
 * - forty Content Studio Personas;
 * - thirty of them answering the game's main set, their strengths spread
 *   from none right to all right, so a result can say "better than N%"; a
 *   main set still empty gets five pairs first;
 * - three ladder sets and a rematch set, each of five other pairs, the
 *   rivals' Personas answering them with targets rising to the boss
 *   (2, 3 and 4 of 5), and a few more Personas on each;
 * - a flow "With a Duel": the game's flow with a Duel right after Full
 *   Result — the three rivals, one rematch, the gate before the boss;
 * - a version with it, given all the traffic, after the game's version
 *   without it (published first when there is none); the game live and
 *   games switched on;
 * - sixty guests' plays of the version with the Duel through the game's own
 *   actions — some passing the Duel by, some losing, some leaving at the
 *   gate, some beating the boss — for its Analytics.
 *
 * Its pairs need posts the crowd has decided between, twenty-five pairs of
 * them, so run the large dataset and the demo accounts first:
 *
 *     php artisan db:seed --class=DemoFillSeeder
 *     php artisan db:seed --class=DuelDemoSeeder
 *
 * Safe to run again: once the game has its Duel flow, it is left as it is.
 * Local and testing environments only.
 */
class DuelDemoSeeder extends Seeder
{
    public const FLOW = 'With a Duel';

    private const ROUNDS = 5;

    /** The main set, three ladder sets and a rematch set. */
    private const SETS = 5;

    private const PERSONAS = 40;

    private const ON_MAIN = 30;

    /** What the ladder's rivals match on their sets: rising to the boss. */
    private const TARGETS = [2, 3, 4];

    private const PLAYS = 60;

    private const NAMES = [
        'Alex Rivera', 'Jessica Moon', 'Mike Tanner', 'Nina Park', 'Oscar Bell', 'Priya Shah', 'Quinn Hart', 'Rosa Vega',
        'Sam Ortiz', 'Tara Wells', 'Umar Haddad', 'Vera Lind', 'Will Archer', 'Xena Cole', 'Yuri Volkov', 'Zoe Grant',
        'Liam Brooks', 'Mia Chen', 'Noah Price', 'Olivia Reyes', 'Paul Dixon', 'Ruby Shaw', 'Sean Kerr', 'Tess Lowe',
        'Ivan Petrov', 'Hana Sato', 'Leo Marsh', 'Ada Novak', 'Ben Foster', 'Cleo James', 'Dev Malik', 'Ella Ward',
        'Finn Doyle', 'Gia Russo', 'Hugo Klein', 'Iris Bloom', 'Jack Noble', 'Kara Quinn', 'Luca Romano', 'Maya Ford',
    ];

    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            return;
        }

        $admin = User::query()->where('email', 'admin@rateguru.test')->first();

        if ($admin === null) {
            $this->command?->warn('Seed the demo accounts first (php artisan db:seed); no Duel was added.');

            return;
        }

        $pairs = DecidedPostPairs::take(self::ROUNDS * self::SETS);

        if (count($pairs) < self::ROUNDS * self::SETS) {
            $this->command?->warn('Too few posts the crowd decided between for '.(self::ROUNDS * self::SETS).' pairs; run DemoFillSeeder first. No Duel was added.');

            return;
        }

        if (! Game::query()->where('slug', GamesDemoSeeder::SLUG)->exists()) {
            $this->call(GamesDemoSeeder::class);
        }

        $game = Game::query()->where('slug', GamesDemoSeeder::SLUG)->first();

        if ($game === null) {
            $this->command?->warn('The demo game could not be made; no Duel was added.');

            return;
        }

        if ($game->flows()->where('name', self::FLOW)->exists()) {
            $this->command?->info('Trust Your Taste already has its Duel; nothing was changed.');

            return;
        }

        // All of it or nothing: a run cut short leaves no Duel flow behind to stop the next one.
        try {
            $withDuel = DB::transaction(fn (): ?GameVersion => $this->addDuel($admin, $game, $pairs));
        } finally {
            // The settings read again as the transaction left them, committed or rolled back.
            app(ProjectSettingsManager::class)->flush();
        }

        if ($withDuel === null) {
            return;
        }

        $this->command?->info('Trust Your Taste is live at /games/'.GamesDemoSeeder::SLUG." with its Duel: V{$withDuel->number} takes every visitor; the versions before it are the game without the Duel.");
    }

    /**
     * The Duel added to the game, its versions published and given the
     * traffic, the game live, and guests' plays of it — or null, and nothing
     * changed, where the main set's rounds can't be answered.
     *
     * @param  list<array{0: Post, 1: Post}>  $pairs
     */
    private function addDuel(User $admin, Game $game, array $pairs): ?GameVersion
    {
        // The game as its players have it: the newest version's set and flow, or, before any, its first ones.
        $newest = $game->versions()->orderByDesc('number')->first();
        $main = $newest !== null ? GameContentSet::query()->findOrFail($newest->content_set_id) : $game->contentSets()->whereNull('archived_at')->orderBy('id')->firstOrFail();
        $mainFlow = $newest !== null ? GameFlow::query()->findOrFail($newest->flow_id) : $game->flows()->orderBy('id')->firstOrFail();
        $chunks = array_chunk($pairs, self::ROUNDS);
        $main = $main->fresh(['rounds.options', 'profiles']);
        $answers = $main->rounds->isEmpty() ? [] : $this->crowdPicks(ContentSetDraft::of($main)->rounds);

        if ($answers === null) {
            $this->command?->warn('A round of the main set isn\'t two of the site\'s posts, so Personas can\'t answer it; no Duel was added.');

            return null;
        }

        $personas = $this->personas($admin);
        $onMain = $this->spread(array_slice($personas, 0, self::ON_MAIN), $answers === [] ? self::ROUNDS : count($answers));

        if ($answers === []) {
            $this->fill($admin, $main, $chunks[0], $onMain);
        } else {
            // The main set as it stands, its Personas' answers added.
            $data = ContentSetDraft::of($main);
            app(SaveContentSetAction::class)->handle($admin, $main, new ContentSetDraft($data->scoring, $data->rounds, $data->profiles, $this->picks($answers, $onMain)), (int) $main->lock_version);
        }

        $sets = [];

        foreach (['Ladder · Rival 1', 'Ladder · Rival 2', 'Ladder · Boss', 'Rematch'] as $index => $name) {
            $set = app(CreateContentSetAction::class)->handle($admin, $game->fresh(), $name);
            // The rivals answer every set — their own at their target, the rematch set too — and a few others join each.
            $strengths = [];

            foreach (self::TARGETS as $rung => $target) {
                $strengths[$personas[$rung]->id] = $index === 3 || $index === $rung ? $target : random_int(1, 3);
            }

            foreach (array_slice($personas, self::ON_MAIN + $index * 2, 2) as $extra) {
                $strengths[$extra->id] = random_int(0, self::ROUNDS);
            }

            $this->fill($admin, $set, $chunks[$index + 1], $strengths);
            $sets[] = $set;
        }

        $duelFlow = $this->duelFlow($admin, $game, $mainFlow, $personas, $sets);

        // The game without the Duel stays a version of its own, to compare with.
        if ($newest === null) {
            app(PublishGameVersionAction::class)->handle($admin, $game->fresh(), (int) $main->id, (int) $mainFlow->id);
        }

        $withDuel = app(PublishGameVersionAction::class)->handle($admin, $game->fresh(), (int) $main->id, (int) $duelFlow->id);

        foreach (GameAudience::cases() as $audience) {
            app(ApplyGameTrafficAction::class)->handle($admin, $game->fresh(), $audience, [(int) $withDuel->id => 100]);
        }

        app(ChangeGameStatusAction::class)->handle($admin, $game->fresh(), GameStatus::Live);
        $settings = app(ProjectSettingsManager::class)->lockedRow();
        $settings->forceFill(['feature_flags' => [...($settings->feature_flags ?? []), 'allow_games' => true]])->save();
        // The guests' plays below read games switched on.
        app(ProjectSettingsManager::class)->flush();

        $this->plays($game->fresh());

        return $withDuel;
    }

    /**
     * Each round's crowd pick, by round key, read from its two posts: the
     * better liked one's place — or null when a round isn't two posts.
     *
     * @param  list<array<string, mixed>>  $rounds  as ContentSetDraft has them
     * @return array<string, int>|null
     */
    private function crowdPicks(array $rounds): ?array
    {
        $answers = [];

        foreach ($rounds as $round) {
            $ids = array_map(fn (array $option): int => (int) ($option['post_id'] ?? 0), $round['options']);
            $posts = Post::query()->whereKey($ids)->get()->keyBy('id');

            if (count($ids) !== 2 || ! isset($posts[$ids[0]], $posts[$ids[1]])) {
                return null;
            }

            $answers[(string) $round['key']] = DecidedPostPairs::crowdPick($posts[$ids[0]], $posts[$ids[1]]);
        }

        return $answers;
    }

    /**
     * Forty active Personas: those there are, and new ones made through
     * Content Studio's own action to make up the number.
     *
     * @return list<User>
     */
    private function personas(User $admin): array
    {
        $ids = app(PersonasQuery::class)->activeIds();

        foreach (self::NAMES as $name) {
            if (count($ids) >= self::PERSONAS) {
                break;
            }

            $ids[] = (int) app(CreatePersonaAction::class)->handle($admin, new PersonaData(displayName: $name, bio: 'Has opinions about pictures.', languages: [(string) config('locales.default')]))->id;
        }

        return User::query()->whereKey($ids)->orderBy('id')->get()->all();
    }

    /**
     * Strengths spread from none right to all of the set's rounds right over
     * these Personas.
     *
     * @param  list<User>  $personas
     * @return array<int, int> by Persona id
     */
    private function spread(array $personas, int $rounds): array
    {
        $strengths = [];

        foreach ($personas as $index => $persona) {
            $strengths[(int) $persona->id] = (int) round($index * $rounds / max(1, count($personas) - 1));
        }

        return $strengths;
    }

    /**
     * A set's five rounds of these pairs, its result profiles, and the
     * Personas' choices — each matching the crowd in as many rounds as its
     * strength — saved as the Content tab saves them.
     *
     * @param  list<array{0: Post, 1: Post}>  $pairs
     * @param  array<int, int>  $strengths  by Persona id
     */
    private function fill(User $admin, GameContentSet $set, array $pairs, array $strengths): void
    {
        $rounds = [];
        $answers = [];

        foreach ($pairs as $index => [$a, $b]) {
            $key = 'r'.($index + 1);
            $option = fn (Post $post): array => ['source' => GameOptionSource::Post->value, 'post_id' => (int) $post->id, 'asset_id' => null, 'label' => '', 'is_correct' => false];
            $rounds[] = [
                'id' => null, 'key' => $key, 'internal_name' => 'Round '.($index + 1), 'question' => 'Which one did people like more?',
                'description' => '', 'reveal_message' => '', 'mode' => GameRoundMode::Crowd->value, 'unscored' => false, 'show_crowd' => true,
                'options' => [$option($a), $option($b)],
            ];
            $answers[$key] = DecidedPostPairs::crowdPick($a, $b);
        }

        $personas = $this->picks($answers, $strengths);
        $names = ResultProfileCoverage::suggestedNames(self::ROUNDS);
        $profiles = [];

        foreach (ResultProfileCoverage::suggestedRanges(self::ROUNDS) as $index => $range) {
            $suggested = ResultProfileCoverage::SUGGESTED[$names[$index]];
            $profiles[] = [
                'id' => null, 'key' => Str::slug($suggested['name']), 'name' => $suggested['name'], 'description' => $suggested['description'],
                'min' => $range['min'], 'max' => $range['max'], 'icon' => $suggested['icon'], 'share_text' => 'I got {profile} in {game}.', 'share_asset_id' => null,
            ];
        }

        $set = $set->fresh();
        app(SaveContentSetAction::class)->handle($admin, $set, new ContentSetDraft(
            scoring: ['points_per_round' => 1, 'crowd_min_votes' => (int) $set->crowd_min_votes, 'crowd_min_gap' => (int) $set->crowd_min_gap],
            rounds: $rounds,
            profiles: $profiles,
            personas: $personas,
        ), (int) $set->lock_version);
    }

    /**
     * The Personas' choices on a set: each matching the crowd in as many
     * rounds as its strength, those rounds chosen at random.
     *
     * @param  array<string, int>  $answers  the crowd's pick, by round key
     * @param  array<int, int>  $strengths  by Persona id
     * @return list<array{user_id: int, picks: array<string, int>}>
     */
    private function picks(array $answers, array $strengths): array
    {
        $personas = [];

        foreach ($strengths as $id => $strength) {
            $keys = array_keys($answers);
            shuffle($keys);
            $right = array_flip(array_slice($keys, 0, $strength));
            $picks = [];

            foreach ($answers as $key => $answer) {
                $picks[$key] = isset($right[$key]) ? $answer : 1 - $answer;
            }

            $personas[] = ['user_id' => $id, 'picks' => $picks];
        }

        return $personas;
    }

    /**
     * A copy of the game's flow with a Duel right after Full Result: the three
     * rivals in order, the boss last, one rematch on the rematch set, the gate
     * before the boss.
     *
     * @param  list<User>  $personas
     * @param  list<GameContentSet>  $sets  the ladder's three sets, then the rematch set
     */
    private function duelFlow(User $admin, Game $game, GameFlow $from, array $personas, array $sets): GameFlow
    {
        $flow = app(ChangeGameFlowAction::class)->create($admin, $game->fresh(), self::FLOW, null, (int) $from->id)->fresh();
        $draft = GameFlowDraft::of($flow);
        $steps = [];
        $drafts = array_map(fn (array $step): FlowStepDraft => new FlowStepDraft((string) $step['key'], GameFlowStepType::from((string) $step['type'])), $draft->steps);

        foreach ($draft->steps as $step) {
            $steps[] = $step;

            if ($step['type'] === GameFlowStepType::FullResult->value) {
                $duel = GameFlowDraft::newStep(GameFlowStepType::Duel, 'duel', $drafts);
                $duel['settings'] = [
                    ...$duel['settings'],
                    'rungs' => implode(',', array_map(fn (int $rung): string => $personas[$rung]->id.':'.$sets[$rung]->id, array_keys(self::TARGETS))),
                    'rematches' => 1,
                    'rematch_sets' => (string) $sets[3]->id,
                ];
                $steps[] = $duel;
            }
        }

        app(SaveGameFlowAction::class)->handle($admin, $flow, new GameFlowDraft($steps, $draft->goal), (int) $flow->lock_version);

        return $flow->fresh();
    }

    /**
     * Guests' plays of the version with the Duel, through the actions the
     * game page calls: the game picked at random, two in three taking the
     * challenge, each fight played at a strength drawn for the guest, the
     * gate passed with Not now, a rematch taken after a loss.
     */
    private function plays(Game $game): void
    {
        for ($play = 0; $play < self::PLAYS; $play++) {
            $hash = hash('sha256', 'duel-demo-guest-'.$play);
            $visitor = new GameVisitor(GameAudience::Anonymous, null, $hash, $hash);
            $skill = random_int(30, 95);

            try {
                $attempt = app(StartGameAttemptAction::class)->handle($game, $visitor, 'en');
                $rounds = count($attempt->version->read()->rounds);

                for ($round = 0; $round < $rounds; $round++) {
                    app(RecordGameAnswerAction::class)->handle($attempt, $visitor, $round, random_int(0, 1));
                }

                $attempt->refresh();

                if (random_int(1, 3) > 2 || $attempt->current_step_key === null) {
                    continue;
                }

                // On step by step, as the page goes, the challenge taken on the result, as far as the Duel.
                $duelKey = GameFlowRunner::ofType($attempt->version->read()->flowSteps(), GameFlowStepType::Duel)?->key;

                $at = $attempt->current_step_key;

                for ($moves = 0; $duelKey !== null && $at !== null && $at !== $duelKey && $moves < 10; $moves++) {
                    $at = app(MoveGameAttemptAction::class)->handle($attempt, $visitor, $at, acceptDuel: true);
                }

                if ($duelKey !== null && $at === $duelKey) {
                    $this->climb($attempt->fresh(), $visitor, $skill);
                }
            } catch (CannotPlayGameException) {
                continue;
            }
        }
    }

    /** Fights up the ladder until the boss falls, a loss ends it or the guest leaves at the gate, a rematch first when there is one. */
    private function climb(GameAttempt $attempt, GameVisitor $visitor, int $skill): void
    {
        $snapshot = $attempt->version->read();
        $step = GameFlowRunner::ofType($snapshot->flowSteps(), GameFlowStepType::Duel);

        if ($snapshot->duel === null || $step === null) {
            return;
        }

        for ($fights = 0; $fights < 8; $fights++) {
            $state = DuelLadderState::ofAttempt($snapshot->duel, DuelStepSettings::of($step->settings), $attempt->duels()->get(), $attempt, $visitor);
            $rematch = $state->phase === GameDuelPhase::Lost && $state->rematch !== null;

            if ($state->phase === GameDuelPhase::Champion || ($state->phase === GameDuelPhase::Lost && ! $rematch)) {
                return;
            }

            if ($state->gated && ! $rematch) {
                // As the game page does: the gate shown first; one guest in four leaves there, the rest say Not now.
                app(RecordGameInteractionAction::class)->handle(GameEventType::GateViewed, $attempt->game, $visitor, $attempt, (int) $attempt->version_id);

                if (random_int(1, 4) === 1) {
                    return;
                }
            }

            $duel = app(StartDuelAction::class)->handle($attempt, $visitor, $rematch);
            $this->fight($attempt, $visitor, $duel, $skill);
        }
    }

    private function fight(GameAttempt $attempt, GameVisitor $visitor, GameDuel $duel, int $skill): void
    {
        $set = $attempt->version->read()->duel?->set($duel->set_key);

        foreach ($set->rounds ?? [] as $index => $round) {
            $right = random_int(1, 100) <= $skill;
            app(RecordDuelAnswerAction::class)->handle($attempt, $visitor, (int) $duel->id, $index, $right ? (int) $round->answer : 1 - (int) $round->answer);
        }
    }
}
