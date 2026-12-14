<?php

namespace App\Actions\Push;

use App\Enums\PushAudience;
use App\Enums\PushKind;
use App\Enums\PushMode;
use App\Models\Game;
use App\Models\GameVersion;
use App\Models\PushCampaign;
use App\Models\PushMessage;
use App\Models\PushSetting;
use App\Models\User;
use App\Queries\Games\GameTrafficQuery;
use App\Queries\Push\DuelPushFactsQuery;
use App\Support\Push\NewDuelRivals;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * "Tell players about a new duel" (docs/architecture/push.md, "Duel
 * pushes"): a campaign on the game's newest version in traffic, when its
 * Duel brings a rival players weren't told about. It tells only the
 * audiences the version holds all the traffic of — anyone else might be
 * given another version — runs three days, and ends the game's campaign
 * before it. Once a version.
 */
final class TellPlayersAboutDuelAction
{
    public function __construct(
        private readonly GameTrafficQuery $traffic,
        private readonly DuelPushFactsQuery $duels,
    ) {}

    /** @throws AuthorizationException|ValidationException */
    public function handle(User $by, GameVersion $version, PushAudience $audience, CarbonImmutable $now): PushCampaign
    {
        Gate::forUser($by)->authorize('manage-push-notifications');

        $off = self::offReason();

        if ($off !== null) {
            throw ValidationException::withMessages(['audience' => $off]);
        }

        try {
            return DB::transaction(function () use ($by, $version, $audience, $now): PushCampaign {
                // The administrator as they are now, asked again: one who lost the right, or their account, while this
                // waited tells nobody. Locked first, as every Growth → Notifications action does.
                $admin = User::query()->whereKey($by->getKey())->lockForUpdate()->first();

                if ($admin === null || ! Gate::forUser($admin)->allows('manage-push-notifications')) {
                    throw new AuthorizationException('This action is unauthorized.');
                }

                // One press at a time a game: the second sees the first's campaign.
                Game::query()->whereKey($version->game_id)->lockForUpdate()->first();
                $candidate = $this->candidate((int) $version->game_id);

                if ($candidate === null || (int) $candidate['version']->id !== (int) $version->id) {
                    throw ValidationException::withMessages(['audience' => 'This version is no longer the newest in traffic with a new rival.']);
                }

                if ($candidate['reaches'] === []) {
                    throw ValidationException::withMessages(['audience' => 'Give '.$version->label().' all of an audience’s traffic first: anyone else might be given another version.']);
                }

                if (PushCampaign::query()->where('version_id', $version->id)->exists()) {
                    throw self::alreadyTold();
                }

                // A newer version's campaign stays: a page left open on an older version, back in traffic since, can't end it.
                if (PushCampaign::query()->where('game_id', $version->game_id)->running($now)->whereHas('version', fn ($newer) => $newer->where('number', '>', $version->number))->exists()) {
                    throw ValidationException::withMessages(['audience' => 'A newer version’s campaign is running: telling about '.$version->label().' would end it.']);
                }

                PushCampaign::query()->where('game_id', $version->game_id)->running($now)->update(['ends_at' => $now]);
                $rival = $candidate['rivals'][0];

                return PushCampaign::query()->create([
                    'game_id' => $version->game_id,
                    'version_id' => $version->id,
                    'audience' => $audience,
                    'reaches' => $candidate['reaches'],
                    'rival' => mb_substr($rival['handle'], 0, 120),
                    'persona_user_id' => $rival['persona'],
                    'set_key' => $rival['set'],
                    'created_by_user_id' => $admin->id,
                    'starts_at' => $now,
                    'ends_at' => $now->addDays(PushCampaign::DAYS),
                ]);
            });
        } catch (UniqueConstraintViolationException) {
            throw self::alreadyTold();
        }
    }

    /**
     * What a game could tell players about now: its newest active version in
     * traffic, the rivals it brings, and the audiences it holds all the
     * traffic of. Null when that version brings nothing new.
     *
     * @return array{version: GameVersion, rivals: non-empty-list<array{persona: int, handle: string, set: string}>, reaches: list<string>}|null
     */
    public function candidate(int $gameId): ?array
    {
        $inTraffic = $this->traffic->versionsInTraffic([$gameId])[$gameId] ?? [];
        $version = GameVersion::query()->whereKey($inTraffic)->orderByDesc('number')->first();

        if ($version === null || ! $version->isActive()) {
            return null;
        }

        $rivals = self::newRivals($version);

        if ($rivals === []) {
            return null;
        }

        return ['version' => $version, 'rivals' => $rivals, 'reaches' => $this->duels->audiencesHeldBy($gameId, (int) $version->id)];
    }

    /**
     * The rivals a version's Duel brings that players weren't told about:
     * new since the last version told about, or — nothing told yet — since
     * the game's first version.
     *
     * @return list<array{persona: int, handle: string, set: string}>
     */
    public static function newRivals(GameVersion $version): array
    {
        $earlier = GameVersion::query()->where('game_id', $version->game_id)->where('number', '<', $version->number);
        $told = (clone $earlier)->whereIn('id', PushCampaign::query()->where('game_id', $version->game_id)->select('version_id'))->orderByDesc('number')->first();
        $basis = $told ?? (clone $earlier)->orderBy('number')->first();

        return NewDuelRivals::of($basis?->read()->duel, $version->read()->duel);
    }

    /** Why nobody would be told now, or null. */
    public static function offReason(): ?string
    {
        $message = PushMessage::query()->where('kind', PushKind::NewDuel)->first();

        return match (true) {
            PushSetting::current()->mode === PushMode::Off => 'Notifications are off, so nobody would be told. Turn them on in Growth → Notifications.',
            $message === null || ! $message->enabled => 'The New duel push is off in Growth → Notifications.',
            default => null,
        };
    }

    private static function alreadyTold(): ValidationException
    {
        return ValidationException::withMessages(['audience' => 'Players were already told about this version.']);
    }
}
