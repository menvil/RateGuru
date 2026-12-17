<?php

namespace App\Filament\Support;

use App\Filament\Pages\EngagementBoardPage;
use App\Filament\Pages\EngagementChallengePage;
use App\Filament\Pages\EngagementLevelsPage;
use App\Filament\Pages\EngagementMedalPage;
use App\Filament\Pages\EngagementMedalsPage;
use App\Filament\Pages\EngagementQuestPage;
use App\Filament\Pages\EngagementTitlePage;
use App\Filament\Pages\ProjectSettingsPage;
use App\Filament\Pages\PushNotificationsPage;
use App\Filament\Resources\Categories\Pages\ManageCategories;
use App\Filament\Resources\Games\GameResource;
use App\Filament\Resources\RatingGroups\RatingGroupResource;
use App\Filament\Resources\Tags\Pages\ManageTags;
use App\Support\Translations\ProjectContentSection;
use App\Support\Translations\ProjectTranslationUnit;

/**
 * The editor that holds a piece of project content's English text — Edit
 * source, wherever a translation is shown. It edits English only; the
 * translations are Translation Center's.
 */
final class TranslationSourceEditor
{
    /**
     * Whether whoever is signed in may open that editor — asked of the
     * editor's own page, so a link to it is offered only to whom it opens:
     * an administrator, never a translator, who translates the English and
     * never rewrites it.
     */
    public static function canOpen(ProjectTranslationUnit $unit): bool
    {
        return match ($unit->section) {
            ProjectContentSection::ProjectSettings, ProjectContentSection::StaticPages => ProjectSettingsPage::canAccess(),
            ProjectContentSection::Categories => ManageCategories::canAccess(),
            ProjectContentSection::Tags => ManageTags::canAccess(),
            ProjectContentSection::RatingGroups, ProjectContentSection::RatingOptions => RatingGroupResource::canAccess(),
            ProjectContentSection::Games, ProjectContentSection::GameRounds, ProjectContentSection::GameRoundOptions,
            ProjectContentSection::GameResultProfiles, ProjectContentSection::GameFlowSteps => GameResource::canAccess(),
            ProjectContentSection::PushMessages => PushNotificationsPage::canAccess(),
            ProjectContentSection::EngagementMedals => EngagementMedalPage::canAccess(),
            ProjectContentSection::EngagementLevels => EngagementLevelsPage::canAccess(),
            ProjectContentSection::EngagementCollections => EngagementMedalsPage::canAccess(),
            ProjectContentSection::EngagementQuests => EngagementQuestPage::canAccess(),
            ProjectContentSection::EngagementBoards => EngagementBoardPage::canAccess(),
            ProjectContentSection::EngagementTitles => EngagementTitlePage::canAccess(),
            ProjectContentSection::EngagementChallenges => EngagementChallengePage::canAccess(),
        };
    }

    public static function url(ProjectTranslationUnit $unit): string
    {
        return match ($unit->section) {
            // A setting opens on its tab, a static page on its page.
            ProjectContentSection::ProjectSettings => ProjectSettingsPage::getUrl(array_key_exists($unit->key, ProjectSettingsPage::TEXT_FIELDS['identity']) ? [] : ['tab' => 'labels']),
            ProjectContentSection::StaticPages => ProjectSettingsPage::getUrl(['tab' => 'pages', 'page' => $unit->key]),
            // Categories and tags are edited in their list's drawer.
            ProjectContentSection::Categories => ManageCategories::getUrl(['edit' => $unit->recordId]),
            ProjectContentSection::Tags => ManageTags::getUrl(['edit' => $unit->recordId]),
            ProjectContentSection::RatingGroups => RatingGroupResource::getUrl('edit', ['record' => $unit->recordId]),
            // Options are edited on their group's page.
            ProjectContentSection::RatingOptions => RatingGroupResource::getUrl('edit', ['record' => $unit->parentId]),
            // A game's content opens where its editor shows it: the round, the set's results, the flow's step.
            ProjectContentSection::Games => GameResource::getUrl('edit', ['record' => $unit->recordId]),
            ProjectContentSection::GameRounds, ProjectContentSection::GameRoundOptions => GameResource::getUrl('content', ['record' => $unit->parentId, 'set' => $unit->location['set'] ?? null, 'round' => $unit->location['round'] ?? null]),
            ProjectContentSection::GameResultProfiles => GameResource::getUrl('content', ['record' => $unit->parentId, 'set' => $unit->location['set'] ?? null, 'view' => 'results']),
            ProjectContentSection::GameFlowSteps => GameResource::getUrl('flow', ['record' => $unit->parentId, 'flow' => $unit->location['flow'] ?? null, 'step' => $unit->location['step'] ?? null]),
            // A push's texts open on Growth → Notifications' Messages, at its own card.
            ProjectContentSection::PushMessages => PushNotificationsPage::getUrl(['tab' => 'messages']).'#push-message-'.$unit->key,
            // A medal's texts open on its page — by its id, which never changes, as its key may until it is given.
            ProjectContentSection::EngagementMedals => EngagementMedalPage::getUrl(['medal' => $unit->recordId]),
            // A level's name opens on Levels and XP's Site levels.
            ProjectContentSection::EngagementLevels => EngagementLevelsPage::getUrl(['tab' => 'levels']),
            // A collection's name opens on Medals, where the collections are edited.
            ProjectContentSection::EngagementCollections => EngagementMedalsPage::getUrl(),
            // A quest's name opens on its page — by its id, which never changes.
            ProjectContentSection::EngagementQuests => EngagementQuestPage::getUrl(['quest' => $unit->recordId]),
            ProjectContentSection::EngagementChallenges => EngagementChallengePage::getUrl(['challenge' => $unit->recordId]),
            ProjectContentSection::EngagementBoards => EngagementBoardPage::getUrl(['board' => $unit->recordId]),
            ProjectContentSection::EngagementTitles => EngagementTitlePage::getUrl(['title' => $unit->recordId]),
        };
    }
}
