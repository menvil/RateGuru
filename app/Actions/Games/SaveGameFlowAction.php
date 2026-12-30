<?php

namespace App\Actions\Games;

use App\Actions\Games\Concerns\LocksGameDraft;
use App\Actions\Games\Concerns\SavesOnlyChanges;
use App\Actions\Translations\RecordProjectTranslationSourceAction;
use App\Data\Games\GameFlowDraft;
use App\Enums\GameFlowGoal;
use App\Enums\GameFlowStepType;
use App\Enums\GameStepAudience;
use App\Exceptions\Games\CannotManageGameException;
use App\Models\Funnel;
use App\Models\GameFlow;
use App\Models\GameFlowStep;
use App\Models\User;
use App\Support\Games\Duel\DuelDefaultTexts;
use App\Support\Games\Flow\GameFlowStepSettings;
use App\Support\Games\Flow\ListedGoal;
use App\Support\Locale\LocaleManager;
use App\Support\Observability\DomainLogger;
use App\Support\Translations\ProjectContentSection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Saves a flow's steps as the Flow tab holds them: in order, each of a known
 * type with the audience its type allows, settings its type takes and texts
 * within their lengths. Steps the draft no longer has are removed. A flow may
 * be saved while it is not yet valid; the publish report says what it lacks.
 * A new Duel step's texts still in the site's own words come with the site's
 * own translations of them, recorded as made from that English. A published
 * version never changes: it keeps its own snapshot.
 */
final class SaveGameFlowAction
{
    use LocksGameDraft;
    use SavesOnlyChanges;

    /** The longest each text holds, by column or key. */
    public const TEXT_MAX = [
        'title' => 160, 'body' => 600, 'button_label' => 60, 'secondary_label' => 80, 'field_label' => 60, 'notice' => 300, 'consent_label' => 300,
        'challenge_title' => 120, 'challenge_text' => 300, 'challenge_button' => 60, 'ladder_title' => 120,
        'win_title' => 80, 'next_button' => 60, 'lose_title' => 80, 'rematch_button' => 60,
        'save_title' => 120, 'save_text' => 300, 'gate_title' => 120, 'gate_text' => 300, 'gate_skip' => 60,
        'champion_title' => 120, 'champion_text' => 300,
        'locked_title' => 160, 'locked_prompt' => 160, 'locked_more' => 60,
    ];

    public const MOST_STEPS = 20;

    public function __construct(
        private readonly DomainLogger $logger,
        private readonly LocaleManager $locales,
        private readonly RecordProjectTranslationSourceAction $sources,
    ) {}

    /**
     * @throws CannotManageGameException
     * @throws ValidationException keyed as the draft's paths
     */
    public function handle(User $admin, GameFlow $flow, GameFlowDraft $draft, int $expectedLockVersion): void
    {
        if (! $admin->can('manage-games')) {
            throw CannotManageGameException::becauseUserIsNotAllowed();
        }

        $rules = [
            'steps' => ['array', 'max:'.self::MOST_STEPS],
            'steps.*.id' => ['nullable', 'integer', Rule::exists('game_flow_steps', 'id')->where('flow_id', $flow->id)],
            'steps.*.key' => ['required', 'string', 'max:40', 'distinct'],
            'steps.*.type' => ['required', Rule::enum(GameFlowStepType::class)],
            'steps.*.audience' => ['required', Rule::enum(GameStepAudience::class)],
            'steps.*.settings' => ['array'],
            'steps.*.texts' => ['array'],
        ];

        foreach (self::TEXT_MAX as $column => $max) {
            $rules["steps.*.texts.{$column}"] = ['nullable', 'string', 'max:'.$max];
        }

        // One of the game's own by its word, or one of Analytics → Funnels, which is looked up as it is saved.
        $rules['goal'] = ListedGoal::idIn($draft->goal) !== null ? [] : ['nullable', Rule::enum(GameFlowGoal::class)];

        Validator::make(['steps' => $draft->steps, 'goal' => $draft->goal], $rules)->validate();

        DB::transaction(function () use ($admin, $flow, $draft, $expectedLockVersion): void {
            $lockedAdmin = $this->lockAdministrator($admin);
            $game = $this->lockGame((int) $flow->game_id);
            $locked = $this->lockFlow($game, (int) $flow->id, $expectedLockVersion);
            $existing = $locked->steps()->get()->keyBy('id');
            $kept = [];
            // Whether anything players would meet changed: a save of what is already there writes nothing.
            $changed = false;

            foreach ($draft->steps as $position => $data) {
                $type = GameFlowStepType::from((string) $data['type']);
                $step = isset($data['id']) ? $existing->get((int) $data['id']) : null;
                $step ??= new GameFlowStep;
                $texts = [];

                foreach (GameFlowStepType::TEXT_COLUMNS as $column) {
                    $value = trim((string) ($data['texts'][$column] ?? ''));
                    // Only the columns the type uses hold anything.
                    $texts[$column] = array_key_exists($column, $type->texts()) && $value !== '' ? $value : null;
                }

                $texts['texts'] = $type->keyedTexts((array) ($data['texts'] ?? []));
                // A new Duel step's texts still in the site's own words come with the site's own translations of them.
                $translated = ! $step->exists && $type === GameFlowStepType::Duel
                    ? DuelDefaultTexts::translationsOf($texts['texts'] ?? [], array_keys($this->locales->supported()))
                    : [];

                if ($translated !== []) {
                    $texts['texts_translations'] = $translated;
                }

                $settings = GameFlowStepSettings::normalize($type, (array) ($data['settings'] ?? []));

                // Stored before a setting it now has a default for, the step reads as it always did: no change.
                if ($step->exists && $step->type === $type && GameFlowStepSettings::normalize($type, (array) $step->settings) === $settings) {
                    $settings = $step->settings;
                }

                $step->forceFill([
                    'flow_id' => $locked->id,
                    'position' => $position,
                    'type' => $type,
                    'audience' => $type->fixedAudience() ?? GameStepAudience::from((string) $data['audience']),
                    'settings' => $settings,
                    ...$texts,
                ]);
                $changed = $this->keepsChanges($step) || $changed;
                $step->save();
                $kept[] = (int) $step->id;

                if ($translated !== []) {
                    // Translated from this English: changed later, Translation Center shows them outdated.
                    $this->sources->madeWith(ProjectContentSection::GameFlowSteps, (int) $step->id, $texts['texts'] ?? [], array_map(array_keys(...), $translated));
                }
            }

            $gone = $existing->reject(fn (GameFlowStep $step): bool => in_array((int) $step->id, $kept, true));
            $gone->each(fn (GameFlowStep $step) => $step->delete());
            $locked->forceFill($this->goal($locked, $draft));
            $changed = $changed || $gone->isNotEmpty() || $locked->isDirty(['goal', 'goal_id']);

            if ($changed) {
                $locked->forceFill(['lock_version' => $locked->lock_version + 1])->save();
                $this->touchGame($game, $lockedAdmin);
            }

            $flow->setRawAttributes($locked->getAttributes(), true);
        });

        $this->logger->info('game.flow.saved', ['game_id' => $flow->game_id, 'flow_id' => $flow->id, 'admin_id' => $admin->id]);
    }

    /**
     * The goal the draft names, as the flow keeps it. One of Analytics →
     * Funnels is held until the flow is saved: it isn't deleted, or made no
     * goal, meanwhile. One archived is offered to no flow, and stays the goal
     * of those that have it; one the game counts itself is chosen as that.
     *
     * @return array{goal: string|null, goal_id: int|null}
     *
     * @throws ValidationException
     */
    private function goal(GameFlow $flow, GameFlowDraft $draft): array
    {
        $columns = $draft->goalColumns();

        if ($columns['goal_id'] !== null) {
            $listed = Funnel::query()->whereKey($columns['goal_id'])->sharedLock()->first();

            if ($listed === null || ! $listed->is_goal || $listed->built_in?->ofFlow() !== null || ($listed->isArchived() && $flow->goal_id !== $listed->id)) {
                throw ValidationException::withMessages(['goal' => 'This goal is no longer offered. Choose another.']);
            }
        }

        return $columns;
    }
}
