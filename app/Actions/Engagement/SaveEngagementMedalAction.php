<?php

namespace App\Actions\Engagement;

use App\Actions\Engagement\Concerns\LocksEngagementAdministrator;
use App\Enums\EngagementCount;
use App\Enums\EngagementFilter;
use App\Exceptions\Engagement\CannotManageEngagementException;
use App\Exceptions\Engagement\MedalHistoryNotAskedException;
use App\Jobs\Engagement\AwardMedalFromHistoryJob;
use App\Models\EngagementBoard;
use App\Models\EngagementChallenge;
use App\Models\EngagementCollection;
use App\Models\EngagementMedal;
use App\Models\EngagementMedalAward;
use App\Models\EngagementMedalTier;
use App\Models\EngagementQuest;
use App\Models\EngagementTitle;
use App\Models\User;
use App\Services\Media\MediaLifecycleService;
use App\Support\Engagement\Conditions\ConditionRow;
use App\Support\Engagement\Conditions\EngagementCondition;
use App\Support\Text\Placeholders;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Saves a medal from its editor (docs/admin/engagement.md, "Medals"): its
 * texts, collection, how it is given, its window, its condition — or none, for
 * one given by hand only — its tiers and its status, with the administrator
 * read again under lock and the medal locked while it is written.
 *
 * What a given medal is cannot change under the members who have it: its key,
 * which their awards and facts name it by, and how it is given. Saving one
 * that is on — switching it on, changing its condition or tiers — gives it,
 * quietly, to the members whose history earns it — nobody loses one. A medal waiting for a signal the site does
 * not record yet stays a draft.
 */
final class SaveEngagementMedalAction
{
    use LocksEngagementAdministrator;

    public function __construct(private readonly MediaLifecycleService $lifecycle) {}

    /** A tiered medal's steps, lowest first. */
    public const array TIERS = ['Bronze', 'Silver', 'Gold', 'Platinum', 'Diamond'];

    /** How many tiers a medal in tiers has. */
    public const int TIER_COUNT = 5;

    /** The most XP one award, or one tier, gives. */
    public const int MOST_XP = 10_000;

    /**
     * @param  array{name: string, key: string, description: string|null, collection: string|null, type: string, repeat: string|null, xp: int, hidden: bool, from: string|null, to: string|null, status: string, condition: array<string, mixed>|null, tiers: list<array{threshold: int, xp: int}>}  $data
     *
     * @throws MedalHistoryNotAskedException once saved, where an active medal's history could not be asked for
     */
    public function handle(User $admin, EngagementMedal $medal, array $data): EngagementMedal
    {
        // A tier's description in forms, one for each number (SiteMedals::counted()), says the number in each: a form
        // without it would show none for the thresholds it stands for — as a translation of it must (Placeholders).
        if ($data['type'] === EngagementMedal::TIERS && str_contains((string) $data['description'], '|')
            && Placeholders::lost(['{count}'], (string) $data['description'], pluralForms: true) !== []) {
            throw ValidationException::withMessages(['data.description' => 'Each form, separated by |, says {count}: "Cast {count} vote|Cast {count} votes".']);
        }

        $saved = DB::transaction(function () use ($admin, $medal, $data): EngagementMedal {
            $this->lockAdministrator($admin);

            $current = EngagementMedal::query()->whereKey($medal->id)->lockForUpdate()->first() ?? throw CannotManageEngagementException::because('This medal was deleted meanwhile.');
            $given = EngagementMedalAward::query()->where('medal_id', $current->id)->exists();
            $condition = $this->condition($data['condition']);
            $repeat = $data['type'] === EngagementMedal::REPEAT ? $data['repeat'] : null;

            if ($given && $data['key'] !== $current->key) {
                throw ValidationException::withMessages(['data.key' => 'Members have this medal: their awards name it by its key, so it stays.']);
            }

            // A title, a quest, a challenge or a leaderboard names it by its key: it stays while one does, or they would
            // give another. So does how it is given — a title unlocked by its third tier has none to unlock it by once it
            // is given once.
            $renamed = $data['key'] !== $current->key;
            $regiven = $data['type'] !== $current->type || $repeat !== $current->repeat;
            $named = ($renamed || $regiven) && self::namedElsewhere($current->key);

            if ($renamed && $named) {
                throw ValidationException::withMessages(['data.key' => 'A title, a quest, a challenge or a leaderboard gives this medal by its key: it stays while one does.']);
            }

            if ($given && $regiven) {
                throw ValidationException::withMessages(['data.type' => 'Members have this medal: how it is given stays. Make a new medal to give it another way.']);
            }

            if ($regiven && $named) {
                throw ValidationException::withMessages(['data.type' => 'A title, a quest, a challenge or a leaderboard gives this medal: how it is given stays while one does. Make a new medal to give it another way.']);
            }

            if ($data['key'] !== $current->key && EngagementMedal::query()->where('key', $data['key'])->exists()) {
                throw ValidationException::withMessages(['data.key' => 'Another medal has this key.']);
            }

            // The collection chosen is one there is, held while the medal is saved: one deleted meanwhile is refused, not
            // dropped.
            $collectionId = null;

            if ($data['collection'] !== null) {
                $collectionId = EngagementCollection::query()->where('key', $data['collection'])->sharedLock()->value('id')
                    ?? throw ValidationException::withMessages(['data.collection' => 'This collection was deleted meanwhile: choose another.']);
            }

            // A collection a row comes to count is one there is, held while the medal is saved: one deleted meanwhile is
            // refused, and none is deleted under it. One it counted before is not asked about again.
            $before = collect(is_array($current->condition['rows'] ?? null) ? $current->condition['rows'] : [])->map(fn (mixed $row): ?string => is_array($row) ? ($row['filters'][EngagementFilter::Collection->value] ?? null) : null)->filter();
            $collections = collect($condition === null ? [] : $condition->rows)
                ->map(fn (ConditionRow $row): ?string => $row->filters[EngagementFilter::Collection->value] ?? null)->filter()->unique()->diff($before)->values();

            // Read under a shared lock, so counted here: no database counts rows it locks.
            $held = $collections->isEmpty() ? [] : EngagementCollection::query()->whereIn('key', $collections->all())->sharedLock()->pluck('key')->all();

            if (count($held) !== $collections->count()) {
                throw ValidationException::withMessages(['data.condition' => 'A collection its condition counts is no longer there: choose another.']);
            }

            if ($data['status'] === EngagementMedal::ACTIVE && $condition !== null && $condition->readsUnrecorded()) {
                throw ValidationException::withMessages(['data.status' => 'Its condition reads a signal the site does not record yet: it stays a draft until the site does.']);
            }

            $tiers = $data['type'] === EngagementMedal::TIERS ? $this->tiers($data['tiers'], $condition) : [];

            $current->forceFill([
                'key' => $data['key'],
                'name' => $data['name'],
                'description' => $data['description'],
                'collection_id' => $collectionId,
                'type' => $data['type'],
                'repeat' => $repeat,
                'xp' => $data['type'] === EngagementMedal::TIERS ? 0 : $data['xp'],
                'hidden' => $data['hidden'],
                'available_from' => $data['from'] === null ? null : CarbonImmutable::parse($data['from'], 'UTC')->startOfDay(),
                'available_to' => $data['to'] === null ? null : CarbonImmutable::parse($data['to'], 'UTC')->endOfDay(),
                'condition' => $condition?->toArray(),
            ]);
            $current->status = $data['status'];

            try {
                $current->save();
            } catch (InvalidArgumentException $exception) {
                throw ValidationException::withMessages(['data.condition' => $exception->getMessage()]);
            }

            foreach ($tiers as $index => $tier) {
                $current->tiers()->updateOrCreate(['position' => $index + 1], ['threshold' => $tier['threshold'], 'xp' => $tier['xp']]);
            }

            // Tiers it no longer has go, and their pictures with them once nothing else shows them.
            $gone = fn () => EngagementMedalTier::query()->where('medal_id', $current->id)->where('position', '>', count($tiers));
            $pictures = $gone()->whereNotNull('art_asset_id')->pluck('art_asset_id')->map(fn (mixed $id): int => (int) $id);
            $gone()->delete();
            $this->lifecycle->releaseUnreferenced($pictures);

            return $current;
        });

        // On: the members whose history earns it get it, without a word each — on every save, so a save that changed
        // nothing still asks again where asking failed before; a member who has it is passed over.
        if ($saved->status === EngagementMedal::ACTIVE) {
            AwardMedalFromHistoryJob::start((int) $saved->id);
        }

        return $saved->refresh();
    }

    /** Whether a title unlocks by the medal, a quest or a challenge gives it, or a leaderboard awards it: each names it by its key. */
    private static function namedElsewhere(string $key): bool
    {
        return EngagementTitle::query()->get(['unlock'])->contains(fn (EngagementTitle $title): bool => ($title->unlock['medal'] ?? null) === $key)
            || EngagementQuest::query()->get(['rewards'])->contains(fn (EngagementQuest $quest): bool => in_array($key, array_column($quest->rewards ?? [], 'medal'), true))
            || EngagementBoard::query()->get(['awards'])->contains(fn (EngagementBoard $board): bool => in_array($key, array_column($board->awards ?? [], 'medal'), true))
            || EngagementChallenge::query()->get(['rewards'])->contains(fn (EngagementChallenge $challenge): bool => in_array($key, array_column($challenge->rewards ?? [], 'medal'), true));
    }

    /** @param  array<string, mixed>|null  $condition */
    private function condition(?array $condition): ?EngagementCondition
    {
        if ($condition === null) {
            return null;
        }

        try {
            return EngagementCondition::fromArray($condition);
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['data.condition' => $exception->getMessage()]);
        }
    }

    /**
     * Five steps, each further than the one before, within what the row tiers climb can count — a share at most 100.
     *
     * @param  list<array{threshold: int, xp: int}>  $tiers
     * @return list<array{threshold: int, xp: int}>
     */
    private function tiers(array $tiers, ?EngagementCondition $condition): array
    {
        $first = $condition === null ? null : collect($condition->rows)->first(fn (ConditionRow $row): bool => ! $row->not);
        $most = $first?->count === EngagementCount::Accuracy ? 100 : 1_000_000;

        if (count($tiers) !== count(self::TIERS)) {
            throw ValidationException::withMessages(['data.tiers' => 'A medal in tiers has '.count(self::TIERS).' tiers, Bronze to Diamond.']);
        }

        foreach ($tiers as $index => $tier) {
            if ($tier['threshold'] < 1 || $tier['threshold'] > $most) {
                throw ValidationException::withMessages(["data.tiers.{$index}.threshold" => 'Enter a whole number from 1 to '.number_format($most).'.']);
            }

            if ($index > 0 && $tier['threshold'] <= $tiers[$index - 1]['threshold']) {
                throw ValidationException::withMessages(["data.tiers.{$index}.threshold" => self::TIERS[$index].' needs a higher threshold than '.self::TIERS[$index - 1].'.']);
            }
        }

        return $tiers;
    }
}
