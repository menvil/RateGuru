<?php

use App\Models\StudioPlan;
use App\Models\StudioPlanDiscussionGeneration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * The schema the generation writes with: a site profile in the project's
 * settings, a language for every plan, no tone on a batch of options and no
 * branch written again, and a Persona without a written character — each
 * put back by its down().
 */

function studioGenerationMigration(string $name): object
{
    return require database_path("migrations/{$name}.php");
}

it('gives the project a site profile for the generation, none until written', function () {
    expect(Schema::hasColumn('project_settings', 'content_studio_profile'))->toBeTrue();

    studioGenerationMigration('2026_12_09_100000_add_content_studio_profile_to_project_settings_table')->down();

    expect(Schema::hasColumn('project_settings', 'content_studio_profile'))->toBeFalse();
});

it('gives every plan a language, the project\'s default until it is given another', function () {
    $plan = StudioPlan::factory()->create();
    // A row written without a language, as every plan before it was.
    DB::table('studio_plans')->insert((array) DB::table('studio_plans')->where('id', $plan->id)->first(['status', 'created_by_user_id', 'tag_ids', 'author_answer_option_ids', 'publication_mode', 'lock_version', 'created_at', 'updated_at']));

    expect(DB::table('studio_plans')->pluck('language')->unique()->values()->all())->toBe([config('locales.default')])
        ->and($plan->fresh()->language)->toBe('en')
        ->and((new StudioPlan)->language)->toBe('en');

    studioGenerationMigration('2026_12_09_100100_add_language_to_studio_plans_table')->down();

    expect(Schema::hasColumn('studio_plans', 'language'))->toBeFalse();
});

it('takes the tone off the batches of options and the branches written again out of the history, putting the tone back on down', function () {
    $branch = StudioPlanDiscussionGeneration::factory()->create();
    $comment = StudioPlanDiscussionGeneration::factory()->create();
    $migration = studioGenerationMigration('2026_12_09_100200_retire_tones_and_branch_regeneration_from_studio_generations');
    $migration->down();
    DB::table('studio_plan_discussion_generations')->where('id', $branch->id)->update(['mode' => 'regenerate_branch']);

    expect(Schema::hasColumn('studio_plan_text_generations', 'tone'))->toBeTrue();

    $migration->up();

    expect(Schema::hasColumn('studio_plan_text_generations', 'tone'))->toBeFalse()
        ->and(StudioPlanDiscussionGeneration::query()->pluck('id')->all())->toBe([$comment->id]);
});

it('takes the written character off a Persona, keeping its account, languages and habits, and puts the columns back on down', function () {
    $columns = ['short_description', 'character', 'speech_style', 'topics', 'never_writes_about'];
    [$first, $second] = supportedLocales();
    $persona = studioPersonaWithProfile(['languages' => [$second, $first], 'casing' => 'lower']);
    $migration = studioGenerationMigration('2026_12_09_100300_drop_character_columns_from_persona_profiles_table');

    expect(collect($columns)->filter(fn (string $column): bool => Schema::hasColumn('persona_profiles', $column))->all())->toBe([]);

    $migration->down();
    DB::table('persona_profiles')->where('user_id', $persona->id)->update(['character' => 'Grumpy.']);

    expect(Schema::hasColumns('persona_profiles', $columns))->toBeTrue();

    $migration->up();

    expect(collect($columns)->filter(fn (string $column): bool => Schema::hasColumn('persona_profiles', $column))->all())->toBe([])
        ->and($persona->fresh()->personaProfile)->languages->toBe([$second, $first])->casing->value->toBe('lower');
});
