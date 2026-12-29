<?php

namespace App\Queries\Traffic;

use App\Enums\BuiltInGoal;
use App\Models\Funnel;
use Illuminate\Database\Eloquent\Collection;

/**
 * The goals a campaign can be judged by (Traffic sources → Campaigns): those
 * administrators made, by name, then the site's own in the order they are
 * always listed in. Every campaign without one of its own is judged by the
 * confirmed account.
 */
final class CampaignGoalsQuery
{
    /** @var array<int, Funnel|null> */
    private array $found = [];

    private ?Funnel $everyones = null;

    /** @return array{own: Collection<int, Funnel>, builtIn: Collection<int, Funnel>} */
    public function offered(): array
    {
        $order = array_flip(array_map(fn (BuiltInGoal $goal): string => $goal->value, BuiltInGoal::cases()));
        [$own, $builtIn] = Funnel::query()->offered()->where('is_goal', true)->orderBy('name')->orderBy('id')->get()
            ->partition(fn (Funnel $goal): bool => $goal->built_in === null);

        return ['own' => $own->values(), 'builtIn' => $builtIn->sortBy(fn (Funnel $goal): int => $order[$goal->built_in->value ?? ''] ?? 0)->values()];
    }

    /**
     * The same as a menu lists them, those chosen already among them though
     * they are archived.
     *
     * @param  list<int>  $chosen
     * @return list<array{id: int, name: string}>
     */
    public function choices(array $chosen = []): array
    {
        $offered = $this->offered();
        $goals = [...$offered['own'], ...$offered['builtIn']];
        $archived = array_filter(array_map($this->find(...), array_unique($chosen)), fn (?Funnel $goal): bool => $goal !== null && $goal->isArchived());

        return array_map(fn (Funnel $goal): array => ['id' => $goal->id, 'name' => $goal->name.($goal->isArchived() ? ' · archived' : '')], [...$goals, ...array_values($archived)]);
    }

    /** A goal by its ID, one archived too; none of a funnel that isn't one. */
    public function find(int $id): ?Funnel
    {
        // One that isn't there is remembered as well.
        if (! array_key_exists($id, $this->found)) {
            $this->found[$id] = Funnel::query()->where('is_goal', true)->find($id);
        }

        return $this->found[$id];
    }

    /**
     * Several of them at once, in the order asked for, those that aren't there left out.
     *
     * @param  list<int>  $ids
     * @return list<Funnel>
     */
    public function several(array $ids): array
    {
        $new = array_values(array_diff($ids, array_keys($this->found)));

        if ($new !== []) {
            $this->found = $this->found + Funnel::query()->where('is_goal', true)->whereKey($new)->get()->keyBy('id')->all() + array_fill_keys($new, null);
        }

        return array_values(array_filter(array_map($this->find(...), $ids)));
    }

    /** The confirmed account: what every campaign without a goal of its own is judged by. */
    public function everyones(): Funnel
    {
        return $this->everyones ??= Funnel::query()->where('built_in', BuiltInGoal::Account)->firstOrFail();
    }
}
