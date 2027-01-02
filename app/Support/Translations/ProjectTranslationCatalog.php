<?php

namespace App\Support\Translations;

use App\Enums\GameStatus;
use App\Enums\PushKind;
use App\Models\Category;
use App\Models\EngagementBoard;
use App\Models\EngagementChallenge;
use App\Models\EngagementCollection;
use App\Models\EngagementLadderStep;
use App\Models\EngagementMedal;
use App\Models\EngagementQuest;
use App\Models\EngagementTitle;
use App\Models\Game;
use App\Models\GameContentSet;
use App\Models\GameFlow;
use App\Models\GameFlowStep;
use App\Models\GameResultProfile;
use App\Models\GameRound;
use App\Models\GameRoundOption;
use App\Models\ProjectSettings;
use App\Models\PushMessage;
use App\Models\RatingGroup;
use App\Models\RatingOption;
use App\Models\Tag;
use App\Support\Engagement\EngagementOnSite;
use App\Support\Games\Versus\VersusRoundCheck;
use App\Support\Settings\PresetSettingsBuilder;
use App\Support\Settings\ProjectSettingsManager;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * The one list of this project's translatable content, and where each piece
 * of it lives.
 *
 * Listed: the translatable project settings; the content of every built-in
 * static page, whose title is application text (`ui.page_titles`); active
 * categories; active rating groups; active, unarchived options of active
 * groups; every tag — what a visitor can see — and the content of every game
 * that is not archived: its title and description, the rounds, options and
 * results of its unarchived content sets, and the steps of its unarchived
 * flows. A game is listed from its first draft, so it can be translated before
 * it is published; players read a game from its published version, which
 * keeps the translations it was published with. Inactive and archived content
 * is left out until it is shown again; its own editor keeps its translations
 * meanwhile.
 *
 * Everything is read from the database as it is now, static pages included:
 * repository config only names which pages are built in, and stands in for a
 * settings row an installation has not created yet — the bootstrap it would be
 * created from. It is never a fallback for a translation.
 *
 * Languages counts what is missing from these units, and Translation Center
 * edits them, so the two can never disagree about what is translatable. Each
 * unit is written back where it was read from — a `{field}_translations`
 * column, or a language's entry in the static pages — one language at a time,
 * under a lock on its row.
 */
final class ProjectTranslationCatalog
{
    private const REFERENCE = TranslatableField::REFERENCE_LOCALE;

    /**
     * Every translated field of every section with the limits its English
     * field's editor enforces: maximum length in characters, and whether it
     * takes more than one line. A translation is held to the limits of the
     * English it translates; a test keeps them equal.
     *
     * @var array<string, array<string, array{0: int, 1: bool}>>
     */
    public const FIELDS = [
        'project_settings' => [
            'site_name' => [120, false],
            'site_tagline' => [180, false],
            'site_description' => [2000, true],
            'object_singular_name' => [80, false],
            'object_plural_name' => [80, false],
            'upload_cta_label' => [80, false],
            'feed_title' => [120, false],
        ],
        'static_pages' => [
            'content' => [20000, true],
        ],
        'categories' => [
            'name' => [80, false],
        ],
        'rating_groups' => [
            'label' => [120, false],
            'description' => [1000, true],
        ],
        'rating_options' => [
            'label' => [120, false],
            'description' => [1000, true],
        ],
        'tags' => [
            'name' => [80, false],
        ],
        'games' => [
            'title' => [120, false],
            'description' => [240, true],
        ],
        'game_rounds' => [
            'question' => [120, true],
            'description' => [240, true],
            'reveal_message' => [200, true],
        ],
        'game_round_options' => [
            'label' => [60, false],
        ],
        'game_result_profiles' => [
            'name' => [60, false],
            'description' => [240, true],
            'share_text' => [200, true],
        ],
        'game_flow_steps' => [
            'title' => [160, false],
            'body' => [600, true],
            'button_label' => [60, false],
            'secondary_label' => [80, false],
            'field_label' => [60, false],
            'notice' => [300, true],
            'consent_label' => [300, true],
            'challenge_title' => [120, false],
            'challenge_text' => [300, true],
            'challenge_button' => [60, false],
            'ladder_title' => [120, false],
            'win_title' => [80, false],
            'next_button' => [60, false],
            'lose_title' => [80, false],
            'rematch_button' => [60, false],
            'save_title' => [120, false],
            'save_text' => [300, true],
            'gate_title' => [120, false],
            'gate_text' => [300, true],
            'gate_skip' => [60, false],
            'champion_title' => [120, false],
            'champion_text' => [300, true],
            'locked_title' => [160, false],
            'locked_prompt' => [160, false],
            'locked_more' => [60, false],
        ],
        'push_messages' => [
            'title' => [60, false],
            'body' => [160, true],
        ],
        'engagement_medals' => [
            'name' => [40, false],
            'description' => [160, true],
        ],
        'engagement_levels' => [
            'name' => [40, false],
        ],
        'engagement_collections' => [
            'name' => [40, false],
        ],
        'engagement_quests' => [
            'name' => [60, false],
        ],
        'engagement_challenges' => [
            'name' => [80, false],
            'description' => [300, true],
            'prize' => [120, false],
            'rules' => [2000, true],
        ],
        'engagement_boards' => [
            'name' => [60, false],
        ],
        'engagement_titles' => [
            'name' => [24, false],
        ],
    ];

    /** Where a visitor meets each project setting, for whoever translates it. */
    private const SETTING_USAGE = [
        'site_name' => 'The project’s name: in the site header, the browser tab, shared links and the static pages.',
        'site_tagline' => 'The project’s tagline: one short line saying what the site is about.',
        'site_description' => 'A plain description of the project, a sentence or two long.',
        'object_singular_name' => 'What one item on the site is called, as in “1 post”.',
        'object_plural_name' => 'What several items on the site are called, as in “12 posts”.',
        'upload_cta_label' => 'The upload button in the site header, and the title of the upload dialog.',
        'feed_title' => 'The heading above the main feed of the newest items.',
    ];

    /** What every piece of a game's content adds for whoever translates it. */
    private const GAME_PUBLISHING = ' Players see a translation once a version of the game is published after it.';

    public function __construct(private readonly ProjectSettingsManager $settings) {}

    /**
     * Every unit, section by section in the sections' own order, from one read
     * per section: the settings row once, then one query for categories, one
     * for rating groups, one for options with their groups, one for tags, and
     * one for each kind of game content with the set or flow and the game it
     * belongs to, one for the pushes' texts and one for the medals. A game's
     * content is in the order its editor shows it: game by game, set by set,
     * round by round; the pushes' in the order of their priority; the medals as
     * they were made.
     *
     * @return list<ProjectTranslationUnit>
     */
    public function units(): array
    {
        $row = ProjectSettings::query()->find(1);

        return [
            ...$this->settingsUnits($row),
            ...$this->categories()->orderBy('id')->get()->flatMap(fn (Category $category): array => $this->categoryUnits($category))->all(),
            ...$this->ratingGroups()->orderBy('id')->get()->flatMap(fn (RatingGroup $group): array => $this->ratingGroupUnits($group))->all(),
            ...$this->ratingOptions()->orderBy('id')->get()->flatMap(fn (RatingOption $option): array => $this->ratingOptionUnits($option))->all(),
            ...$this->tags()->orderBy('id')->get()->flatMap(fn (Tag $tag): array => $this->tagUnits($tag))->all(),
            ...$this->games()->orderBy('id')->get()->flatMap(fn (Game $game): array => $this->gameUnits($game))->all(),
            ...$this->gameRounds()->get()
                ->sortBy(fn (GameRound $round): array => [(int) $round->contentSet->game_id, (int) $round->contentSet->position, (int) $round->content_set_id, (int) $round->position, (int) $round->id])
                ->flatMap(fn (GameRound $round): array => $this->gameRoundUnits($round))->all(),
            ...$this->gameRoundOptions()->get()
                ->sortBy(fn (GameRoundOption $option): array => [(int) $option->round->contentSet->game_id, (int) $option->round->contentSet->position, (int) $option->round->content_set_id, (int) $option->round->position, (int) $option->round_id, (int) $option->position])
                ->flatMap(fn (GameRoundOption $option): array => $this->gameRoundOptionUnits($option))->all(),
            ...$this->gameResultProfiles()->get()
                ->sortBy(fn (GameResultProfile $profile): array => [(int) $profile->contentSet->game_id, (int) $profile->contentSet->position, (int) $profile->content_set_id, (int) $profile->position, (int) $profile->id])
                ->flatMap(fn (GameResultProfile $profile): array => $this->gameResultProfileUnits($profile))->all(),
            ...$this->gameFlowSteps()->get()
                ->sortBy(fn (GameFlowStep $step): array => [(int) $step->flow->game_id, (int) $step->flow->position, (int) $step->flow_id, (int) $step->position, (int) $step->id])
                ->flatMap(fn (GameFlowStep $step): array => $this->gameFlowStepUnits($step))->all(),
            ...$this->pushMessages()->get()
                ->sortBy(fn (PushMessage $message): int => (int) array_search($message->kind, PushKind::messages(), true))
                ->flatMap(fn (PushMessage $message): array => $this->pushMessageUnits($message))->all(),
            ...$this->medals()->orderBy('id')->get()->flatMap(fn (EngagementMedal $medal): array => $this->medalUnits($medal))->all(),
            ...$this->levels()->orderBy('position')->get()->flatMap(fn (EngagementLadderStep $step): array => $this->levelUnits($step))->all(),
            ...$this->collections()->orderBy('position')->orderBy('id')->get()->flatMap(fn (EngagementCollection $collection): array => $this->collectionUnits($collection))->all(),
            ...$this->quests()->orderBy('position')->orderBy('id')->get()->flatMap(fn (EngagementQuest $quest): array => $this->questUnits($quest))->all(),
            ...$this->challenges()->orderBy('id')->get()->flatMap(fn (EngagementChallenge $challenge): array => $this->challengeUnits($challenge))->all(),
            ...$this->boards()->orderBy('position')->orderBy('id')->get()->flatMap(fn (EngagementBoard $board): array => $this->boardUnits($board))->all(),
            ...$this->titles()->orderBy('position')->orderBy('id')->get()->flatMap(fn (EngagementTitle $title): array => $this->titleUnits($title))->all(),
        ];
    }

    /**
     * The units a version published from this content set and flow would
     * freeze (VersionSnapshotBuilder): the game's title and description, the
     * set's rounds, options and results, and the texts of the flow's steps —
     * as they are now, in the order the catalog lists them, from one query per
     * kind of content. None for a set or flow the catalog does not list, such
     * as an archived one.
     *
     * @return list<ProjectTranslationUnit>
     */
    public function unitsOfVersion(Game $game, GameContentSet $set, GameFlow $flow): array
    {
        return [
            ...$this->games()->whereKey($game->id)->get()->flatMap(fn (Game $listed): array => $this->gameUnits($listed))->all(),
            ...$this->gameRounds()->where('content_set_id', $set->id)->orderBy('position')->orderBy('id')->get()
                ->flatMap(fn (GameRound $round): array => $this->gameRoundUnits($round))->all(),
            ...$this->gameRoundOptions()->whereHas('round', fn (Builder $round) => $round->where('content_set_id', $set->id))->get()
                ->sortBy(fn (GameRoundOption $option): array => [(int) $option->round->position, (int) $option->round_id, (int) $option->position])
                ->flatMap(fn (GameRoundOption $option): array => $this->gameRoundOptionUnits($option))->all(),
            ...$this->gameResultProfiles()->where('content_set_id', $set->id)->orderBy('position')->orderBy('id')->get()
                ->flatMap(fn (GameResultProfile $profile): array => $this->gameResultProfileUnits($profile))->all(),
            ...$this->gameFlowSteps()->where('flow_id', $flow->id)->orderBy('position')->orderBy('id')->get()
                ->flatMap(fn (GameFlowStep $step): array => $this->gameFlowStepUnits($step))->all(),
        ];
    }

    /**
     * One unit, read on its own — only the row it lives in — or null when the
     * id names nothing the catalog lists now: a malformed id, a deleted
     * record, content no visitor sees any more.
     */
    public function find(mixed $id): ?ProjectTranslationUnit
    {
        $address = $this->address($id);

        if ($address === null) {
            return null;
        }

        $row = match ($address['section']) {
            ProjectContentSection::ProjectSettings, ProjectContentSection::StaticPages => ProjectSettings::query()->find(1),
            default => $this->records($address['section'])->find($address['record']),
        };

        return $this->unitIn($address['section'], $row, (string) $id);
    }

    /**
     * Several units, read together and as they are now: by id, for the ids
     * that name something the catalog lists; any other id is simply absent.
     * The same units find() returns one at a time, from at most one read of
     * the settings row and one query per model section, however many ids.
     *
     * @param  array<mixed>  $ids
     * @return array<string, ProjectTranslationUnit>
     */
    public function findMany(array $ids): array
    {
        $addresses = [];

        foreach ($ids as $id) {
            $address = $this->address($id);

            if ($address !== null) {
                $addresses[(string) $id] = $address;
            }
        }

        $settingsRow = null;
        $records = [];
        $recordIds = [];

        foreach ($addresses as $address) {
            if (! in_array($address['section'], [ProjectContentSection::ProjectSettings, ProjectContentSection::StaticPages], true)) {
                $recordIds[$address['section']->value][] = $address['record'];
            }
        }

        if (array_filter($addresses, fn (array $address): bool => $address['record'] === null) !== []) {
            $settingsRow = ProjectSettings::query()->find(1);
        }

        foreach ($recordIds as $section => $ids) {
            $records[$section] = $this->records(ProjectContentSection::from($section))
                ->whereIn('id', array_values(array_unique($ids)))
                ->get()
                ->keyBy('id')
                ->all();
        }

        $units = [];

        foreach ($addresses as $id => $address) {
            $row = $address['record'] === null ? $settingsRow : ($records[$address['section']->value][$address['record']] ?? null);
            $unit = $this->unitIn($address['section'], $row, $id);

            if ($unit !== null) {
                $units[$id] = $unit;
            }
        }

        return $units;
    }

    /**
     * Writes one language's text of one unit where the unit lives, touching
     * that language's entry and nothing else: the row is locked and read
     * again, so a translation saved meanwhile — in another language, or the
     * English an editor saved — is kept. Blank text removes
     * the language's entry, so the language is missing again; a translation
     * map left empty is stored as null.
     *
     * $accept sees the unit as the locked row holds it, before anything is
     * written, and throws to refuse the write.
     *
     * MUST be called inside the caller's transaction: the lock is held until
     * it ends.
     *
     * @param  Closure(ProjectTranslationUnit): void  $accept
     * @return ProjectTranslationUnit|null the unit as it is stored now, or null when the id names nothing the catalog lists now
     */
    public function write(mixed $id, string $locale, string $text, Closure $accept): ?ProjectTranslationUnit
    {
        if ($locale === self::REFERENCE) {
            throw new InvalidArgumentException('The reference text is written by the content’s own editor, not as a translation.');
        }

        $address = $this->address($id);

        if ($address === null) {
            return null;
        }

        $section = $address['section'];
        $row = match ($section) {
            ProjectContentSection::ProjectSettings, ProjectContentSection::StaticPages => $this->settings->lockedRow(),
            default => $this->records($section)->lockForUpdate()->find($address['record']),
        };
        $unit = $this->unitIn($section, $row, (string) $id);

        if ($row === null || $unit === null) {
            return null;
        }

        $accept($unit);

        if ($section === ProjectContentSection::StaticPages) {
            $row->setAttribute('static_pages', $this->withPageText($row->getAttribute('static_pages'), (string) $address['page'], $address['field'], $locale, $text));
        } elseif ($row instanceof GameFlowStep) {
            // A step's text is a column or a key of its own (a Duel's), its translations kept beside it either way.
            $row->setTextTranslations($address['field'], $this->withText($row->textTranslations($address['field']), $locale, $text));
        } else {
            $column = "{$address['field']}_translations";
            $row->setAttribute($column, $this->withText($row->getAttribute($column), $locale, $text));
        }

        // A push's language the project has written — saved or removed — is the project's: the deploy's backfill never
        // lends it again (docs/architecture/push.md, "Texts").
        if ($row instanceof PushMessage) {
            $row->setAttribute('lent_locales', array_values(array_unique([...($row->lent_locales ?? []), "{$address['field']}:{$locale}"])));
        }

        $row->save();

        return $unit->withTranslation($locale, $text);
    }

    /**
     * What an id names, or null for anything that is not one: a section the
     * catalog has, a field of that section, and the record or page — a
     * positive id written the way the catalog writes it, a built-in page.
     *
     * @return array{section: ProjectContentSection, record: ?int, page: ?string, field: string}|null
     */
    private function address(mixed $id): ?array
    {
        if (! is_string($id)) {
            return null;
        }

        $parts = explode(':', $id);
        $section = ProjectContentSection::tryFrom($parts[0]);
        $field = (string) end($parts);

        if ($section === null || ! array_key_exists($field, self::FIELDS[$section->value])) {
            return null;
        }

        return match ($section) {
            ProjectContentSection::ProjectSettings => count($parts) === 2
                ? ['section' => $section, 'record' => null, 'page' => null, 'field' => $field]
                : null,
            ProjectContentSection::StaticPages => count($parts) === 3 && in_array($parts[1], $this->pages(), true)
                ? ['section' => $section, 'record' => null, 'page' => $parts[1], 'field' => $field]
                : null,
            default => count($parts) === 3 && preg_match('/^[1-9][0-9]{0,17}$/', $parts[1]) === 1
                ? ['section' => $section, 'record' => (int) $parts[1], 'page' => null, 'field' => $field]
                : null,
        };
    }

    /**
     * Every unit of one section, as units() lists them, from one read: the
     * settings row for project settings and static pages, one query for any
     * other section.
     *
     * @return list<ProjectTranslationUnit>
     */
    public function unitsIn(ProjectContentSection $section): array
    {
        if (in_array($section, [ProjectContentSection::ProjectSettings, ProjectContentSection::StaticPages], true)) {
            return array_values(array_filter($this->settingsUnits(ProjectSettings::query()->find(1)), fn (ProjectTranslationUnit $unit): bool => $unit->section === $section));
        }

        // The collections in their order, as units() lists them.
        if ($section === ProjectContentSection::EngagementCollections) {
            return array_values($this->collections()->orderBy('position')->orderBy('id')->get()->flatMap(fn (EngagementCollection $collection): array => $this->collectionUnits($collection))->all());
        }

        // The titles in their order, as units() lists them.
        if ($section === ProjectContentSection::EngagementTitles) {
            return array_values($this->titles()->orderBy('position')->orderBy('id')->get()->flatMap(fn (EngagementTitle $title): array => $this->titleUnits($title))->all());
        }

        // The leaderboards in their order, as units() lists them.
        if ($section === ProjectContentSection::EngagementBoards) {
            return array_values($this->boards()->orderBy('position')->orderBy('id')->get()->flatMap(fn (EngagementBoard $board): array => $this->boardUnits($board))->all());
        }

        // The challenges in their order, as units() lists them.
        if ($section === ProjectContentSection::EngagementChallenges) {
            return array_values($this->challenges()->orderBy('id')->get()->flatMap(fn (EngagementChallenge $challenge): array => $this->challengeUnits($challenge))->all());
        }

        // The quests in their order, as units() lists them.
        if ($section === ProjectContentSection::EngagementQuests) {
            return array_values($this->quests()->orderBy('position')->orderBy('id')->get()->flatMap(fn (EngagementQuest $quest): array => $this->questUnits($quest))->all());
        }

        // The site's levels in their order, as units() lists them.
        if ($section === ProjectContentSection::EngagementLevels) {
            return array_values($this->levels()->orderBy('position')->get()->flatMap(fn (EngagementLadderStep $step): array => $this->levelUnits($step))->all());
        }

        // The pushes' texts in the order of their priority, as units() lists them.
        if ($section === ProjectContentSection::PushMessages) {
            return array_values($this->pushMessages()->get()
                ->sortBy(fn (PushMessage $message): int => (int) array_search($message->kind, PushKind::messages(), true))
                ->flatMap(fn (PushMessage $message): array => $this->pushMessageUnits($message))->all());
        }

        return array_values($this->records($section)->orderBy('id')->get()->flatMap(fn (Model $row): array => $this->rowUnits($section, $row))->all());
    }

    /** The unit with this id among the units of one row, or null. */
    private function unitIn(ProjectContentSection $section, ?Model $row, string $id): ?ProjectTranslationUnit
    {
        foreach ($this->rowUnits($section, $row) as $unit) {
            if ($unit->id === $id) {
                return $unit;
            }
        }

        return null;
    }

    /**
     * The units of one row of a section.
     *
     * @return list<ProjectTranslationUnit>
     */
    private function rowUnits(ProjectContentSection $section, ?Model $row): array
    {
        return match (true) {
            $section === ProjectContentSection::ProjectSettings => $this->projectSettingUnits($this->settingsAttributes($row)),
            $section === ProjectContentSection::StaticPages => $this->staticPageUnits($row instanceof ProjectSettings ? $row->static_pages : $this->settings->defaults()['static_pages']),
            $row instanceof Category => $this->categoryUnits($row),
            $row instanceof RatingGroup => $this->ratingGroupUnits($row),
            $row instanceof RatingOption => $this->ratingOptionUnits($row),
            $row instanceof Tag => $this->tagUnits($row),
            $row instanceof Game => $this->gameUnits($row),
            $row instanceof GameRound => $this->gameRoundUnits($row),
            $row instanceof GameRoundOption => $this->gameRoundOptionUnits($row),
            $row instanceof GameResultProfile => $this->gameResultProfileUnits($row),
            $row instanceof GameFlowStep => $this->gameFlowStepUnits($row),
            $row instanceof PushMessage => $this->pushMessageUnits($row),
            $row instanceof EngagementMedal => $this->medalUnits($row),
            $row instanceof EngagementLadderStep => $this->levelUnits($row),
            $row instanceof EngagementCollection => $this->collectionUnits($row),
            $row instanceof EngagementQuest => $this->questUnits($row),
            $row instanceof EngagementChallenge => $this->challengeUnits($row),
            $row instanceof EngagementBoard => $this->boardUnits($row),
            $row instanceof EngagementTitle => $this->titleUnits($row),
            default => [],
        };
    }

    /**
     * The records of a model section that the catalog lists.
     *
     * @return Builder<Category>|Builder<RatingGroup>|Builder<RatingOption>|Builder<Tag>|Builder<Game>|Builder<GameRound>|Builder<GameRoundOption>|Builder<GameResultProfile>|Builder<GameFlowStep>|Builder<PushMessage>|Builder<EngagementMedal>|Builder<EngagementLadderStep>|Builder<EngagementCollection>|Builder<EngagementQuest>|Builder<EngagementChallenge>|Builder<EngagementBoard>|Builder<EngagementTitle>
     */
    private function records(ProjectContentSection $section): Builder
    {
        return match ($section) {
            ProjectContentSection::Categories => $this->categories(),
            ProjectContentSection::RatingGroups => $this->ratingGroups(),
            ProjectContentSection::RatingOptions => $this->ratingOptions(),
            ProjectContentSection::Tags => $this->tags(),
            ProjectContentSection::Games => $this->games(),
            ProjectContentSection::GameRounds => $this->gameRounds(),
            ProjectContentSection::GameRoundOptions => $this->gameRoundOptions(),
            ProjectContentSection::GameResultProfiles => $this->gameResultProfiles(),
            ProjectContentSection::GameFlowSteps => $this->gameFlowSteps(),
            ProjectContentSection::PushMessages => $this->pushMessages(),
            ProjectContentSection::EngagementMedals => $this->medals(),
            ProjectContentSection::EngagementLevels => $this->levels(),
            ProjectContentSection::EngagementCollections => $this->collections(),
            ProjectContentSection::EngagementQuests => $this->quests(),
            ProjectContentSection::EngagementChallenges => $this->challenges(),
            ProjectContentSection::EngagementBoards => $this->boards(),
            ProjectContentSection::EngagementTitles => $this->titles(),
            default => throw new InvalidArgumentException("[{$section->value}] is not stored on records of its own."),
        };
    }

    /** @return Builder<Category> */
    private function categories(): Builder
    {
        return Category::query()->active();
    }

    /** @return Builder<RatingGroup> */
    private function ratingGroups(): Builder
    {
        return RatingGroup::query()->active();
    }

    /** @return Builder<RatingOption> */
    private function ratingOptions(): Builder
    {
        // A regional scale's options while visitors see it, the question's own ever; neither where the words read
        // the same in every language (docs/rating/configurable-voting.md, "Regional scales").
        return RatingOption::query()
            ->active()
            ->whereNull('archived_at')
            ->whereHas('group', fn (Builder $group) => $group->where('is_active', true))
            ->where(fn (Builder $options) => $options
                ->where(fn (Builder $own) => $own
                    ->whereNull('rating_scale_id')
                    ->whereHas('group', fn (Builder $group) => $group->where('same_in_every_language', false)))
                ->orWhereHas('scale', fn (Builder $scale) => $scale->where('is_active', true)->where('same_in_every_language', false)))
            ->with(['group', 'scale']);
    }

    /** @return Builder<PushMessage> the texts of every kind of push a person can be sent */
    private function pushMessages(): Builder
    {
        return PushMessage::query()->whereIn('kind', array_map(fn (PushKind $kind): string => $kind->value, PushKind::messages()));
    }

    /**
     * The medals members can see: switched on, or archived and still on the profiles of those who have one. A draft
     * is seen by nobody, and is listed once it is switched on; one archived without ever being given, never.
     *
     * @return Builder<EngagementMedal>
     */
    private function medals(): Builder
    {
        return EngagementMedal::query()->where(fn (Builder $query) => $query
            ->where('status', EngagementMedal::ACTIVE)
            ->orWhere(fn (Builder $archived) => $archived->where('status', EngagementMedal::ARCHIVED)->whereHas('awards', fn (Builder $awards) => $awards->whereNull('revoked_at'))));
    }

    /**
     * The site's levels, while members see them: Engagement on the site (EngagementOnSite). Off, nobody sees a level's
     * name, and no language misses one.
     *
     * @return Builder<EngagementLadderStep>
     */
    private function levels(): Builder
    {
        return EngagementLadderStep::query()
            ->ofTheSite()
            ->when(! app(EngagementOnSite::class)->isOn(), fn (Builder $query) => $query->whereIn('id', []));
    }

    /** @return Builder<Tag> */
    private function tags(): Builder
    {
        return Tag::query();
    }

    /** @return Builder<Game> */
    private function games(): Builder
    {
        return Game::query()->where('status', '!=', GameStatus::Archived->value);
    }

    /** @return Builder<GameRound> */
    private function gameRounds(): Builder
    {
        return GameRound::query()
            ->whereHas('contentSet', fn (Builder $set) => $this->listedGameContent($set))
            ->with('contentSet.game');
    }

    /** @return Builder<GameRoundOption> */
    private function gameRoundOptions(): Builder
    {
        return GameRoundOption::query()
            ->whereHas('round.contentSet', fn (Builder $set) => $this->listedGameContent($set))
            ->with('round.contentSet.game');
    }

    /** @return Builder<GameResultProfile> */
    private function gameResultProfiles(): Builder
    {
        return GameResultProfile::query()
            ->whereHas('contentSet', fn (Builder $set) => $this->listedGameContent($set))
            ->with('contentSet.game');
    }

    /** @return Builder<GameFlowStep> */
    private function gameFlowSteps(): Builder
    {
        return GameFlowStep::query()
            ->whereHas('flow', fn (Builder $flow) => $this->listedGameContent($flow))
            ->with('flow.game');
    }

    /**
     * A content set or flow the catalog lists: one not archived, of a game
     * that is not archived either.
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    private function listedGameContent(Builder $query): Builder
    {
        return $query->whereNull('archived_at')
            ->whereHas('game', fn (Builder $game) => $game->where('status', '!=', GameStatus::Archived->value));
    }

    /**
     * The settings row's translatable settings and its static pages; without
     * a row, the bootstrap it would be created from.
     *
     * @return list<ProjectTranslationUnit>
     */
    private function settingsUnits(?ProjectSettings $row): array
    {
        return [
            ...$this->projectSettingUnits($this->settingsAttributes($row)),
            ...$this->staticPageUnits($row !== null ? $row->static_pages : $this->settings->defaults()['static_pages']),
        ];
    }

    /** @return array<string, mixed> */
    private function settingsAttributes(?Model $row): array
    {
        return $row instanceof ProjectSettings ? $row->toArray() : $this->settings->defaults();
    }

    /**
     * @param  array<string, mixed>  $settings
     * @return list<ProjectTranslationUnit>
     */
    private function projectSettingUnits(array $settings): array
    {
        return array_map(fn (string $field): ProjectTranslationUnit => $this->unit(
            ProjectContentSection::ProjectSettings,
            "project_settings:{$field}",
            null,
            null,
            $field,
            Str::headline($field),
            $field,
            $settings[$field] ?? null,
            $settings["{$field}_translations"] ?? null,
            self::SETTING_USAGE[$field],
        ), PresetSettingsBuilder::TRANSLATABLE);
    }

    /**
     * The built-in pages as the project stores them. Which pages there are is
     * the application's (config keys), and so is their title (`ui.page_titles`),
     * translated with the release; what they say is the database's.
     *
     * @return list<ProjectTranslationUnit>
     */
    private function staticPageUnits(mixed $stored): array
    {
        $stored = is_array($stored) ? $stored : [];
        $units = [];

        foreach ($this->pages() as $page) {
            $localized = is_array($stored[$page] ?? null) ? $stored[$page] : [];
            $name = Str::headline($page);

            foreach (array_keys(self::FIELDS['static_pages']) as $field) {
                $units[] = $this->unit(
                    ProjectContentSection::StaticPages,
                    "static_pages:{$page}:{$field}",
                    null,
                    null,
                    $page,
                    $name,
                    $field,
                    is_array($localized[self::REFERENCE] ?? null) ? ($localized[self::REFERENCE][$field] ?? null) : null,
                    array_map(fn (mixed $texts): mixed => is_array($texts) ? ($texts[$field] ?? null) : null, $localized),
                    "The text of the {$name} page.",
                );
            }
        }

        return $units;
    }

    /** @return list<ProjectTranslationUnit> */
    private function categoryUnits(Category $category): array
    {
        return [
            $this->unit(ProjectContentSection::Categories, "categories:{$category->id}:name", $category->id, null, (string) $category->slug, (string) $category->name, 'name', $category->name, $category->name_translations, 'The category’s name on posts and in the upload form.'),
        ];
    }

    /** @return list<ProjectTranslationUnit> */
    private function ratingGroupUnits(RatingGroup $group): array
    {
        return [
            $this->unit(ProjectContentSection::RatingGroups, "rating_groups:{$group->id}:label", $group->id, null, (string) $group->key, (string) $group->label, 'label', $group->label, $group->label_translations, 'The title of the rating group above its options on a post, and in the upload form.'),
            $this->unit(ProjectContentSection::RatingGroups, "rating_groups:{$group->id}:description", $group->id, null, (string) $group->key, (string) $group->label, 'description', $group->description, $group->description_translations, 'Stored with the rating group: what it asks voters about.'),
        ];
    }

    /** @return list<ProjectTranslationUnit> */
    private function ratingOptionUnits(RatingOption $option): array
    {
        $key = "{$option->group->key}.{$option->key}";
        $scale = $option->isRegional() ? $option->scale : null;
        $label = $scale === null ? "{$option->group->label} → {$option->label}" : "{$option->group->label} → {$scale->name} → {$option->label}";
        $usage = $scale === null
            ? "A vote button in the {$option->group->label} rating group on a post."
            : "A vote button in the {$scale->name} scale of the {$option->group->label} rating group on a post, shown to visitors from the scale's countries.";

        return [
            $this->unit(ProjectContentSection::RatingOptions, "rating_options:{$option->id}:label", $option->id, $option->rating_group_id, $key, $label, 'label', $option->label, $option->label_translations, $usage),
            $this->unit(ProjectContentSection::RatingOptions, "rating_options:{$option->id}:description", $option->id, $option->rating_group_id, $key, $label, 'description', $option->description, $option->description_translations, 'Stored with the rating option: what a vote for it means.'),
        ];
    }

    /** @return list<ProjectTranslationUnit> */
    private function tagUnits(Tag $tag): array
    {
        return [
            $this->unit(ProjectContentSection::Tags, "tags:{$tag->id}:name", $tag->id, null, (string) $tag->slug, (string) $tag->name, 'name', $tag->name, $tag->name_translations, 'The tag’s name on posts and in the feed’s tag tabs.'),
        ];
    }

    /**
     * The medal collections a profile groups medals by, while members see them: Engagement on the site.
     *
     * @return Builder<EngagementCollection>
     */
    private function collections(): Builder
    {
        return EngagementCollection::query()->when(! app(EngagementOnSite::class)->isOn(), fn (Builder $query) => $query->whereIn('id', []));
    }

    /**
     * The challenges members can be shown — out of draft — while they see Engagement (EngagementOnSite): a draft is
     * shown to nobody, and no language misses its texts.
     *
     * @return Builder<EngagementChallenge>
     */
    private function challenges(): Builder
    {
        return EngagementChallenge::query()->where('status', '!=', EngagementChallenge::DRAFT)->when(! app(EngagementOnSite::class)->isOn(), fn (Builder $query) => $query->whereIn('id', []));
    }

    /**
     * The quests members are offered — switched on — while they see Engagement (EngagementOnSite). A draft or an
     * archived quest is offered to nobody, and no language misses its name.
     *
     * @return Builder<EngagementQuest>
     */
    private function quests(): Builder
    {
        return EngagementQuest::query()->active()->when(! app(EngagementOnSite::class)->isOn(), fn (Builder $query) => $query->whereIn('id', []));
    }

    /**
     * The leaderboards members see — switched on — while they see Engagement (EngagementOnSite).
     *
     * @return Builder<EngagementBoard>
     */
    private function boards(): Builder
    {
        return EngagementBoard::query()->active()->when(! app(EngagementOnSite::class)->isOn(), fn (Builder $query) => $query->whereIn('id', []));
    }

    /**
     * The titles members can hold — switched on — while they see Engagement (EngagementOnSite).
     *
     * @return Builder<EngagementTitle>
     */
    private function titles(): Builder
    {
        return EngagementTitle::query()->active()->when(! app(EngagementOnSite::class)->isOn(), fn (Builder $query) => $query->whereIn('id', []));
    }

    /** @return list<ProjectTranslationUnit> */
    private function titleUnits(EngagementTitle $title): array
    {
        return [
            $this->unit(ProjectContentSection::EngagementTitles, "engagement_titles:{$title->id}:name", $title->id, null, $title->key, $title->name, 'name', $title->name, $title->name_translations, 'A title a member shows by their nickname — in comments, on their profile and on leaderboards. Very short: it sits beside a name. One form for everyone, whoever holds it.'),
        ];
    }

    /** @return list<ProjectTranslationUnit> */
    private function boardUnits(EngagementBoard $board): array
    {
        return [
            $this->unit(ProjectContentSection::EngagementBoards, "engagement_boards:{$board->id}:name", $board->id, null, $board->key, $board->name, 'name', $board->name, $board->name_translations, 'The name of a leaderboard: over its standings, in the list of leaderboards, and in the notice that someone passed a member on it.'),
        ];
    }

    /** @return list<ProjectTranslationUnit> its name, and the description, prize and rules it has */
    private function challengeUnits(EngagementChallenge $challenge): array
    {
        $unit = fn (string $field, ?string $text, ?array $translations, string $usage): ProjectTranslationUnit => $this->unit(ProjectContentSection::EngagementChallenges, "engagement_challenges:{$challenge->id}:{$field}", $challenge->id, null, $challenge->key, $challenge->name, $field, $text, $translations, $usage);

        return array_values(array_filter([
            $unit('name', $challenge->name, $challenge->name_translations, 'The name of a challenge, on its card and its page. Short: a heading of a few words.'),
            filled($challenge->description) ? $unit('description', $challenge->description, $challenge->description_translations, 'A line or two under a challenge’s name: what it is about.') : null,
            filled($challenge->prize) && $challenge->prizes > 0 ? $unit('prize', $challenge->prize, $challenge->prize_translations, 'The prize the first members who do a challenge get, as they read it: a gift card and its value. Keep the amount and the currency as they are.') : null,
            filled($challenge->rules) ? $unit('rules', $challenge->rules, $challenge->rules_translations, 'The rules members accept as they join a challenge, saying they are 18 or older: who may take part, the dates, one prize a person, how prizes are checked. Keep every condition, date and amount exactly.') : null,
        ]));
    }

    /** @return list<ProjectTranslationUnit> */
    private function questUnits(EngagementQuest $quest): array
    {
        return [
            $this->unit(ProjectContentSection::EngagementQuests, "engagement_quests:{$quest->id}:name", $quest->id, null, $quest->key, $quest->name, 'name', $quest->name, $quest->name_translations, 'The name of a quest, over its tasks on a member’s journey. Short: a heading of a few words.'),
        ];
    }

    /** @return list<ProjectTranslationUnit> */
    private function collectionUnits(EngagementCollection $collection): array
    {
        return [
            $this->unit(ProjectContentSection::EngagementCollections, "engagement_collections:{$collection->id}:name", $collection->id, null, $collection->key, $collection->name, 'name', $collection->name, $collection->name_translations, 'The name of a collection of medals: a heading over its medals on a member’s profile.'),
        ];
    }

    /** @return list<ProjectTranslationUnit> */
    private function levelUnits(EngagementLadderStep $step): array
    {
        return [
            $this->unit(ProjectContentSection::EngagementLevels, "engagement_levels:{$step->id}:name", $step->id, null, 'level-'.$step->position, "Level {$step->position}", 'name', $step->name, $step->name_translations, "The name of site level {$step->position}: by a member’s level on their journey, and in the moment they reach it. Short: it sits beside the level’s number."),
        ];
    }

    /** @return list<ProjectTranslationUnit> */
    private function medalUnits(EngagementMedal $medal): array
    {
        $tiers = $medal->type === EngagementMedal::TIERS ? ' {count} is the tier’s threshold, filled in for each tier: keep it in every form. Where the words change with the number, give each form the language’s plural rules have, in their order, separated by |, each with {count} — never a number in words, as a form stands for many numbers: “Cast {count} vote|Cast {count} votes”. A language whose words do not change gives one form.' : '';

        return [
            $this->unit(ProjectContentSection::EngagementMedals, "engagement_medals:{$medal->id}:name", $medal->id, null, $medal->key, $medal->name, 'name', $medal->name, $medal->name_translations, 'The medal’s name on a member’s profile, in the notification that they earned it, and next to their nickname. Short: it sits beside a name.'),
            $this->unit(ProjectContentSection::EngagementMedals, "engagement_medals:{$medal->id}:description", $medal->id, null, $medal->key, $medal->name, 'description', $medal->description, $medal->description_translations, 'What it takes to earn the medal, under its name on its page and in the showcase.'.$tiers, pluralForms: $medal->type === EngagementMedal::TIERS),
        ];
    }

    /** @return list<ProjectTranslationUnit> */
    private function pushMessageUnits(PushMessage $message): array
    {
        $kind = $message->kind->label();
        $fill = $message->kind === PushKind::Overtaken
            ? ' Words in braces are filled when it is sent: {rival} the member who passed them, {board} the leaderboard’s name, {place} their place on it now.'
            : ' Words in braces are filled when it is sent: {game} the game’s title, {rival} the rival’s name, {score} the last fight’s score.';

        return [
            $this->unit(ProjectContentSection::PushMessages, "push_messages:{$message->id}:title", $message->id, null, $message->kind->value, $kind, 'title', $message->title, $message->title_translations, "The title of the “{$kind}” push, in bold on the lock screen and in the notification shade. Short: phones cut it.".$fill),
            $this->unit(ProjectContentSection::PushMessages, "push_messages:{$message->id}:body", $message->id, null, $message->kind->value, $kind, 'body', $message->body, $message->body_translations, "The line under the title of the “{$kind}” push.".$fill),
        ];
    }

    /** @return list<ProjectTranslationUnit> */
    private function gameUnits(Game $game): array
    {
        return [
            $this->unit(ProjectContentSection::Games, "games:{$game->id}:title", $game->id, null, (string) $game->slug, (string) $game->title, 'title', $game->title, $game->title_translations, 'The game’s title: on its first screen, in the browser tab and on a shared result.'.self::GAME_PUBLISHING),
            $this->unit(ProjectContentSection::Games, "games:{$game->id}:description", $game->id, null, (string) $game->slug, (string) $game->title, 'description', $game->description, $game->description_translations, 'One or two lines under the game’s title on its first screen and in shared links.'.self::GAME_PUBLISHING),
        ];
    }

    /** @return list<ProjectTranslationUnit> */
    private function gameRoundUnits(GameRound $round): array
    {
        $set = $round->contentSet;
        $game = $set->game;
        $key = "{$game->slug}.set-{$set->id}.round-".($round->position + 1);
        $label = "{$game->title} → {$set->name} → {$round->internal_name}";
        $location = ['set' => (int) $set->id, 'round' => (int) $round->position];

        return [
            $this->unit(ProjectContentSection::GameRounds, "game_rounds:{$round->id}:question", $round->id, $game->id, $key, $label, 'question', $round->question, $round->question_translations, 'The question above a round’s two pictures.'.self::GAME_PUBLISHING, $location),
            $this->unit(ProjectContentSection::GameRounds, "game_rounds:{$round->id}:description", $round->id, $game->id, $key, $label, 'description', $round->description, $round->description_translations, 'A line under the round’s question.'.self::GAME_PUBLISHING, $location),
            $this->unit(ProjectContentSection::GameRounds, "game_rounds:{$round->id}:reveal_message", $round->id, $game->id, $key, $label, 'reveal_message', $round->reveal_message, $round->reveal_message_translations, 'Shown once the player has picked, as the round’s answer is revealed.'.self::GAME_PUBLISHING, $location),
        ];
    }

    /** @return list<ProjectTranslationUnit> */
    private function gameRoundOptionUnits(GameRoundOption $option): array
    {
        $round = $option->round;
        $set = $round->contentSet;
        $game = $set->game;
        $slot = VersusRoundCheck::optionLetter((int) $option->position);
        $key = "{$game->slug}.set-{$set->id}.round-".($round->position + 1).'.'.strtolower($slot);
        $label = "{$game->title} → {$set->name} → {$round->internal_name} → {$slot}";
        $location = ['set' => (int) $set->id, 'round' => (int) $round->position];

        return [
            $this->unit(ProjectContentSection::GameRoundOptions, "game_round_options:{$option->id}:label", $option->id, $game->id, $key, $label, 'label', $option->label, $option->label_translations, "The caption of picture {$slot} in a round.".self::GAME_PUBLISHING, $location),
        ];
    }

    /** @return list<ProjectTranslationUnit> */
    private function gameResultProfileUnits(GameResultProfile $profile): array
    {
        $set = $profile->contentSet;
        $game = $set->game;
        $key = "{$game->slug}.set-{$set->id}.{$profile->key}";
        $label = "{$game->title} → {$set->name} → {$profile->name}";
        $location = ['set' => (int) $set->id];

        return [
            $this->unit(ProjectContentSection::GameResultProfiles, "game_result_profiles:{$profile->id}:name", $profile->id, $game->id, $key, $label, 'name', $profile->name, $profile->name_translations, 'The name of a result, shown to the players whose answers earn it and on the result they share.'.self::GAME_PUBLISHING, $location),
            $this->unit(ProjectContentSection::GameResultProfiles, "game_result_profiles:{$profile->id}:description", $profile->id, $game->id, $key, $label, 'description', $profile->description, $profile->description_translations, 'What the result says about the player, under its name.'.self::GAME_PUBLISHING, $location),
            $this->unit(ProjectContentSection::GameResultProfiles, "game_result_profiles:{$profile->id}:share_text", $profile->id, $game->id, $key, $label, 'share_text', $profile->share_text, $profile->share_text_translations, 'The text a player shares with this result; {profile} and {game} become the result’s name and the game’s title.'.self::GAME_PUBLISHING, $location),
        ];
    }

    /**
     * The texts a flow step's type uses, each named as its editor names it;
     * the columns a type leaves empty are not listed.
     *
     * @return list<ProjectTranslationUnit>
     */
    private function gameFlowStepUnits(GameFlowStep $step): array
    {
        $flow = $step->flow;
        $game = $flow->game;
        $type = $step->type;
        $key = "{$game->slug}.flow-{$flow->id}.{$type->value}";
        $label = "{$game->title} → {$flow->name} → {$type->label()}";
        $location = ['flow' => (int) $flow->id, 'step' => (int) $step->position];
        $units = [];

        foreach ($type->texts() as $field => $text) {
            $units[] = $this->unit(
                ProjectContentSection::GameFlowSteps,
                "game_flow_steps:{$step->id}:{$field}",
                $step->id,
                $game->id,
                $key,
                $label,
                $field,
                $step->text($field),
                $step->textTranslations($field),
                'The '.lcfirst($text['label'])." of the game’s {$type->label()} screen.".self::GAME_PUBLISHING,
                $location,
            );
        }

        return $units;
    }

    /** @param  array<string, int>  $location */
    private function unit(
        ProjectContentSection $section,
        string $id,
        ?int $recordId,
        ?int $parentId,
        string $key,
        string $label,
        string $field,
        mixed $reference,
        mixed $translations,
        string $usage,
        array $location = [],
        bool $pluralForms = false,
    ): ProjectTranslationUnit {
        [$maxLength, $multiline] = self::FIELDS[$section->value][$field];

        return new ProjectTranslationUnit(
            $id,
            $section,
            $recordId,
            $parentId,
            $key,
            $label,
            $field,
            is_string($reference) ? $reference : '',
            is_array($translations) ? $translations : [],
            $maxLength,
            $multiline,
            $usage,
            $location,
            $pluralForms,
        );
    }

    /** @return list<string> the built-in static pages, in config order */
    private function pages(): array
    {
        return array_map(strval(...), array_keys((array) config('static-pages.defaults', [])));
    }

    /**
     * A `{field}_translations` value with one language's text replaced, as
     * read from the locked row — so every other language stays as it is.
     *
     * @return array<string, mixed>|null
     */
    private function withText(mixed $translations, string $locale, string $text): ?array
    {
        $translations = is_array($translations) ? $translations : [];

        if (trim($text) !== '') {
            $translations[$locale] = $text;
        } else {
            unset($translations[$locale]);
        }

        return $translations === [] ? null : $translations;
    }

    /**
     * The static pages with one field of one language of one page replaced.
     * A language left with no field is removed from the page; the other
     * languages, English included, and every other page stay as they are.
     *
     * @return array<string, mixed>
     */
    private function withPageText(mixed $pages, string $page, string $field, string $locale, string $text): array
    {
        $pages = is_array($pages) ? $pages : [];
        $localized = is_array($pages[$page] ?? null) ? $pages[$page] : [];
        $texts = is_array($localized[$locale] ?? null) ? $localized[$locale] : [];

        if (trim($text) !== '') {
            $texts[$field] = $text;
        } else {
            unset($texts[$field]);
        }

        if ($texts === []) {
            unset($localized[$locale]);
        } else {
            $localized[$locale] = $texts;
        }

        $pages[$page] = $localized;

        return $pages;
    }
}
