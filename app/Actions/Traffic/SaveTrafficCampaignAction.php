<?php

namespace App\Actions\Traffic;

use App\Actions\Traffic\Concerns\LocksTrafficRecords;
use App\Enums\TrafficActor;
use App\Enums\TrafficCampaignDetail;
use App\Enums\TrafficCampaignEventKind;
use App\Enums\TrafficCostUnit;
use App\Enums\TrafficDevice;
use App\Enums\TrafficSpendMode;
use App\Exceptions\Traffic\CannotManageTrafficException;
use App\Models\Funnel;
use App\Models\Game;
use App\Models\TrafficApiConnection;
use App\Models\TrafficCampaign;
use App\Models\TrafficCampaignPrice;
use App\Models\User;
use App\Services\Traffic\Connectors\ConnectorRegistry;
use App\Support\Geo\Countries;
use App\Support\Traffic\Money\TrafficMoney;
use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Saves a campaign as its editor holds it: its name and game, the goal it is
 * judged by, how its targeting was set up in the network, its daily budget
 * and target price of an account, and how its spend is counted — as the
 * source counts it, or at a price per click or per thousand that takes
 * effect from a day, so the visits before that day keep the price they had.
 * What the network reports of it (ConnectorRegistry::reportedBy()) stays as
 * the sync read it, whatever the editor held; so does a detail the editor
 * doesn't send. Each change is a line of its history.
 */
final class SaveTrafficCampaignAction
{
    use LocksTrafficRecords;

    public function __construct(
        private readonly RecordTrafficCampaignEventAction $history,
        private readonly ConnectorRegistry $connectors,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     *
     * @throws CannotManageTrafficException|ValidationException
     */
    public function handle(User $admin, TrafficCampaign $campaign, array $input, int $lockVersion): TrafficCampaign
    {
        // A field left empty is no value, as the editor sends it: an empty spend mode or game clears it rather than failing.
        $input = array_map(fn (mixed $value): mixed => $value === '' ? null : $value, $input);
        $reported = $this->connectors->reportedBy(TrafficApiConnection::query()->where('source_id', $campaign->source_id)->first());
        $input = Arr::except($input, array_merge([], ...array_map(fn (TrafficCampaignDetail $detail): array => $detail->fields(), $reported)));
        $has = fn (string $key): bool => array_key_exists($key, $input);
        $money = ['nullable', 'numeric', 'regex:/^\d{1,10}(\.\d{1,8})?$/', 'min:0', 'max:1000000'];
        // A bid the network reported when the panel was opened, its connection failing since, is not in what the panel sends: the one read before stands.
        Validator::make($input, [
            'name' => ['nullable', 'string', 'max:120'],
            'game_id' => ['nullable', 'integer', Rule::exists('games', 'id')],
            'goal_id' => ['nullable', 'integer'],
            'format' => ['nullable', 'string', 'max:60'],
            'countries' => ['nullable', 'array', 'max:250'],
            'countries.*' => ['string', Rule::in(array_keys(Countries::all()))],
            'devices' => ['nullable', 'array'],
            'devices.*' => [Rule::enum(TrafficDevice::class)],
            'daily_budget' => $money,
            'target_cpa' => [...$money, 'max:1000'],
            'whitelist_name' => ['nullable', 'string', 'max:120'],
            'spend_mode' => ['nullable', Rule::in([TrafficSpendMode::Price->value])],
            'bid_model' => ['nullable', Rule::enum(TrafficCostUnit::class), Rule::requiredIf(($input['spend_mode'] ?? null) === TrafficSpendMode::Price->value && ($has('bid_model') || $campaign->bid_model === null) && ! in_array(TrafficCampaignDetail::Bid, $reported, true))],
            'bid_mobile' => [...$money, 'max:100'],
            'bid_desktop' => [...$money, 'max:100'],
            'price_from' => ['nullable', 'date_format:Y-m-d'],
        ], [], ['game_id' => 'game', 'goal_id' => 'goal'])->validate();

        return DB::transaction(function () use ($admin, $campaign, $input, $has, $lockVersion): TrafficCampaign {
            $locked = $this->lockAdministrator($admin);
            $record = $this->lockCampaign((int) $campaign->id, $lockVersion);
            $amount = fn (string $key, int $scale): ?string => ($input[$key] ?? null) === null ? null : TrafficMoney::stored((string) $input[$key], $scale);
            $goal = $has('goal_id') ? $this->goal($record, ($input['goal_id'] ?? null) === null ? null : (int) $input['goal_id']) : $record->goal;
            $before = $record->only(['name', 'game_id', 'goal_id', 'daily_budget', 'target_cpa', 'whitelist_name', 'spend_mode', 'bid_model', 'bid_mobile', 'bid_desktop', 'countries', 'devices', 'format']);
            $spendMode = ($input['spend_mode'] ?? null) === null ? null : TrafficSpendMode::from((string) $input['spend_mode']);
            $prices = [TrafficDevice::Mobile->value => $amount('bid_mobile', 6), TrafficDevice::Desktop->value => $amount('bid_desktop', 6)];
            // An empty list typed in is none chosen; the network's own, every one, is left as it is.
            $chosen = fn (string $key): ?array => array_values(array_unique((array) ($input[$key] ?? []))) ?: ($record->{$key} === [] ? [] : null);
            // Priced already, a device left blank keeps the price in force, and the bid that shows it.
            $kept = fn (?string $stored): ?string => $spendMode === TrafficSpendMode::Price && $record->spend_mode === TrafficSpendMode::Price ? $stored : null;

            $record->forceFill([
                // What the panel doesn't name — what the network reports, first of all — stays as it is.
                'name' => $has('name') ? (($input['name'] ?? '') !== '' ? trim((string) $input['name']) : null) : $record->name,
                'game_id' => isset($input['game_id']) ? (int) $input['game_id'] : null,
                'goal_id' => $goal?->id,
                'format' => $has('format') ? (($input['format'] ?? '') !== '' ? trim((string) $input['format']) : null) : $record->format,
                'countries' => $has('countries') ? $chosen('countries') : $record->countries,
                'devices' => $has('devices') ? $chosen('devices') : $record->devices,
                'daily_budget' => $has('daily_budget') ? $amount('daily_budget', 2) : $record->daily_budget,
                'target_cpa' => $amount('target_cpa', 4),
                'whitelist_name' => $has('whitelist_name') ? (($input['whitelist_name'] ?? '') !== '' ? trim((string) $input['whitelist_name']) : null) : $record->whitelist_name,
                'spend_mode' => $spendMode,
                'bid_model' => $has('bid_model') ? $input['bid_model'] : $record->bid_model,
                'bid_mobile' => $has('bid_mobile') ? $prices[TrafficDevice::Mobile->value] ?? $kept($record->bid_mobile) : $record->bid_mobile,
                'bid_desktop' => $has('bid_desktop') ? $prices[TrafficDevice::Desktop->value] ?? $kept($record->bid_desktop) : $record->bid_desktop,
                'set_up_at' => $record->set_up_at ?? now(),
                'lock_version' => $record->lock_version + 1,
            ])->save();

            $this->recordChanges($record, $before, $goal, (int) $locked->id);

            // The network's own bid is counted from the day chosen as its price comes to be the campaign's; after that the sync notes each change of it.
            if (! $has('bid_model') && $before['spend_mode'] !== TrafficSpendMode::Price) {
                $prices = [TrafficDevice::Mobile->value => $record->bid_mobile, TrafficDevice::Desktop->value => $record->bid_desktop];
            }

            if ($record->spend_mode === TrafficSpendMode::Price) {
                $this->priceFrom($record, $prices, CarbonImmutable::parse((string) ($input['price_from'] ?? now()->toDateString()))->startOfDay(), (int) $locked->id);
            }

            return $record;
        });
    }

    /**
     * The goal chosen, held until the campaign is saved: it isn't deleted, or
     * made no goal, meanwhile. One archived is offered to no campaign, and
     * stays the goal of those that have it.
     *
     * @throws ValidationException
     */
    private function goal(TrafficCampaign $campaign, ?int $id): ?Funnel
    {
        if ($id === null) {
            return null;
        }

        $goal = Funnel::query()->whereKey($id)->sharedLock()->first();

        if ($goal === null || ! $goal->is_goal || ($goal->isArchived() && $campaign->goal_id !== $id)) {
            throw ValidationException::withMessages(['goal_id' => 'This goal is no longer offered. Choose another.']);
        }

        return $goal;
    }

    /**
     * The campaign's prices, per device, from a day on — replacing any set for
     * that same day. A blank price keeps the one in force: it never ends one.
     *
     * @param  array<string, string|null>  $prices  as typed, by device
     */
    private function priceFrom(TrafficCampaign $campaign, array $prices, CarbonImmutable $from, int $userId): void
    {
        foreach ([TrafficDevice::Mobile, TrafficDevice::Desktop] as $device) {
            $price = $prices[$device->value] ?? null;

            if ($price === null) {
                continue;
            }

            $current = TrafficCampaignPrice::query()
                ->where('campaign_id', $campaign->id)
                ->where('device', $device)
                ->where('effective_from', '<=', $from)
                ->orderByDesc('effective_from')
                ->orderByDesc('id')
                ->first();

            if ($current !== null && $current->bid_model === $campaign->bid_model && TrafficMoney::of($current->price)->isEqualTo(TrafficMoney::of($price))) {
                continue;
            }

            TrafficCampaignPrice::query()->where('campaign_id', $campaign->id)->where('device', $device)->where('effective_from', $from)->delete();
            TrafficCampaignPrice::query()->create([
                'campaign_id' => $campaign->id,
                'device' => $device,
                'bid_model' => (string) $campaign->bid_model,
                'price' => $price,
                'effective_from' => $from,
                'actor' => TrafficActor::User,
                'actor_user_id' => $userId,
            ]);

            $this->history->handle((int) $campaign->id, TrafficCampaignEventKind::Bid, ucfirst($device->value).' price '.TrafficMoney::format($price, 4).($campaign->bid_model === TrafficCostUnit::Cpm->value ? ' CPM' : ' a click').' from '.$from->toDateString(), TrafficActor::User, $userId);
        }
    }

    /** @param  array<string, mixed>  $before */
    private function recordChanges(TrafficCampaign $campaign, array $before, ?Funnel $goal, int $userId): void
    {
        if ($before['goal_id'] !== $campaign->goal_id) {
            $this->history->handle((int) $campaign->id, TrafficCampaignEventKind::Goal, $goal === null ? 'Judged by the confirmed account, as every campaign without a goal of its own' : 'Judged by the goal “'.$goal->name.'”', TrafficActor::User, $userId);
        }

        if ($before['name'] !== $campaign->name) {
            $this->history->handle((int) $campaign->id, TrafficCampaignEventKind::Targeting, 'Renamed to “'.($campaign->name ?? 'campaign '.$campaign->external_id).'”', TrafficActor::User, $userId);
        }

        if ($before['game_id'] !== $campaign->game_id) {
            $this->history->handle((int) $campaign->id, TrafficCampaignEventKind::Targeting, $campaign->game_id === null ? 'No game' : 'Leads to '.Game::query()->whereKey($campaign->game_id)->value('title'), TrafficActor::User, $userId);
        }

        if ($before['countries'] !== $campaign->countries || $before['devices'] !== $campaign->devices || $before['format'] !== $campaign->format) {
            $this->history->handle((int) $campaign->id, TrafficCampaignEventKind::Targeting, 'Targeting set: '.implode(' · ', array_filter([
                $campaign->format,
                $campaign->countries === null ? null : implode(', ', $campaign->countries),
                $campaign->devices === null ? null : implode(', ', $campaign->devices),
            ])), TrafficActor::User, $userId);
        }

        if ((string) $before['daily_budget'] !== (string) $campaign->daily_budget) {
            $this->history->handle((int) $campaign->id, TrafficCampaignEventKind::Budget, $campaign->daily_budget === null ? 'No daily budget' : 'Daily budget '.TrafficMoney::format($campaign->daily_budget), TrafficActor::User, $userId);
        }

        if ($before['whitelist_name'] !== $campaign->whitelist_name) {
            $this->history->handle((int) $campaign->id, TrafficCampaignEventKind::List, $campaign->whitelist_name === null ? 'No whitelist' : 'Whitelist “'.$campaign->whitelist_name.'”', TrafficActor::User, $userId);
        }

        if ((string) $before['target_cpa'] !== (string) $campaign->target_cpa) {
            $this->history->handle((int) $campaign->id, TrafficCampaignEventKind::Target, $campaign->target_cpa === null ? 'Target price of an account: the source’s' : 'Target price of an account '.TrafficMoney::format($campaign->target_cpa), TrafficActor::User, $userId);
        }

        if ($before['spend_mode'] !== $campaign->spend_mode) {
            $this->history->handle((int) $campaign->id, TrafficCampaignEventKind::Spend, $campaign->spend_mode === null ? 'Spend counted as the source counts it' : 'Spend counted at the campaign’s price', TrafficActor::User, $userId);
        }
    }
}
