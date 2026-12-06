<?php

namespace Database\Seeders;

use App\Actions\Games\ApplyGameTrafficAction;
use App\Actions\Games\ChangeGameStatusAction;
use App\Actions\Games\CreateGameAction;
use App\Actions\Games\PublishGameVersionAction;
use App\Actions\Games\SaveContentSetAction;
use App\Data\Games\GameGeneralData;
use App\Enums\GameAudience;
use App\Enums\GameFlowStepType;
use App\Enums\GameStatus;
use App\Models\Game;
use App\Models\GameFlowStep;
use App\Models\User;
use App\Support\Games\Flow\GameFlowStepSettings;
use App\Support\Settings\ProjectSettingsManager;
use Database\Seeders\Support\DecidedPostPairs;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * A second live game to look at locally — “Trust Your Taste: sign up to see”
 * — whose Full Result keeps the result from guests until they sign up: the
 * lock shows the score and the title before it, under its own headline,
 * offers the feed and Play again under “Not now?”, and lets a guest see the
 * result anyway with Not now. The same five decided pairs as Trust Your
 * Taste (GamesDemoSeeder), so run the large dataset first:
 *
 *     php artisan db:seed --class=DemoFillSeeder
 *     php artisan db:seed --class=LockedResultGameDemoSeeder
 *
 * Play it as a guest, sign up or choose Not now, and change the lock in
 * Growth → Games → Flow. Safe to run again: once the game exists, it is left
 * as it is. Local and testing environments only.
 */
class LockedResultGameDemoSeeder extends Seeder
{
    public const SLUG = 'trust-your-taste-sign-up';

    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            return;
        }

        if (Game::query()->where('slug', self::SLUG)->exists()) {
            $this->command?->info('The sign-up demo game is already there; nothing was changed.');

            return;
        }

        $admin = User::query()->where('email', 'admin@rateguru.test')->first();
        $pairs = DecidedPostPairs::take(GamesDemoSeeder::ROUNDS);

        if ($admin === null || count($pairs) < GamesDemoSeeder::ROUNDS) {
            $this->command?->warn('Seed the demo accounts and run DemoFillSeeder first; no game was made.');

            return;
        }

        // All of it or none of it: a run that fails half way leaves no half-made game behind.
        DB::transaction(function () use ($admin, $pairs): void {
            $game = app(CreateGameAction::class)->handle($admin, new GameGeneralData(
                title: 'Trust Your Taste: sign up to see',
                internalName: 'Trust Your Taste, result after sign-up (demo)',
                slug: self::SLUG,
                description: 'Pick the picture you think people liked more. Five pairs; the result waits for an account.',
            ));
            $set = $game->contentSets()->sole();
            $flow = $game->flows()->sole();

            app(SaveContentSetAction::class)->handle($admin, $set, GamesDemoSeeder::contentSet($set->crowd_min_votes, $set->crowd_min_gap, $pairs), (int) $set->lock_version);

            // The Full Result as an administrator would set it in the Flow editor: hidden until sign-up, the score and the title before it.
            $step = GameFlowStep::query()->where('flow_id', $flow->id)->where('type', GameFlowStepType::FullResult->value)->sole();
            $step->forceFill([
                'settings' => GameFlowStepSettings::normalize(GameFlowStepType::FullResult, [
                    ...$step->settings,
                    'guest_result' => 'hidden',
                    'lock_shows_score' => true,
                    'lock_shows_profile' => true,
                    'offer_feed' => true,
                    'offer_replay' => true,
                    'offer_result' => true,
                ]),
                'texts' => [...($step->texts ?? []), 'locked_title' => 'Your result is ready'],
            ])->save();

            $version = app(PublishGameVersionAction::class)->handle($admin, $game->fresh(), (int) $set->id, (int) $flow->id);

            foreach (GameAudience::cases() as $audience) {
                app(ApplyGameTrafficAction::class)->handle($admin, $game->fresh(), $audience, [(int) $version->id => 100]);
            }

            app(ChangeGameStatusAction::class)->handle($admin, $game->fresh(), GameStatus::Live);

            $settings = app(ProjectSettingsManager::class)->lockedRow();
            $settings->forceFill(['feature_flags' => [...($settings->feature_flags ?? []), 'allow_games' => true]])->save();
        });

        app(ProjectSettingsManager::class)->flush();

        $this->command?->info('Trust Your Taste: sign up to see is live at /games/'.self::SLUG.'.');
    }
}
