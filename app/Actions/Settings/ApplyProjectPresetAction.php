<?php

namespace App\Actions\Settings;

use App\Actions\Users\ForgetKeptIpAddressesAction;
use App\Data\Settings\ProjectPresetApplicationResult;
use App\Exceptions\Settings\ProjectPresetAlreadyAppliedException;
use App\Exceptions\Settings\ProjectPresetHasContentException;
use App\Exceptions\Settings\UnknownProjectPresetException;
use App\Models\Category;
use App\Models\Post;
use App\Models\ProjectSettings;
use App\Models\RatingGroup;
use App\Models\RatingOption;
use App\Models\RatingScale;
use App\Models\Tag;
use App\Support\Settings\PresetSettingsBuilder;
use App\Support\Settings\ProjectSettingsManager;
use App\Support\Translations\TranslatableField;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ApplyProjectPresetAction
{
    /**
     * The language policy of a project is not part of a preset's job: the
     * languages it offers are written only by
     * UpdateProjectLocaleSettingsAction, and English is the default by system
     * policy. A custom preset written for the older shape may still name a
     * default language; it is dropped, not obeyed.
     */
    private const LANGUAGE_POLICY = ['enabled_locales' => true, 'default_locale' => true];

    public function __construct(
        private readonly ProjectSettingsManager $manager,
        private readonly ForgetKeptIpAddressesAction $forgetIpAddresses,
    ) {}

    public function handle(string $presetKey, bool $force = false): ProjectPresetApplicationResult
    {
        $presets = config('project_presets');

        if (! is_array($presets) || ! array_key_exists($presetKey, $presets)) {
            throw UnknownProjectPresetException::for($presetKey);
        }

        $preset = $presets[$presetKey];

        if (! is_array($preset['settings'] ?? null) || ! is_array($preset['feature_flags'] ?? null)) {
            throw UnknownProjectPresetException::for($presetKey);
        }

        $settings = array_diff_key(PresetSettingsBuilder::build($preset['settings']), self::LANGUAGE_POLICY);

        $result = DB::transaction(function () use ($force, $presetKey, $preset, $settings): ProjectPresetApplicationResult {
            $appliedSettings = array_merge($settings, [
                'feature_flags' => $preset['feature_flags'],
                'active_preset_key' => $presetKey,
                'preset_applied_at' => now(),
            ]);

            // A brand-new installation starts from the same bootstrap every
            // writer uses — its static pages included — with the preset on top.
            $initialSettings = ProjectSettings::unguarded(
                fn (): ProjectSettings => ProjectSettings::query()->firstOrCreate(
                    ['id' => 1],
                    [...$this->manager->defaults(), ...$appliedSettings],
                ),
            );

            $existingSettings = ProjectSettings::query()->lockForUpdate()->findOrFail(1);

            if (! $force && ! $initialSettings->wasRecentlyCreated && $existingSettings->preset_applied_at !== null) {
                throw ProjectPresetAlreadyAppliedException::make();
            }

            // Posts their authors deleted too: they can be restored, and the
            // tags a preset replaces would be taken off them for good.
            if (! $force && Post::withTrashed()->exists()) {
                throw ProjectPresetHasContentException::make();
            }

            // An existing project keeps the languages it offers and its static
            // pages, forced or not: neither is the preset's to replace.
            $keptIpAddresses = ForgetKeptIpAddressesAction::kept($existingSettings);
            $existingSettings->fill($appliedSettings)->save();
            // A preset's flags replace every flag: one that doesn't keep IP addresses forgets those kept so far.
            $this->forgetIpAddresses->ifSwitchedOff($keptIpAddresses, $existingSettings);

            [$categories, $deactivatedCategories] = $this->applyCategories($preset['categories'] ?? null);
            [$ratingGroups, $ratingOptions] = $this->applyRatingGroups($preset['rating_groups'] ?? null);
            [$tags, $removedTags] = $this->applyTags($preset['tags'] ?? null);

            return new ProjectPresetApplicationResult(
                presetKey: $presetKey,
                categories: $categories,
                deactivatedCategories: $deactivatedCategories,
                ratingGroups: $ratingGroups,
                ratingOptions: $ratingOptions,
                tags: $tags,
                removedTags: $removedTags,
            );
        });

        $this->manager->flush();
        Cache::forget('sidebar-nav-categories');

        return $result;
    }

    /**
     * @param  array<int, array<string, mixed>>|null  $categories
     * @return array{0: int, 1: int}
     */
    private function applyCategories(?array $categories): array
    {
        if ($categories === null) {
            return [0, 0];
        }

        $keptSlugs = array_column($categories, 'slug');
        $deactivatedCategories = Category::query()
            ->active()
            ->whereNotIn('slug', $keptSlugs)
            ->update(['is_active' => false]);

        foreach ($categories as $categoryData) {
            [$name, $nameTranslations] = $this->splitTranslatable($categoryData['name'] ?? null);

            Category::query()->updateOrCreate(
                ['slug' => $categoryData['slug']],
                [
                    'name' => $name,
                    'name_translations' => $nameTranslations,
                    'sort_order' => $categoryData['sort_order'] ?? 10,
                    'is_active' => true,
                ],
            );
        }

        return [count($categories), $deactivatedCategories];
    }

    /**
     * The regional scales of the questions the preset gives answers of its own anew: their stretches lie over the
     * answers being replaced, and would read their votes as the preset's. A scale nobody answered in is deleted; one
     * someone did refuses the preset, forced or not, rather than have its answers read as something else.
     *
     * @param  list<mixed>  $keys  the keys of the preset's questions
     */
    private function releaseRegionalScales(array $keys): void
    {
        // Their rows locked first, as a scale's save and a vote lock them: no scale is added or answered in between
        // this read and the answers replaced.
        RatingGroup::query()->whereIn('key', $keys)->orderBy('id')->lockForUpdate()->get(['id']);

        $scales = RatingScale::query()
            ->whereHas('group', fn ($group) => $group->whereIn('key', $keys))
            ->with('group')
            ->get();

        foreach ($scales as $scale) {
            if ($scale->isInUse()) {
                throw ProjectPresetHasContentException::becauseOfRegionalAnswers((string) $scale->group->key, $scale->name);
            }

            $scale->delete();
        }
    }

    /**
     * @param  array<int, array<string, mixed>>|null  $groups
     * @return array{0: int, 1: int}
     */
    private function applyRatingGroups(?array $groups): array
    {
        if ($groups === null) {
            return [0, 0];
        }

        $this->releaseRegionalScales(array_column($groups, 'key'));

        RatingGroup::query()->update(['is_active' => false]);
        // The questions' own options archived and their regional scales turned off: a scale's options keep the
        // stretches their votes are read by (docs/rating/configurable-voting.md, "Regional scales").
        RatingOption::query()->whereNull('rating_scale_id')->update(['is_active' => false, 'archived_at' => now()]);
        RatingScale::query()->update(['is_active' => false]);

        $optionCount = 0;

        foreach ($groups as $groupData) {
            [$label, $labelTranslations] = $this->splitTranslatable($groupData['label'] ?? null);
            [$description, $descriptionTranslations] = $this->splitTranslatable($groupData['description'] ?? null);

            $group = RatingGroup::query()->updateOrCreate(
                ['key' => $groupData['key']],
                [
                    'label' => $label,
                    'label_translations' => $labelTranslations,
                    'description' => $description,
                    'description_translations' => $descriptionTranslations,
                    'sort_order' => $groupData['sort_order'] ?? 10,
                    'is_active' => true,
                    'min_options' => RatingGroup::FEWEST_OPTIONS,
                    'max_options' => RatingGroup::MOST_OPTIONS,
                ],
            );

            foreach ($groupData['options'] as $optionData) {
                [$optionLabel, $optionLabelTranslations] = $this->splitTranslatable($optionData['label'] ?? null);
                [$optionDescription, $optionDescriptionTranslations] = $this->splitTranslatable($optionData['description'] ?? null);

                $group->options()->updateOrCreate(
                    ['key' => $optionData['key']],
                    [
                        'label' => $optionLabel,
                        'label_translations' => $optionLabelTranslations,
                        'description' => $optionDescription,
                        'description_translations' => $optionDescriptionTranslations,
                        'sort_order' => $optionData['sort_order'] ?? 10,
                        'is_active' => true,
                        'archived_at' => null,
                    ],
                );

                $optionCount++;
            }
        }

        return [count($groups), $optionCount];
    }

    /**
     * @param  array<int, array<string, string|null>|string>|null  $tags
     * @return array{0: int, 1: int}
     */
    private function applyTags(?array $tags): array
    {
        // Only null leaves the tags as they are. A list is the whole set, as
        // for categories and rating groups — an empty one included.
        if ($tags === null) {
            return [0, 0];
        }

        $keptSlugs = [];

        foreach ($tags as $tagData) {
            [$name, $nameTranslations] = $this->splitTranslatable($tagData);
            $slug = Str::slug((string) $name);
            $keptSlugs[] = $slug;

            Tag::query()->updateOrCreate(
                ['slug' => $slug],
                [
                    'name' => $name,
                    'name_translations' => $nameTranslations,
                ],
            );
        }

        $removedTags = Tag::query()->whereNotIn('slug', $keptSlugs)->delete();

        return [count($tags), $removedTags];
    }

    /**
     * @return array{0: string|null, 1: array<string, string|null>|null}
     */
    private function splitTranslatable(mixed $value): array
    {
        if ($value === null) {
            return [null, null];
        }

        if (is_string($value)) {
            return [$value, null];
        }

        return [$value[TranslatableField::REFERENCE_LOCALE] ?? null, TranslatableField::withoutReference($value)];
    }
}
