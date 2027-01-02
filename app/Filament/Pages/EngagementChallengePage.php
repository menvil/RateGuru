<?php

namespace App\Filament\Pages;

use App\Actions\Engagement\AddChallengeCodesAction;
use App\Actions\Engagement\SaveEngagementChallengeAction;
use App\Exceptions\Engagement\CannotManageEngagementException;
use App\Filament\Pages\Concerns\ChangesEngagement;
use App\Jobs\Engagement\MeasureChallengeEffectJob;
use App\Livewire\Admin\EngagementConditionEditor;
use App\Models\EngagementChallenge;
use App\Models\EngagementChallengeEntry;
use App\Models\EngagementMedal;
use App\Queries\Engagement\ChallengeReportQuery;
use App\Support\Engagement\Conditions\ConditionPeriod;
use App\Support\Engagement\Conditions\ConditionRow;
use App\Support\Engagement\Conditions\EngagementCondition;
use App\Support\Engagement\QuestRewards;
use App\Support\Translations\ProjectContentSection;
use App\Support\Translations\ProjectTranslationCatalog;
use App\Support\Translations\TranslatableField;
use Carbon\CarbonImmutable;
use Filament\Pages\Page;
use Filament\Panel;
use Filament\Support\Enums\Width;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;

/**
 * One challenge (docs/admin/engagement.md, "Challenges"): its name,
 * description and status; when it opens and closes and the days each member
 * has; who it is for; its tasks, counted in a member's days in it; the reward
 * everyone who does them gets; its prize — what it is, how many, entries
 * overbooked by how much; the control group it is measured against; its
 * rules; and, once members were shown it, its report. One draft, saved from
 * the top bar (SaveEngagementChallengeAction). What members were entered on
 * stays: Duplicate makes a draft to change.
 */
final class EngagementChallengePage extends Page
{
    use ChangesEngagement;

    protected string $view = 'filament.pages.engagement-challenge';

    // A screen drawn in Admin v2 brings its own header band and gutter.
    protected Width|string|null $maxContentWidth = 'rg-admin-main';

    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $slug = 'engagement/challenges/{challenge}';

    #[Locked]
    public int $challengeId = 0;

    /** @var array<string, mixed> the draft */
    public array $data = [];

    /** @var array<string, mixed> what is saved, as the draft holds it */
    #[Locked]
    public array $saved = [];

    /**
     * Its effect against its control group as last measured in the background (MeasureChallengeEffectJob), read as
     * the page opens; null until it first is.
     *
     * @var array{shown: float|null, control: float|null, measured: array{shown: int, control: int}, measured_at: string}|null
     */
    #[Locked]
    public ?array $effect = null;

    /**
     * Its report's figures, read as the page opens and once it is saved — never again for each step of an editor.
     *
     * @var array<string, mixed>|null
     */
    #[Locked]
    public ?array $figures = null;

    /** Where Translation Center lists its texts — none while it does not — found as the page opens and once it is saved. */
    #[Locked]
    public ?string $translateHref = null;

    /** Prize codes pasted to load, one a line. */
    public string $codes = '';

    /** @var array{entered: bool, joined: bool}|null whether members were entered in it and joined, read once a request */
    private ?array $members = null;

    public static function canAccess(): bool
    {
        return Gate::allows('manage-engagement');
    }

    public static function getRelativeRouteName(Panel $panel): string
    {
        return 'engagement.challenge';
    }

    public function mount(string $challenge): void
    {
        $found = EngagementChallenge::query()->where('key', $challenge)->first();

        // Opened by its id, as Translation Center links it: at its key's own address.
        if ($found === null && ctype_digit($challenge)) {
            $byId = EngagementChallenge::query()->find((int) $challenge) ?? abort(404);
            $this->redirect(self::getUrl(['challenge' => $byId->key]));

            return;
        }

        $found ??= abort(404);
        $this->challengeId = (int) $found->id;
        $this->data = $this->saved = self::draft($found);
        $this->effect = $this->entered() && $found->control > 0 ? MeasureChallengeEffectJob::latest($found, CarbonImmutable::now()) : null;
        $this->readReport($found);
    }

    /** Its figures and where its texts are translated, read once rather than for each step of an editor. */
    private function readReport(EngagementChallenge $challenge): void
    {
        $this->figures = $this->entered() ? app(ChallengeReportQuery::class)->figures($challenge) : null;
        $unit = "engagement_challenges:{$challenge->id}:name";
        // Translation Center lists a challenge's texts once it is out of draft and members see Engagement.
        $this->translateHref = app(ProjectTranslationCatalog::class)->find($unit) === null ? null
            : TranslationCenterPage::getUrl(['section' => ProjectContentSection::EngagementChallenges->value, 'unit' => $unit]);
    }

    public function getTitle(): string
    {
        return $this->saved['name'] ?? 'Challenge';
    }

    public function addReward(): void
    {
        $free = array_diff(array_keys(QuestRewards::KINDS), array_column($this->data['rewards'], 'type'));

        if (! $this->entered() && $free !== []) {
            $this->data['rewards'][] = self::reward((string) reset($free));
        }
    }

    public function removeReward(int $index): void
    {
        if (! $this->entered() && count($this->data['rewards']) > 1) {
            unset($this->data['rewards'][$index]);
            $this->data['rewards'] = array_values($this->data['rewards']);
        }
    }

    /** A reward's kind changed: its value starts afresh. */
    public function pickReward(int $index, string $type): void
    {
        if (! $this->entered() && isset($this->data['rewards'][$index]) && array_key_exists($type, QuestRewards::KINDS)
            && ! in_array($type, array_column($this->data['rewards'], 'type'), true)) {
            $this->data['rewards'][$index] = self::reward($type);
        }
    }

    #[On('discard-engagement-challenge')]
    public function discard(): void
    {
        $this->data = $this->saved;
        $this->resetErrorBag();
    }

    #[On('save-engagement-challenge')]
    public function save(): void
    {
        $this->resetErrorBag();
        $challenge = EngagementChallenge::query()->find($this->challengeId) ?? abort(404);
        $data = $this->data;
        $prized = (bool) $data['has_prize'];

        // A prize switched on gives at least one: none would switch it off unasked and drop what it says.
        if ($prized && (int) $data['prizes'] < 1) {
            $this->addError('data', 'A prize has at least 1: switch "A prize" off for none.');

            return;
        }

        try {
            $saved = app(SaveEngagementChallengeAction::class)->handle($this->engagementAdmin(), $challenge, [
                'name' => (string) $data['name'],
                'description' => (string) $data['description'],
                'rules' => (string) $data['rules'],
                'status' => (string) $data['status'],
                // A day left as it was keeps its moment as stored; a day changed starts at its midnight, UTC.
                'opens_at' => $data['opens_on'] === '' ? null : ($data['opens_on'] === $this->saved['opens_on'] ? $challenge->opens_at?->utc()->format('Y-m-d H:i') : $data['opens_on'].' 00:00'),
                'closes_at' => $data['closes_on'] === '' ? null : ($data['closes_on'] === $this->saved['closes_on'] ? $challenge->closes_at?->utc()->format('Y-m-d H:i') : $data['closes_on'].' 00:00'),
                'days' => (int) $data['days'],
                'audience' => [
                    'who' => (string) $data['who'],
                    'away_days' => (int) $data['away_days'],
                    'countries' => array_values(array_filter(array_map(trim(...), explode(',', (string) $data['countries'])))),
                ],
                'tasks' => $data['tasks'],
                'rewards' => array_values(array_map(fn (array $reward): array => match ($reward['type']) {
                    QuestRewards::XP => ['type' => $reward['type'], 'xp' => $reward['xp']],
                    QuestRewards::MEDAL => ['type' => $reward['type'], 'medal' => $reward['medal']],
                    default => ['type' => $reward['type'], 'count' => $reward['count']],
                }, $data['rewards'])),
                'prize' => $prized ? (string) $data['prize'] : null,
                'prizes' => $prized ? (int) $data['prizes'] : 0,
                'overbooking' => $prized ? (int) $data['overbooking'] : 0,
                'control' => (int) $data['control'],
            ]);
        } catch (CannotManageEngagementException $exception) {
            if ($exception->isNotAllowed()) {
                $this->refused($exception);
            } else {
                $this->addError('data', $exception->getMessage());
            }

            return;
        }

        $this->data = $this->saved = self::draft($saved);
        $this->members = null;
        $this->readReport($saved);
        $this->dispatch('rg-admin-toast', message: "Saved {$saved->name}.", tone: 'success');
    }

    /** Codes loaded ahead (AddChallengeCodesAction): each given to one member as their prize is given, the oldest first. */
    public function addCodes(): void
    {
        $this->resetErrorBag('codes');
        $challenge = EngagementChallenge::query()->find($this->challengeId) ?? abort(404);

        try {
            $added = app(AddChallengeCodesAction::class)->handle($this->engagementAdmin(), $challenge, $this->codes);
        } catch (CannotManageEngagementException $exception) {
            if ($exception->isNotAllowed()) {
                $this->refused($exception);
            } else {
                $this->addError('codes', $exception->getMessage());
            }

            return;
        }

        $this->codes = '';
        $this->dispatch('rg-admin-toast', message: 'Loaded '.number_format($added).' '.($added === 1 ? 'code' : 'codes').'.', tone: 'success');
    }

    public function duplicate(): void
    {
        $challenge = EngagementChallenge::query()->find($this->challengeId) ?? abort(404);

        try {
            $copy = app(SaveEngagementChallengeAction::class)->duplicate($this->engagementAdmin(), $challenge);
        } catch (CannotManageEngagementException $exception) {
            $this->refused($exception);

            return;
        }

        $this->redirect(self::getUrl(['challenge' => $copy->key]));
    }

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        $challenge = EngagementChallenge::query()->find($this->challengeId) ?? abort(404);
        $now = CarbonImmutable::now();
        $translated = collect([$challenge->name_translations, $challenge->description_translations, $challenge->rules_translations, $challenge->prize_translations])
            ->filter(fn ($texts): bool => collect($texts ?? [])->contains(fn (mixed $text): bool => TranslatableField::isPresent($text)))->count();
        $prizes = (int) $this->data['prizes'];
        $seats = EngagementChallenge::seatsFor($prizes, (int) $this->data['overbooking']);

        return [
            'entered' => $this->entered(),
            'joined' => $this->joined(),
            'stage' => EngagementChallengesPage::stage($challenge, $now),
            // Its effect asked for and not measured yet: said so, rather than nothing.
            'measuring' => $this->entered() && $challenge->control > 0 && $this->effect === null,
            'seatsSay' => $seats !== null
                ? 'Up to '.number_format($seats).' members can be in it at once for '.number_format($prizes).' '.($prizes === 1 ? 'prize' : 'prizes').'.'
                : 'Without a prize, any number can join.',
            'joinedPeriod' => ['type' => ConditionPeriod::JOINED],
            // Its codes: loaded, and those left to give.
            'codeCounts' => $challenge->prizes > 0 ? [
                'loaded' => $challenge->codes()->count(),
                'left' => $challenge->codes()->whereNull('given_at')->count(),
            ] : null,
            // The medals a challenge can give — switched on, not hidden, not in tiers — and the one it gives already, said so.
            'medals' => EngagementMedal::query()->where('type', '!=', EngagementMedal::TIERS)
                ->where(fn ($query) => $query->where(fn ($givable) => $givable->where('status', EngagementMedal::ACTIVE)->where('hidden', false))
                    ->orWhereIn('key', QuestRewards::medalKeys($this->saved['rewards'] ?? [])))
                ->orderBy('name')->get(['key', 'name', 'status', 'hidden'])
                ->mapWithKeys(fn (EngagementMedal $medal): array => [$medal->key => $medal->name.($medal->status !== EngagementMedal::ACTIVE || $medal->hidden ? ' (not given now)' : '')])->all(),
            'savedTasks' => self::rowsIn($this->saved['tasks']),
            'savedReward' => QuestRewards::describe($this->saved['rewards']),
            'translations' => [
                'text' => $translated === 0 ? 'Its texts are in English only.' : "{$translated} of its texts are in other languages too.",
                'href' => $this->translateHref,
            ],
        ];
    }

    /** Whether members were entered in it — shown it or kept out: what they were entered on stays. */
    private function entered(): bool
    {
        return $this->members()['entered'];
    }

    /** Whether a member joined it: its rules, accepted, stay. */
    private function joined(): bool
    {
        return $this->members()['joined'];
    }

    /** @return array{entered: bool, joined: bool} */
    private function members(): array
    {
        $entries = fn () => EngagementChallengeEntry::query()->where('challenge_id', $this->challengeId);

        return $this->members ??= ['entered' => $entries()->exists(), 'joined' => $entries()->whereNotNull('joined_at')->exists()];
    }

    /**
     * @param  array<string, mixed>  $condition  as stored
     * @return list<string> a condition's rows in words
     */
    private static function rowsIn(array $condition): array
    {
        try {
            return array_map(fn (ConditionRow $row): string => ucfirst($row->describe()), EngagementCondition::fromArray($condition, joined: true)->rows);
        } catch (InvalidArgumentException) {
            return ['Rows that cannot be read'];
        }
    }

    /** @return array{type: string, xp: int, medal: string, count: int} */
    private static function reward(string $type): array
    {
        return ['type' => $type, 'xp' => 100, 'medal' => (string) EngagementMedal::query()->active()->where('hidden', false)->where('type', '!=', EngagementMedal::TIERS)->orderBy('name')->value('key'), 'count' => 1];
    }

    /** @return array<string, mixed> */
    private static function draft(EngagementChallenge $challenge): array
    {
        return [
            'name' => $challenge->name,
            'description' => (string) $challenge->description,
            'rules' => (string) $challenge->rules,
            'status' => $challenge->status,
            'opens_on' => $challenge->opens_at?->utc()->format('Y-m-d') ?? '',
            'closes_on' => $challenge->closes_at?->utc()->format('Y-m-d') ?? '',
            'days' => $challenge->days,
            'who' => $challenge->audienceWho(),
            'away_days' => $challenge->awayDays(),
            'countries' => implode(', ', $challenge->countries()),
            // As the condition editor holds them, every field a row binds: what it hands back is the same draft.
            'tasks' => EngagementConditionEditor::normalized($challenge->tasks),
            'rewards' => array_map(fn (array $reward): array => [...self::reward((string) $reward['type']), ...$reward], $challenge->rewards),
            'has_prize' => $challenge->prizes > 0,
            'prize' => (string) $challenge->prize,
            'prizes' => max(1, $challenge->prizes),
            'overbooking' => $challenge->overbooking,
            'control' => $challenge->control,
        ];
    }
}
