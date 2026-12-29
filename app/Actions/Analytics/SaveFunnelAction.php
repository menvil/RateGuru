<?php

namespace App\Actions\Analytics;

use App\Actions\Analytics\Concerns\ChangesFunnels;
use App\Enums\FunnelEventKind;
use App\Exceptions\Analytics\InvalidFunnelException;
use App\Exceptions\Traffic\CannotManageTrafficException;
use App\Models\Funnel;
use App\Models\User;
use App\Support\Analytics\Funnels\FunnelDefinition;
use App\Support\Analytics\Funnels\FunnelName;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Saves a funnel as its editor holds it: a name no other funnel has, what it
 * counts (FunnelDefinition), and whether it is a goal. What is wrong is said
 * by the field it is about — a step by its place —, and nothing is written.
 * One edited is saved only at the version its editor was drawn from
 * (lock_version); one saved as it was changes nothing. What changed is a line
 * of the funnel's history.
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

            return $changes === [] ? $funnel : $this->change($funnel, $locked, $saved, FunnelEventKind::Changed, implode('. ', $changes));
        });
    }

    /**
     * @param  array{name: string, definition: array<string, mixed>, is_goal: bool}  $saved
     * @return list<string> each thing that changed, said for the history
     */
    private function changes(Funnel $funnel, array $saved): array
    {
        $changes = $funnel->name === $saved['name'] ? [] : ["Renamed from “{$funnel->name}”"];
        // Read again, so one saved before something could be told apart from its default isn't a change.
        $before = rescue(fn (): array => $funnel->counts()->toArray(), $funnel->definition, false);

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
