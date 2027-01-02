<?php

namespace App\Actions\Traffic;

use App\Actions\Traffic\Concerns\LocksTrafficRecords;
use App\Enums\TrafficBlockLevel;
use App\Enums\TrafficChannel;
use App\Enums\TrafficConnector;
use App\Enums\TrafficCostUnit;
use App\Enums\TrafficEvent;
use App\Enums\TrafficFixedPeriod;
use App\Enums\TrafficLinkParam;
use App\Enums\TrafficPostbackStatus;
use App\Enums\TrafficSourceStatus;
use App\Enums\TrafficSourceType;
use App\Enums\TrafficSpendMode;
use App\Exceptions\Traffic\CannotManageTrafficException;
use App\Models\Funnel;
use App\Models\TrafficCampaign;
use App\Models\TrafficPostback;
use App\Models\TrafficPostbackRule;
use App\Models\TrafficSource;
use App\Models\TrafficVisit;
use App\Models\User;
use App\Services\Traffic\Connectors\ConnectorDescription;
use App\Services\Traffic\Connectors\ConnectorRegistry;
use App\Support\Traffic\Blocking\BlockRule;
use App\Support\Traffic\Links\LinkParams;
use App\Support\Traffic\Money\TrafficMoney;
use App\Support\Traffic\Postbacks\GoalPostback;
use App\Support\Traffic\Postbacks\PostbackTemplate;
use App\Support\Traffic\Presets\PresetSchema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Saves a traffic source as its editor holds it — every tab of it at once:
 * the link and its parameters, the postback rules, spend and blocking, with
 * the block rule's thresholds a network sets for itself — or creates one
 * from the defaults its preset gave (SourceDefaults). A source is never
 * deleted; its key and its reporting time zone stay as they are once a visit
 * has come through it, since visits and spend are filed by them. Pausing or
 * ending it cancels the postbacks still waiting to be sent.
 *
 * A rule of a goal of Analytics → Funnels tells of what is reached from the
 * moment it is switched on, or turned to another goal, step or campaign. No
 * two rules on for one goal are of the same clicks: a click tells it once.
 *
 * Errors come back keyed by the editor's fields (`link_key`,
 * `link_params.2.param`, `rules.0.url_template`).
 */
final class SaveTrafficSourceAction
{
    use LocksTrafficRecords;

    public function __construct(private readonly MaterializeFixedSpendAction $fixed) {}

    /**
     * @param  array<string, mixed>  $source  the source's fields
     * @param  list<array<string, mixed>>  $rules  its postback rules, in order
     *
     * @throws CannotManageTrafficException|ValidationException
     */
    public function handle(User $admin, ?int $sourceId, array $source, array $rules, ?int $lockVersion = null): TrafficSource
    {
        return DB::transaction(function () use ($admin, $sourceId, $source, $rules, $lockVersion): TrafficSource {
            $locked = $this->lockAdministrator($admin);
            $existing = $sourceId === null ? null : $this->lockSource($sourceId, $lockVersion);
            $type = $existing->type ?? TrafficSourceType::tryFrom((string) ($source['type'] ?? ''));

            if ($type === null) {
                throw ValidationException::withMessages(['type' => 'Choose a network, or a banner or link.']);
            }

            // A parameter left unnamed is named for what it carries.
            $source['link_params'] = array_map(fn (mixed $param): mixed => is_array($param) && trim((string) ($param['label'] ?? '')) === '' && ($kind = TrafficLinkParam::tryFrom((string) ($param['kind'] ?? ''))) !== null
                ? [...$param, 'label' => $kind->label()]
                : $param, is_array($source['link_params'] ?? null) ? $source['link_params'] : []);
            $this->validate($type, $existing, $source, $rules);
            $this->holdGoals($existing, $rules);
            $hasVisits = $existing !== null && TrafficVisit::query()->where('source_id', $existing->id)->exists();

            if ((bool) ($source['block_auto'] ?? false) && ! $this->canBlockByItself($existing, TrafficBlockLevel::tryFrom((string) ($source['block_level'] ?? '')))) {
                throw ValidationException::withMessages(['block_auto' => 'Blocking by itself needs the network’s API connected, checked on a real account, and able to block this level.']);
            }

            if ($hasVisits && $existing->link_key !== $source['link_key']) {
                throw ValidationException::withMessages(['link_key' => 'Visits have come through this key, so it can’t change: links already in campaigns would stop counting.']);
            }

            if ($hasVisits && $existing->reporting_timezone !== $source['reporting_timezone']) {
                throw ValidationException::withMessages(['reporting_timezone' => 'Visits are already filed by this time zone’s days, so it can’t change.']);
            }

            $record = $existing ?? new TrafficSource;
            $status = TrafficSourceStatus::from((string) $source['status']);
            $wasActive = $existing === null || $existing->status === TrafficSourceStatus::Active;

            $record->forceFill([
                ...($existing === null ? [
                    'type' => $type,
                    'preset_key' => $source['preset_key'] ?? null,
                    'connector' => $source['connector'] ?? null,
                    'created_by_user_id' => $locked->id,
                    'lock_version' => 1,
                ] : ['lock_version' => $existing->lock_version + 1]),
                ...$this->attributes($type, $source),
                'status' => $status,
                'updated_by_user_id' => $locked->id,
            ])->save();

            if ($type === TrafficSourceType::Network) {
                $this->saveRules($record, $rules);
            }

            if ($wasActive && $status !== TrafficSourceStatus::Active) {
                TrafficPostback::query()
                    ->where('source_id', $record->id)
                    ->where('status', TrafficPostbackStatus::Pending)
                    ->update(['status' => TrafficPostbackStatus::Cancelled, 'finished_at' => now()]);
            }

            if ($type === TrafficSourceType::Placement) {
                $this->fixed->handle($record->refresh());
            }

            return $record->refresh();
        });
    }

    private function canBlockByItself(?TrafficSource $source, ?TrafficBlockLevel $level): bool
    {
        return $source !== null && $source->connector !== null && $level !== null
            && app(ConnectorRegistry::class)->verified($source->connector)
            && app(BlockTrafficRefsAction::class)->canBlockViaApi($source, $level);
    }

    /**
     * @param  array<string, mixed>  $source
     * @param  list<array<string, mixed>>  $rules
     */
    private function validate(TrafficSourceType $type, ?TrafficSource $existing, array $source, array $rules): void
    {
        $network = $type === TrafficSourceType::Network;
        // The connector the source will have: an edit keeps the one it has, only a new source takes the one sent with it.
        $connector = $existing !== null ? $existing->connector : TrafficConnector::tryFrom((string) ($source['connector'] ?? ''));
        $spendModes = $network
            ? [TrafficSpendMode::ClickCost, TrafficSpendMode::Rate, TrafficSpendMode::Manual, TrafficSpendMode::None, ...($connector !== null ? [TrafficSpendMode::Api] : [])]
            : [TrafficSpendMode::Fixed, TrafficSpendMode::Manual, TrafficSpendMode::None];
        $money = ['nullable', 'numeric', 'regex:/^\d{1,10}(\.\d{1,8})?$/', 'min:0', 'max:1000000'];

        $validator = Validator::make(['source' => $source, 'rules' => $rules], [
            'source.name' => ['required', 'string', 'max:80'],
            'source.link_key' => ['required', 'string', 'regex:/^[a-z0-9_-]{2,40}$/', Rule::notIn(array_map(fn (TrafficChannel $channel): string => $channel->value, TrafficChannel::cases())),
                Rule::unique('traffic_sources', 'link_key')->ignore($existing?->id)],
            'source.status' => ['required', Rule::enum(TrafficSourceStatus::class)],
            'source.attribution_days' => ['required', 'integer', Rule::in(PresetSchema::ATTRIBUTION_DAYS)],
            'source.click_id_ttl_hours' => ['nullable', 'integer', 'min:1', 'max:720'],
            'source.target_cpa' => [...$money, 'max:1000'],
            // A network read through its API gives its spend by its own days: the source files its visits by the same.
            'source.reporting_timezone' => ['required', 'string', Rule::in($connector === null ? timezone_identifiers_list() : [ConnectorDescription::of($connector)->reportsIn])],
            'source.link_params' => ['array'],
            'source.response_rules' => ['nullable', 'array'],
            'source.response_rules.rules' => ['array', 'max:20'],
            'source.response_rules.rules.*.outcome' => ['required', Rule::in(['ok', 'duplicate', 'rejected'])],
            'source.response_rules.rules.*.match' => ['required', Rule::in(['equals', 'contains', 'header'])],
            'source.response_rules.rules.*.text' => ['required', 'string', 'max:200'],
            'source.response_rules.otherwise' => ['required_with:source.response_rules', Rule::in(['ok', 'retry'])],
            'source.spend_mode' => ['required', Rule::in(array_map(fn (TrafficSpendMode $mode): string => $mode->value, $spendModes))],
            'source.spend_estimate' => ['nullable', Rule::in([TrafficSpendMode::ClickCost->value, TrafficSpendMode::Rate->value])],
            'source.cost_unit' => ['required', Rule::enum(TrafficCostUnit::class)],
            'source.rate_unit' => ['required', Rule::enum(TrafficCostUnit::class)],
            'source.rate_mobile' => [...$money, 'max:100'],
            'source.rate_desktop' => [...$money, 'max:100'],
            'source.fixed_amount' => [...$money, Rule::requiredIf(($source['spend_mode'] ?? null) === TrafficSpendMode::Fixed->value)],
            'source.fixed_period' => ['nullable', Rule::enum(TrafficFixedPeriod::class), Rule::requiredIf(($source['spend_mode'] ?? null) === TrafficSpendMode::Fixed->value)],
            'source.fixed_from' => ['nullable', 'date_format:Y-m-d', Rule::requiredIf(($source['spend_mode'] ?? null) === TrafficSpendMode::Fixed->value)],
            'source.fixed_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:source.fixed_from'],
            'source.block_level' => ['required', Rule::enum(TrafficBlockLevel::class)],
            'source.block_auto' => ['boolean'],
            'source.block_daily_cap' => ['required', 'integer', 'min:1', 'max:100'],
            // Its own block rule thresholds, refused as the general ones are; empty keeps the general one.
            ...collect(BlockRule::validation())->mapWithKeys(fn (array $rules, string $key): array => ['source.'.$key => ['nullable', ...$rules]])->all(),
            'source.place_site' => ['nullable', 'string', 'max:120'],
            'source.place_position' => ['nullable', 'string', 'max:120'],
            'source.creatives' => ['nullable', 'array', 'max:20'],
            'source.creatives.*' => ['string', 'regex:/^[a-z0-9_-]{1,40}$/', 'distinct'],
            'rules' => ['array', 'max:'.(int) config('traffic.rules_per_source', 20)],
            'rules.*' => ['array'],
            'rules.*.id' => ['nullable', 'integer'],
            'rules.*.event' => ['required', Rule::in(array_map(fn (TrafficEvent $event): string => $event->value, [...TrafficEvent::postbackEvents(), TrafficEvent::FunnelGoal]))],
            'rules.*.goal_id' => ['nullable', 'integer'],
            'rules.*.goal_step' => ['nullable', 'integer'],
            'rules.*.campaign_id' => ['nullable', 'integer'],
            'rules.*.goal_code' => ['nullable', 'string', 'max:60'],
            'rules.*.needs_event' => ['nullable', Rule::in(array_map(fn (TrafficEvent $event): string => $event->value, TrafficEvent::settledFloors()))],
            'rules.*.url_template' => ['present', 'nullable', 'string', 'max:'.PostbackTemplate::MAX_LENGTH],
            'rules.*.enabled' => ['boolean'],
        ], collect(BlockRule::messages())->mapWithKeys(fn (string $message, string $key): array => ['source.'.$key => $message])->all(), ['source.link_key' => 'key', 'source.name' => 'name', ...collect(BlockRule::names())->mapWithKeys(fn (string $name, string $key): array => ['source.'.$key => $name])->all()]);

        $validator->after(function ($validator) use ($network, $source, $rules): void {
            if ($network) {
                foreach (LinkParams::violations(is_array($source['link_params'] ?? null) ? $source['link_params'] : [], array_values(array_map(strval(...), (array) config('traffic.reserved_params', [])))) as $problem) {
                    $validator->errors()->add($problem['index'] >= 0 ? "source.link_params.{$problem['index']}.{$problem['field']}" : 'source.link_params', $problem['message']);
                }
            } elseif (($source['link_params'] ?? []) !== []) {
                $validator->errors()->add('source.link_params', 'A banner or link carries no network parameters.');
            }

            if (! $network && $rules !== []) {
                $validator->errors()->add('rules', 'A banner or link sends no postbacks.');
            }

            // A rate left blank is none, as it is saved; a rate of 0 is one.
            if (($source['spend_mode'] ?? null) === TrafficSpendMode::Rate->value && trim((string) ($source['rate_mobile'] ?? '')) === '' && trim((string) ($source['rate_desktop'] ?? '')) === '') {
                $validator->errors()->add('source.rate_mobile', 'Enter a rate for mobile, desktop or both.');
            }

            $seen = [];
            $text = fn (mixed $value): string => is_scalar($value) ? trim((string) $value) : '';

            // What is no rule at all is refused above.
            foreach (array_filter($rules, is_array(...)) as $index => $rule) {
                $template = $text($rule['url_template'] ?? '');

                if ((bool) ($rule['enabled'] ?? false)) {
                    foreach (PostbackTemplate::violations($template) as $problem) {
                        $validator->errors()->add("rules.{$index}.url_template", $problem);
                    }
                }

                // As they are saved: the goal code trimmed, a step of 0 as none.
                $key = implode('|', [$text($rule['event'] ?? ''), ...self::isOfGoal($rule) ? [$text($rule['goal_id'] ?? ''), (int) $text($rule['goal_step'] ?? ''), $text($rule['campaign_id'] ?? '')] : [], $text($rule['goal_code'] ?? ''), $template]);

                if (in_array($key, $seen, true)) {
                    $validator->errors()->add("rules.{$index}.url_template", 'Another rule already sends this address for this event.');
                }

                $seen[] = $key;
            }
        });

        try {
            $validator->validate();
        } catch (ValidationException $exception) {
            $messages = [];

            foreach ($exception->errors() as $field => $errors) {
                $messages[preg_replace('/^source\./', '', $field)] = $errors;
            }

            throw ValidationException::withMessages($messages);
        }
    }

    /**
     * @param  array<string, mixed>  $source
     * @return array<string, mixed>
     */
    private function attributes(TrafficSourceType $type, array $source): array
    {
        $money = fn (string $key, int $scale = 4): ?string => ($source[$key] ?? null) === null || $source[$key] === '' ? null : TrafficMoney::stored((string) $source[$key], $scale);
        $network = $type === TrafficSourceType::Network;

        return [
            'name' => trim((string) $source['name']),
            'link_key' => (string) $source['link_key'],
            'attribution_days' => (int) $source['attribution_days'],
            'click_id_ttl_hours' => isset($source['click_id_ttl_hours']) ? (int) $source['click_id_ttl_hours'] : null,
            'target_cpa' => $money('target_cpa'),
            'reporting_timezone' => (string) $source['reporting_timezone'],
            'link_params' => $network ? array_values(array_map(fn (array $param): array => [
                'kind' => (string) $param['kind'],
                'label' => trim((string) $param['label']),
                'param' => (string) $param['param'],
                'token' => trim((string) ($param['token'] ?? '')),
                'note' => trim((string) ($param['note'] ?? '')),
            ], (array) ($source['link_params'] ?? []))) : [],
            'response_rules' => $network && is_array($source['response_rules'] ?? null) ? [
                'rules' => array_values(array_map(fn (array $rule): array => ['outcome' => (string) $rule['outcome'], 'match' => (string) $rule['match'], 'text' => trim((string) $rule['text'])], (array) ($source['response_rules']['rules'] ?? []))),
                'otherwise' => (string) ($source['response_rules']['otherwise'] ?? 'ok'),
            ] : null,
            'spend_mode' => TrafficSpendMode::from((string) $source['spend_mode']),
            'spend_estimate' => $source['spend_estimate'] ?? null,
            'cost_unit' => TrafficCostUnit::from((string) $source['cost_unit']),
            'rate_unit' => TrafficCostUnit::from((string) $source['rate_unit']),
            'rate_mobile' => $money('rate_mobile', 6),
            'rate_desktop' => $money('rate_desktop', 6),
            'fixed_amount' => $network ? null : $money('fixed_amount', 2),
            // A period cleared outside Fixed comes back empty: no period. Fixed itself asks for one when validated.
            'fixed_period' => $network || trim((string) ($source['fixed_period'] ?? '')) === '' ? null : TrafficFixedPeriod::from(trim((string) $source['fixed_period'])),
            // A date field cleared in the browser comes back empty: no date, not today.
            'fixed_from' => $network || trim((string) ($source['fixed_from'] ?? '')) === '' ? null : $source['fixed_from'],
            'fixed_to' => $network || trim((string) ($source['fixed_to'] ?? '')) === '' ? null : $source['fixed_to'],
            'block_level' => TrafficBlockLevel::from((string) $source['block_level']),
            'block_auto' => (bool) ($source['block_auto'] ?? false),
            'block_daily_cap' => (int) $source['block_daily_cap'],
            // A banner is never judged by the block rule: it keeps no thresholds of its own.
            ...array_combine(BlockRule::KEYS, array_map(fn (string $key): int|string|null => $network ? BlockRule::stored($key, $source[$key] ?? null) : null, BlockRule::KEYS)),
            'place_site' => $network ? null : (($source['place_site'] ?? '') !== '' ? trim((string) $source['place_site']) : null),
            'place_position' => $network ? null : (($source['place_position'] ?? '') !== '' ? trim((string) $source['place_position']) : null),
            'creatives' => $network ? null : array_values((array) ($source['creatives'] ?? [])),
        ];
    }

    /** @param  array<string, mixed>  $rule */
    private static function isOfGoal(array $rule): bool
    {
        return ($rule['event'] ?? '') === TrafficEvent::FunnelGoal->value;
    }

    /**
     * Checks the goals the rules are of, held until the source is saved: none
     * is deleted, archived, made no goal or given other steps meanwhile
     * (ChangesFunnels). A rule switched off can be of one archived.
     *
     * @param  list<array<string, mixed>>  $rules
     *
     * @throws ValidationException
     */
    private function holdGoals(?TrafficSource $existing, array $rules): void
    {
        $accounts = array_find($rules, fn (array $rule): bool => ($rule['event'] ?? '') === TrafficEvent::Account->value && (bool) ($rule['enabled'] ?? false)) !== null;
        $rules = array_filter($rules, self::isOfGoal(...));

        if ($rules === []) {
            return;
        }

        $chosen = fn (string $key): array => array_values(array_unique(array_filter(array_map(fn (array $rule): int => (int) ($rule[$key] ?? 0), $rules))));
        $goals = Funnel::query()->whereKey($chosen('goal_id'))->where('is_goal', true)->orderBy('id')->sharedLock()->get()->keyBy('id');
        $campaigns = $existing === null ? [] : TrafficCampaign::query()->where('source_id', $existing->id)->whereKey($chosen('campaign_id'))->pluck('id')->all();
        $on = $problems = [];

        foreach ($rules as $index => $rule) {
            $goal = $goals->get((int) ($rule['goal_id'] ?? 0));
            $campaign = (int) ($rule['campaign_id'] ?? 0);
            $step = (int) ($rule['goal_step'] ?? 0);
            $enabled = (bool) ($rule['enabled'] ?? false);

            if ($goal === null) {
                $problems["rules.{$index}.goal_id"] = 'Choose the goal it tells of.';
            } elseif ($enabled && $goal->isArchived()) {
                $problems["rules.{$index}.goal_id"] = 'This goal is archived. Restore it in Analytics → Funnels, choose another, or switch the postback off.';
            } elseif ($step !== 0 && ! GoalPostback::canStopAt($goal, $step)) {
                $problems["rules.{$index}.goal_step"] = 'The goal has no such step on the way any more. Choose again when it is sent.';
            } elseif ($campaign !== 0 && ! in_array($campaign, $campaigns, true)) {
                $problems["rules.{$index}.campaign_id"] = 'This campaign isn’t the source’s. Choose another.';
            } elseif ($enabled && $accounts && GoalPostback::isToldBy(TrafficEvent::Account, $goal)) {
                $problems["rules.{$index}.goal_id"] = '“'.TrafficEvent::Account->label().'” tells of every account already: one postback for one account. Switch one of the two off.';
            } elseif ($enabled) {
                foreach ($on as $other) {
                    if ($other['goal'] === $goal->id && ($other['campaign'] === 0 || $campaign === 0 || $other['campaign'] === $campaign)) {
                        $problems["rules.{$index}.goal_id"] = '“'.$goal->name.'” is already told of for these clicks: one postback a click for one goal. Switch one of the two off, or give each a campaign of its own.';
                    }
                }

                $on[] = ['goal' => $goal->id, 'campaign' => $campaign];
            }
        }

        if ($problems !== []) {
            throw ValidationException::withMessages($problems);
        }
    }

    /**
     * The rules as the editor lists them: kept, changed, added, and the ones
     * it no longer lists removed. A postback already sent for a removed rule
     * keeps its record, without the rule.
     *
     * @param  list<array<string, mixed>>  $rules
     */
    private function saveRules(TrafficSource $source, array $rules): void
    {
        $kept = [];

        foreach ($rules as $position => $rule) {
            $id = isset($rule['id']) ? (int) $rule['id'] : null;
            $record = $id === null ? new TrafficPostbackRule : TrafficPostbackRule::query()->where('source_id', $source->id)->whereKey($id)->first();

            if ($record === null) {
                throw CannotManageTrafficException::becauseItChanged();
            }

            $of = self::isOfGoal($rule)
                ? array_map(fn (string $key): ?int => (int) ($rule[$key] ?? 0) ?: null, ['goal_id' => 'goal_id', 'goal_step' => 'goal_step', 'campaign_id' => 'campaign_id'])
                : ['goal_id' => null, 'goal_step' => null, 'campaign_id' => null];
            $enabled = (bool) ($rule['enabled'] ?? false);
            $goesOn = $enabled && $record->enabled && $record->told_since !== null && $record->only(array_keys($of)) === $of;

            $record->forceFill([
                'source_id' => $source->id,
                ...$of,
                'told_since' => match (true) {
                    $of['goal_id'] === null || ! $enabled => null,
                    $goesOn => $record->told_since,
                    default => now(),
                },
                'event' => TrafficEvent::from((string) $rule['event']),
                'goal_code' => ($rule['goal_code'] ?? '') !== '' ? trim((string) $rule['goal_code']) : null,
                // Only a settled visit is asked how far it got; another event keeps no floor it can't show.
                'needs_event' => $rule['event'] === TrafficEvent::Settled->value && ($rule['needs_event'] ?? '') !== '' ? TrafficEvent::from((string) $rule['needs_event']) : null,
                'url_template' => trim((string) ($rule['url_template'] ?? '')),
                'enabled' => $enabled,
                'position' => $position,
            ])->save();

            $kept[] = $record->id;
        }

        TrafficPostbackRule::query()->where('source_id', $source->id)->whereNotIn('id', $kept)->delete();
    }
}
