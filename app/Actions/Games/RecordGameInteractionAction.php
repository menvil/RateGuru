<?php

namespace App\Actions\Games;

use App\Enums\GameEventType;
use App\Enums\GameMilestone;
use App\Models\Game;
use App\Models\GameAttempt;
use App\Support\Engagement\SiteFacts;
use App\Support\Games\Play\GameVisitor;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use InvalidArgumentException;

/**
 * Records what a visitor did that changes nothing else: a share clicked, by
 * where to — the result's, or a title a Duel's fight won, which is not the
 * play's share; signing up begun, by how — an email, a provider, the site's
 * sign-up or log-in dialog — and, from a save block, on which screen; a
 * Duel's gate shown to a guest; the game left by its exit. A burst of the same
 * from one visitor counts three times every ten seconds at most.
 */
final class RecordGameInteractionAction
{
    private const TYPES = [GameEventType::ShareClicked, GameEventType::TitleShared, GameEventType::RegistrationCtaClicked, GameEventType::SavePromptClicked, GameEventType::GateViewed, GameEventType::Exit];

    public function __construct(
        private readonly GameEventRecorder $events,
        private readonly GameMilestoneRecorder $milestones,
        private readonly SiteFacts $facts,
    ) {}

    public function handle(GameEventType $type, Game $game, GameVisitor $visitor, ?GameAttempt $attempt, ?int $versionId = null, ?string $detail = null): void
    {
        if (! in_array($type, self::TYPES, true)) {
            throw new InvalidArgumentException('Only an interaction is recorded here.');
        }

        $key = 'game-interaction:'.$type->value.':'.$game->id.':'.$visitor->identityKey().':'.$detail;

        if (RateLimiter::hit($key, 10) > 3) {
            return;
        }

        DB::transaction(function () use ($type, $game, $visitor, $attempt, $versionId, $detail): void {
            $this->events->record($type, (int) $game->id, $visitor, versionId: $versionId, attempt: $attempt, detail: [
                'provider' => $type !== GameEventType::Exit ? $detail : null,
                'step_type' => $type === GameEventType::Exit ? $detail : null,
            ]);

            // A share of the attempt's own result is the play's share.
            if ($type === GameEventType::ShareClicked && $attempt !== null && $attempt->isCompleted()) {
                $this->milestones->reach(GameMilestone::Shared, $attempt, $visitor);
                $this->facts->resultShared($visitor, $attempt, CarbonImmutable::now());
            }
        });
    }
}
