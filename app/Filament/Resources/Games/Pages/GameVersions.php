<?php

namespace App\Filament\Resources\Games\Pages;

use App\Actions\Games\ChangeGameVersionAction;
use App\Actions\Games\PublishGameVersionAction;
use App\Actions\Push\TellPlayersAboutDuelAction;
use App\Enums\GameAudience;
use App\Enums\PushAudience;
use App\Enums\PushKind;
use App\Exceptions\Games\CannotManageGameException;
use App\Filament\Pages\TranslationCenterPage;
use App\Filament\Resources\Games\Concerns\InteractsWithGameEditor;
use App\Filament\Resources\Games\GameFormat;
use App\Filament\Resources\Games\GameResource;
use App\Models\Game;
use App\Models\GameContentSet;
use App\Models\GameFlow;
use App\Models\GameFlowStep;
use App\Models\GameVersion;
use App\Models\PushCampaign;
use App\Models\PushMessage;
use App\Queries\Games\GameDraftQuery;
use App\Queries\Games\GameFlowFactsQuery;
use App\Queries\Games\GameTrafficQuery;
use App\Queries\Games\GameUnpublishedChangesQuery;
use App\Queries\Games\VersionTranslationCoverageQuery;
use App\Support\Games\Drafts\ContentSetReport;
use App\Support\Games\Flow\GameFlowValidator;
use App\Support\Games\Publishing\GamePublishReadiness;
use App\Support\Games\Publishing\VersionSnapshotBuilder;
use Carbon\CarbonImmutable;
use Filament\Resources\Pages\Page;
use Filament\Support\Enums\Width;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

/**
 * A game's Versions tab: a new version — one content set played through one
 * flow, the publish report line by line, published only when every line
 * passes, without traffic or taking over a version's — and every version
 * published, with what it was made from, its traffic, its attempts, and
 * Archive or Restore.
 */
final class GameVersions extends Page
{
    use InteractsWithGameEditor;

    protected static string $resource = GameResource::class;

    protected string $view = 'filament.pages.game-versions';

    protected Width|string|null $maxContentWidth = 'rg-admin-main';

    public int $publishSetId = 0;

    public int $publishFlowId = 0;

    /** A version whose traffic the new one takes over, or none. */
    public string $takeOver = '';

    #[Locked]
    public bool $confirmingPublish = false;

    public bool $showRetired = false;

    /** Whom "Tell players about a new duel" tells (docs/architecture/push.md, "Duel pushes"). */
    public string $tellAudience = 'lost';

    /**
     * The new version starts from the set and flow the address names — the
     * notice on a tab whose saved changes the players don't see sends them —
     * or the first of each; and from the version in traffic to take over,
     * when the address names one.
     */
    public function mount(int|string $record): void
    {
        $game = $this->mountGame($record);
        $sets = GameContentSet::query()->where('game_id', $game->id)->whereNull('archived_at')->orderBy('position')->orderBy('id')->pluck('id')->map(fn ($id): int => (int) $id);
        $flows = GameFlow::query()->where('game_id', $game->id)->whereNull('archived_at')->orderBy('position')->orderBy('id')->pluck('id')->map(fn ($id): int => (int) $id);
        $set = (int) request()->query('set');
        $flow = (int) request()->query('flow');
        $takeOver = (int) request()->query('take_over');

        $this->publishSetId = $sets->contains($set) ? $set : (int) $sets->first();
        $this->publishFlowId = $flows->contains($flow) ? $flow : (int) $flows->first();
        $this->takeOver = in_array($takeOver, app(GameTrafficQuery::class)->versionsInTraffic([(int) $game->id])[(int) $game->id] ?? [], true) ? (string) $takeOver : '';
    }

    public function askPublish(): void
    {
        $this->confirmingPublish = true;
    }

    public function closePublish(): void
    {
        $this->confirmingPublish = false;
    }

    public function publish(): void
    {
        $this->confirmingPublish = false;
        $game = $this->game();

        if ($game === null) {
            return;
        }

        try {
            $version = app(PublishGameVersionAction::class)->handle($this->admin(), $game, $this->publishSetId, $this->publishFlowId, $this->takeOver !== '' ? (int) $this->takeOver : null);
        } catch (CannotManageGameException $exception) {
            $this->toast($exception->getMessage(), 'error');

            return;
        }

        $tookOver = $this->takeOver !== '';
        $this->takeOver = '';
        $this->toast($version->label().($tookOver ? ' published and given that version’s traffic' : ' published. It gets no traffic until you give it a share in Traffic.'));
    }

    public function retire(mixed $id): void
    {
        $this->changeVersion($id, 'retire');
    }

    public function restore(mixed $id): void
    {
        $this->changeVersion($id, 'restore');
    }

    /** Starts telling players about the version's new rival (docs/architecture/push.md, "Duel pushes"). */
    public function tellPlayers(mixed $id): void
    {
        $version = is_numeric($id) ? GameVersion::query()->where('game_id', $this->gameId)->find((int) $id) : null;

        if ($version === null) {
            return;
        }

        try {
            app(TellPlayersAboutDuelAction::class)->handle($this->admin(), $version, PushAudience::tryFrom($this->tellAudience) ?? PushAudience::Lost, CarbonImmutable::now());
        } catch (ValidationException $exception) {
            $this->toast($exception->getMessage(), 'error');

            return;
        }

        $this->toast('Players will hear about '.$version->label().' at 19:00 in their own time, for '.PushCampaign::DAYS.' days.');
    }

    private function changeVersion(mixed $id, string $change): void
    {
        $version = is_numeric($id) ? GameVersion::query()->where('game_id', $this->gameId)->find((int) $id) : null;

        if ($version === null) {
            return;
        }

        try {
            $change === 'retire'
                ? app(ChangeGameVersionAction::class)->retire($this->admin(), $version)
                : app(ChangeGameVersionAction::class)->restore($this->admin(), $version);
        } catch (CannotManageGameException $exception) {
            $this->toast($exception->getMessage(), 'error');

            return;
        }

        $this->toast($version->label().($change === 'retire' ? ' archived' : ' restored'));
    }

    /**
     * What a version published now would freeze besides the flow: the main
     * set with its Personas' answers and — for a flow with a Duel — each rival
     * with its set and the target it would freeze, the boss last, and the
     * rematch sets.
     *
     * @param  array<int, ContentSetReport>  $duelSets
     * @return list<array{label: string, text: string}>
     */
    private function freezes(Game $game, ContentSetReport $main, GameFlow $flow, array $duelSets): array
    {
        $main->set->loadMissing('rounds.personaPicks');
        $snapshot = VersionSnapshotBuilder::buildForPreview($game, $main, $flow, $duelSets);
        $personas = count($snapshot->personas);
        $lines = [['label' => 'Main game', 'text' => $main->set->name.' · '.$snapshot->roundCount().' '.Str::plural('round', $snapshot->roundCount()).($personas > 0 ? ' · answers of '.$personas.' '.Str::plural('Persona', $personas) : '')]];
        $duel = $snapshot->duel;

        if ($duel === null) {
            return $lines;
        }

        foreach ($duel->rungs as $at => $rung) {
            $set = $duel->set($rung['set']);
            $decided = $set === null ? 0 : count(array_filter($set->rounds, fn ($round): bool => $round->scored && $round->answer !== null));
            $lines[] = [
                'label' => $at === count($duel->rungs) - 1 && count($duel->rungs) > 1 ? 'Boss' : 'Rival '.($at + 1),
                'text' => '@'.$rung['name'].' on '.($set->name ?? '—').' · target '.$rung['target'].' of '.$decided,
            ];
        }

        if ($duel->rematchSets !== []) {
            $lines[] = ['label' => 'Rematch', 'text' => implode(', ', array_map(fn (string $key): string => $duel->set($key)->name ?? '—', $duel->rematchSets))];
        }

        return $lines;
    }

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        $game = $this->game();
        abort_if($game === null, 404);

        $sets = app(GameDraftQuery::class)->contentSets((int) $game->id);
        $flows = GameFlow::query()->where('game_id', $game->id)->whereNull('archived_at')->with(['steps', 'listedGoal'])->orderBy('position')->orderBy('id')->get();
        $versions = GameVersion::query()->where('game_id', $game->id)->with(['contentSet', 'flow', 'publishedBy'])->withCount('attempts')->orderByDesc('number')->get();
        $gameIds = array_values(Game::query()->pluck('id')->map(fn (mixed $id): int => (int) $id)->all());
        $traffic = app(GameTrafficQuery::class);
        $shares = [];

        foreach (GameAudience::cases() as $audience) {
            $period = $traffic->currentPeriod((int) $game->id, $audience);
            $shares[$audience->value] = $period?->shares() ?? [];
        }

        // How many splits for a source give each version a share: a version in one alone is in traffic too.
        $splits = [];

        foreach ($traffic->currentSplits((int) $game->id, GameAudience::Anonymous) as $split) {
            foreach (array_keys($split->shares()) as $versionId) {
                $splits[$versionId] = ($splits[$versionId] ?? 0) + 1;
            }
        }

        $reports = [];

        foreach ($sets as $set) {
            $reports[(int) $set->id] = ContentSetReport::of($set);
        }

        $chosenSet = $reports[$this->publishSetId] ?? null;
        $chosenFlow = $flows->firstWhere('id', $this->publishFlowId);
        $duelSets = [];

        if ($chosenSet !== null && $chosenFlow instanceof GameFlow) {
            $duelSetIds = GameDraftQuery::duelSetIds($chosenFlow);
            // A Duel's set the page already reads is taken from there; only one it doesn't — archived — is read again.
            $missing = array_diff($duelSetIds, array_keys($reports));
            $others = $missing === [] ? [] : array_map(fn (GameContentSet $set): ContentSetReport => ContentSetReport::of($set), app(GameDraftQuery::class)->duelSets((int) $game->id, $chosenFlow));

            foreach ($duelSetIds as $id) {
                if (isset($reports[$id]) || isset($others[$id])) {
                    $duelSets[$id] = $reports[$id] ?? $others[$id];
                }
            }
        }
        $readiness = $chosenSet !== null && $chosenFlow !== null
            ? GamePublishReadiness::of($game, $chosenSet, $chosenFlow, $gameIds, app(GameFlowFactsQuery::class)->for(array_values($chosenFlow->steps->map(fn (GameFlowStep $step) => $step->draft())->all()), (int) $game->id), $duelSets)
            : null;
        // What the version would freeze untranslated, or translated from older English: a warning, never a hold.
        $chosenSetModel = $sets->firstWhere('id', $this->publishSetId);
        $translationGaps = $chosenSetModel instanceof GameContentSet && $chosenFlow instanceof GameFlow
            ? app(VersionTranslationCoverageQuery::class)->gaps($game, $chosenSetModel, $chosenFlow)
            : [];
        $latestFromPair = $versions->first(fn (GameVersion $version): bool => (int) $version->content_set_id === $this->publishSetId && (int) $version->flow_id === $this->publishFlowId);
        $changedSince = $latestFromPair === null ? null : app(GameUnpublishedChangesQuery::class)->sinceVersion($game, $latestFromPair, $this->publishSetId, $this->publishFlowId);
        $inTraffic = array_values(array_unique(array_merge(array_keys($shares['anonymous']), array_keys($shares['authenticated']), array_keys($splits))));
        $unplayable = $traffic->unplayableVersionIds(array_values(array_map(intval(...), $versions->modelKeys())));

        return [
            'header' => $this->editorHeader($game, 'versions', ['versions' => $versions->isNotEmpty() ? (string) $versions->count() : null]),
            'sets' => $sets->map(fn (GameContentSet $set): array => [
                'id' => (int) $set->id,
                'name' => $set->name,
                'rounds' => count($reports[(int) $set->id]->rounds),
                'state' => match (true) {
                    $reports[(int) $set->id]->rounds === [] => ['label' => 'Empty', 'tone' => 'neutral'],
                    $reports[(int) $set->id]->isPublishable() => ['label' => 'Ready', 'tone' => 'success'],
                    default => ['label' => ($reports[(int) $set->id]->roundsWithIssues() + count($reports[(int) $set->id]->profileIssues)).' to fix', 'tone' => 'warning'],
                },
            ])->all(),
            'flows' => $flows->map(fn (GameFlow $flow): array => [
                'id' => (int) $flow->id,
                'name' => $flow->name,
                'chain' => $flow->steps->map(fn (GameFlowStep $step): string => $step->type->label())->implode(' → '),
                'valid' => GameFlowValidator::issues(array_values($flow->steps->map(fn (GameFlowStep $step) => $step->draft())->all()), $flow->namedGoal()) === [],
            ])->all(),
            'readiness' => $readiness,
            'freezes' => $chosenSet !== null && $chosenFlow !== null ? $this->freezes($game, $chosenSet, $chosenFlow, $duelSets) : [],
            'translationGaps' => array_map(fn (array $gap): array => [
                ...$gap,
                'missingUrl' => $gap['missing'] > 0 ? TranslationCenterPage::getUrl(['locale' => $gap['locale'], 'game' => $game->id, 'mode' => 'missing']) : null,
                'outdatedUrl' => $gap['outdated'] > 0 ? TranslationCenterPage::getUrl(['locale' => $gap['locale'], 'game' => $game->id, 'mode' => 'outdated']) : null,
            ], $translationGaps),
            'canTranslate' => TranslationCenterPage::canAccess(),
            'changedSince' => $latestFromPair !== null && $changedSince !== null ? ['version' => $latestFromPair->label(), 'named' => $changedSince->named(), 'count' => $changedSince->count(), 'groups' => $changedSince->hasMore() ? $changedSince->groups : []] : null,
            'duplicateOf' => $latestFromPair !== null && $changedSince === null ? $latestFromPair->label() : null,
            'takeOvers' => $versions->filter(fn (GameVersion $version): bool => in_array((int) $version->id, $inTraffic, true))->map(fn (GameVersion $version): array => ['id' => (int) $version->id, 'label' => $version->label()])->values()->all(),
            'versions' => $versions->filter(fn (GameVersion $version): bool => $this->showRetired || $version->isActive())->map(fn (GameVersion $version): array => [
                'id' => (int) $version->id,
                'label' => $version->label(),
                'state' => GameFormat::versionStatus($version, in_array((int) $version->id, $inTraffic, true)),
                'active' => $version->isActive(),
                'inTraffic' => in_array((int) $version->id, $inTraffic, true),
                'unplayable' => in_array((int) $version->id, $unplayable, true),
                'set' => $version->contentSet->name,
                'flow' => $version->flow->name,
                'rounds' => $version->round_count,
                'traffic' => collect(GameAudience::cases())->map(fn (GameAudience $audience): ?string => isset($shares[$audience->value][(int) $version->id]) ? ($audience === GameAudience::Anonymous ? 'Anonymous' : 'Logged in').' '.$shares[$audience->value][(int) $version->id].'%' : null)
                    ->push(isset($splits[(int) $version->id]) ? $splits[(int) $version->id].' '.str('source split')->plural($splits[(int) $version->id]) : null)
                    ->filter()->implode(' · '),
                'published' => $version->published_at->format('d M Y, H:i'),
                'by' => $version->publishedBy->display_name ?? $version->publishedBy->username ?? null,
                'attempts' => (int) $version->attempts_count,
                'previewUrl' => GameResource::getUrl('preview', ['record' => $game, 'source' => (string) $version->id]),
            ])->values()->all(),
            'retiredCount' => $versions->reject(fn (GameVersion $version): bool => $version->isActive())->count(),
            'trafficUrl' => GameResource::getUrl('traffic', ['record' => $game]),
            'nextLabel' => 'V'.($game->last_version_number + 1),
            'tellPlayers' => $this->tellPlayersCard($game),
        ];
    }

    /**
     * "Tell players about a new duel" (docs/architecture/push.md, "Duel
     * pushes"), to those who may manage notifications: the game's running
     * campaign while there is one, else the newest version in traffic when its
     * Duel brings a rival players weren't told about. Null when there is
     * nothing to tell.
     *
     * @return array<string, mixed>|null
     */
    private function tellPlayersCard(Game $game): ?array
    {
        if (! Gate::allows('manage-push-notifications')) {
            return null;
        }

        $running = PushCampaign::query()->where('game_id', $game->id)->running(CarbonImmutable::now())->with('version')->latest('id')->first();
        $told = $running === null ? null : ['version' => $running->version->label(), 'rival' => $running->rival, 'audience' => $running->audience->label(), 'until' => $running->ends_at->format('d M Y, H:i')];
        $candidate = app(TellPlayersAboutDuelAction::class)->candidate((int) $game->id);

        // A newer version's rival is offered while an earlier one is still being told: telling about it ends that campaign.
        if ($candidate === null || PushCampaign::query()->where('version_id', $candidate['version']->id)->exists()
            || ($running !== null && $candidate['version']->number <= $running->version->number)) {
            return $told === null ? null : ['campaign' => $told];
        }

        $message = PushMessage::query()->where('kind', PushKind::NewDuel)->first();
        $fill = ['{game}' => (string) $game->title, '{rival}' => $candidate['rivals'][0]['handle'], '{score}' => ''];
        $label = $candidate['version']->label();

        return [
            'campaign' => null,
            'running' => $told,
            'versionId' => (int) $candidate['version']->id,
            'version' => $label,
            'rivals' => implode(', ', array_column($candidate['rivals'], 'handle')),
            'audiences' => collect(PushAudience::cases())->mapWithKeys(fn (PushAudience $audience): array => [$audience->value => ['label' => $audience->label(), 'help' => $audience->help()]])->all(),
            'preview' => ['title' => strtr((string) $message?->title, $fill), 'body' => strtr((string) $message?->body, $fill)],
            'off' => TellPlayersAboutDuelAction::offReason()
                ?? ($candidate['reaches'] === [] ? 'Give '.$label.' all of an audience’s traffic first: anyone else might be given another version.' : null),
        ];
    }
}
