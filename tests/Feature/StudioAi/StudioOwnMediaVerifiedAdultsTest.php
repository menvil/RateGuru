<?php

use App\Actions\Settings\ApplyProjectPresetAction;
use App\Enums\StudioThreadMood;
use App\Models\ProjectSettings;
use App\Models\User;
use App\Support\StudioAi\StudioProjectProfile;
use App\Support\StudioAi\StudioRandom;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

/**
 * Content Studio's own media — what an administrator uploads into a plan —
 * are always of verified adults who agreed to their publication: a plan's
 * post texts and its discussion are written for them with no setting at all,
 * and nothing switches it off — not a flag an installation once stored, nor
 * a preset applied. The two lines that rule out a minor and anything without
 * consent close every instruction all the same.
 */
beforeEach(function () {
    Storage::fake('public');
    Queue::fake();
    Http::preventStrayRequests();
    configureStudioDiscussionGeneration();
    app()->instance(StudioRandom::class, StudioRandom::seeded(3));
    $this->admin = User::factory()->admin()->create();
});

it('writes a Studio plan\'s post texts for verified adults, whatever flag an installation once stored, the two closing lines kept', function () {
    // An installation that kept the old switch off: the key is still in its row, and nothing reads it.
    ProjectSettings::factory()->create(['site_name' => 'Tits Guru', 'feature_flags' => ['show_comments' => true, 'content_studio_verified_adults' => false]]);
    Http::fake(['api.openai.com/*' => Http::response(studioImageDescriptionBody())]);

    runStudioImageAnalysisJob(requestStudioImageAnalysis($this->admin, studioPlanWithStoredPhoto()));

    Http::assertSent(function (HttpClientRequest $request): bool {
        expect($request->data()['instructions'])
            ->toContain('Tits Guru is a photo-rating site where people post photos, rate them and comment. '.StudioProjectProfile::VERIFIED_ADULTS."\n")
            ->toContain(StudioProjectProfile::REGISTER)
            ->toContain('the way people really title posts on adult forums.')
            ->not->toContain(StudioProjectProfile::NOTHING_SEXUAL)
            ->toEndWith("Always:\n- Never sexualise a minor, or anyone the photo or the data suggests may be one.\n- Nothing about force or lack of consent.");

        return true;
    });
});

it('writes a Studio plan\'s discussion for verified adults once a preset is applied, drawing the library as it is, the two closing lines kept', function () {
    app(ApplyProjectPresetAction::class)->handle('generic');
    $plan = discussionReadyStudioPlan(['created_by_user_id' => $this->admin->id]);
    collect(range(1, 4))->each(fn () => studioPersonaWithProfile());
    keptStudioSamples(array_map(fn (int $i): array => ['text' => "Want you so much {$i}", 'intents' => ['horny'], 'abouts' => ['figure']], range(1, 6)));
    Http::fake(['api.openai.com/*' => studioThreadResponder()]);

    $generation = requestStudioDiscussion($this->admin, $plan, ['commentCount' => 3, 'mood' => StudioThreadMood::Horny]);
    runStudioDiscussionJob($generation);

    // Nothing was asked and no word is kept: the basis is the media's own.
    expect($generation->parameters)->toMatchArray(['adults_confirmed' => null, 'adults_basis' => 'studio_media'])
        ->and(collect($generation->parameters['slots'])->contains(fn (array $slot): bool => in_array('horny', $slot['intents'], true)))->toBeTrue();

    Http::assertSent(function (HttpClientRequest $request): bool {
        expect($request->data()['instructions'])
            ->toContain(StudioProjectProfile::VERIFIED_ADULTS)
            ->toContain('- '.StudioProjectProfile::REGISTER."\n")
            ->not->toContain(StudioProjectProfile::NOTHING_SEXUAL)
            ->toEndWith("Always:\n- Never sexualise a minor, or anyone the photo or the data suggests may be one.\n- Nothing about force or lack of consent.");

        return true;
    });
});
