<?php

namespace App\Actions\Analytics;

use App\Actions\Analytics\Concerns\ChangesFunnels;
use App\Enums\FunnelEventKind;
use App\Exceptions\Analytics\InvalidFunnelException;
use App\Exceptions\Traffic\CannotManageTrafficException;
use App\Models\Funnel;
use App\Models\TrafficPostbackRule;
use App\Models\User;
use App\Support\Analytics\Funnels\FunnelDefinition;
use App\Support\Analytics\Funnels\FunnelName;
use App\Support\Traffic\Postbacks\GoalPostback;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Saves a funnel as its editor holds it: a name no other funnel has, what it
 * counts (FunnelDefinition), and whether it is a goal. What is wrong is said
 * by the field it is about — a step by its place —, and nothing is written.
 * One edited is saved only at the version its editor was drawn from
 * (lock_version); one saved as it was changes nothing. What changed is a line
 * of the funnel's history. A goal networks are told of is told by its new
 * steps from then on: what was reached before isn't told by them, and a
 * postback of a step it no longer has is moved first.
 */
final class SaveFunnelAction
{
    use ChangesFunnels;

    /** The most funnels administrators can have, those deleted left out. */
    public const int MOST_FUNNELS = 200;

    /**
     * @param  array<string, mixed>  $input  `name`, `definition` as FunnelDefinition::toArray() gives it, `is_goal`
     * @param  int|null  $funnelId  the funnel edited; none for a new one
     * @param  int|null  $lockVersion  the edited funnel's version as its editor was drawn from; without one it is refused as changed meanwhile
     *
     * @throws CannotManageTrafficException|ValidationException
     */
    public function handle(User $admin, ?int $funnelId, array $input, ?int $lockVersion = null): Funnel
    {
        $name = is_string($input['name'] ?? null) ? FunnelName::tidy($input['name']) : null;

        Validator::make(['name' => $name], ['name' => ['required', 'string', 'max:120']], ['name.required' => 'Name the funnel.'])->validate();

        try {
            $definition = FunnelDefinition::fromArray(is_array($input['definition'] ?? null) ? $input['definition'] : []);
        } catch (InvalidFunnelException $invalid) {
            throw ValidationException::withMessages([$invalid->step === null ? 'definition' : "steps.{$invalid->step}" => $invalid->getMessage()]);
        }

        $saved = ['name' => (string) $name, 'definition' => $definition->toArray(), 'is_goal' => (bool) ($input['is_goal'] ?? false)];

        return DB::transaction(function () use ($admin, $funnelId, $saved, $definition, $lockVersion): Funnel {
            $locked = $this->lockAdministrator($admin);
            $this->lockNames();
            $funnel = $funnelId === null ? null : $this->lockFunnel($funnelId, $lockVersion ?? 0);

            if ($this->isNamed($saved['name'], $funnelId)) {
                throw ValidationException::withMessages(['name' => 'Another funnel has this name.']);
            }

            if ($funnel === null) {
                if (Funnel::query()->whereNull('built_in')->count() >= self::MOST_FUNNELS) {
                    throw CannotManageTrafficException::because('There are already '.self::MOST_FUNNELS.' funnels, the most there can be. Delete one first.');
                }

                $funnel = Funnel::query()->forceCreate([...$saved, 'created_by_user_id' => $locked->id, 'lock_version' => 1]);
                $this->tell($funnel, $locked, FunnelEventKind::Created, count($definition->steps).' steps, '.lcfirst($definition->window->label()).($saved['is_goal'] ? ', a goal' : ''));

                return $funnel;
            }

            if ($funnel->isArchived()) {
                throw CannotManageTrafficException::because('This funnel is archived. Restore it to change it.');
            }

            if ($funnel->is_goal && ! $saved['is_goal']) {
                $this->refuseWhileInUse($funnel, 'Give them another goal before it stops being one.');
            }

            $changes = $this->changes($funnel, $saved);

            if (self::countsNow($funnel) !== $saved['definition']) {
                $this->tellByNewSteps($funnel, $saved['definition']);
            }

            return $changes === [] ? $funnel : $this->change($funnel, $locked, $saved, FunnelEventKind::Changed, implode('. ', $changes));
        });
    }

    /** @return array<string, mixed> what it counts, read again: one saved before something could be told apart from its default isn't a change */
    private static function countsNow(Funnel $funnel): array
    {
        return rescue(fn (): array => $funnel->counts()->toArray(), $funnel->definition, false);
    }

    /** @param  array<string, mixed>  $definition  what the goal counts from now on */
    private function tellByNewSteps(Funnel $goal, array $definition): void
    {
        $rules = TrafficPostbackRule::query()->where('goal_id', $goal->id)->with('source:id,name')->get();
        $changed = (new Funnel)->forceFill(['definition' => $definition]);

        foreach ($rules as $rule) {
            if ($rule->goal_step !== null && ! GoalPostback::canStopAt($changed, $rule->goal_step)) {
                throw CannotManageTrafficException::because('The postback to “'.$rule->source?->name.'” is sent at step '.$rule->goal_step.', which would no longer be a step on the way. Change that in Traffic sources → Sources first.');
            }
        }

        TrafficPostbackRule::query()->where('goal_id', $goal->id)->where('enabled', true)->update(['told_since' => now()]);
    }

    /**
     * @param  array{name: string, definition: array<string, mixed>, is_goal: bool}  $saved
     * @return list<string> each thing that changed, said for the history
     */
    private function changes(Funnel $funnel, array $saved): array
    {
        $changes = $funnel->name === $saved['name'] ? [] : ["Renamed from “{$funnel->name}”"];
        $before = self::countsNow($funnel);

        foreach (['steps' => 'Steps changed', 'order' => 'Order changed', 'window' => 'Time changed', 'audience' => 'Who enters changed'] as $part => $said) {
            if (($before[$part] ?? null) !== $saved['definition'][$part]) {
                $changes[] = $said;
            }
        }

        if ($funnel->is_goal !== $saved['is_goal']) {
            $changes[] = $saved['is_goal'] ? 'Made a goal' : 'No longer a goal';
        }

        return $changes;
    }
}
