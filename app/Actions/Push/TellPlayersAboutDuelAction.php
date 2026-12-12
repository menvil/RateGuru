<?php

namespace App\Actions\Push;

use App\Enums\PushAudience;
use App\Models\GameVersion;
use App\Models\PushCampaign;
use App\Models\User;
use App\Queries\Games\GameTrafficQuery;
use App\Support\Push\NewDuelRivals;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * "Tell players about a new duel" (docs/architecture/push.md, "Duel
 * pushes"): a campaign on a version that is in traffic and whose Duel brings
 * a rival the version before it didn't. It runs three days; one started on a
 * newer version of the game ends the one before. Once a version.
 */
final class TellPlayersAboutDuelAction
{
    public function __construct(private readonly GameTrafficQuery $traffic) {}

    /** @throws AuthorizationException|ValidationException */
    public function handle(User $by, GameVersion $version, PushAudience $audience, CarbonImmutable $now): PushCampaign
    {
        Gate::forUser($by)->authorize('manage-push-notifications');

        $rival = self::newRivals($version)[0] ?? null;

        if ($rival === null || ! $version->isActive() || ! in_array((int) $version->id, $this->traffic->versionsInTraffic([(int) $version->game_id])[(int) $version->game_id] ?? [], true)) {
            throw ValidationException::withMessages(['audience' => 'Only a version in traffic with a new rival can be told about.']);
        }

        return DB::transaction(function () use ($by, $version, $audience, $rival, $now): PushCampaign {
            if (PushCampaign::query()->where('version_id', $version->id)->lockForUpdate()->exists()) {
                throw ValidationException::withMessages(['audience' => 'Players were already told about this version.']);
            }

            PushCampaign::query()->where('game_id', $version->game_id)->running($now)->update(['ends_at' => $now]);

            return PushCampaign::query()->create([
                'game_id' => $version->game_id,
                'version_id' => $version->id,
                'audience' => $audience,
                'rival' => mb_substr($rival, 0, 120),
                'created_by_user_id' => $by->id,
                'starts_at' => $now,
                'ends_at' => $now->addDays(PushCampaign::DAYS),
            ]);
        });
    }

    /**
     * The rivals a version's Duel brings that the version before it didn't.
     *
     * @return list<string>
     */
    public static function newRivals(GameVersion $version, ?GameVersion $before = null): array
    {
        $before ??= GameVersion::query()->where('game_id', $version->game_id)->where('number', '<', $version->number)->orderByDesc('number')->first();

        return NewDuelRivals::of($before?->read()->duel, $version->read()->duel);
    }
}
