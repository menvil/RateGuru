<?php

use App\Jobs\Studio\AnalyzeStudioPlanImageJob;
use App\Jobs\Studio\GenerateStudioDiscussionJob;
use App\Models\StudioPlanImageAnalysis;
use App\Models\StudioPlanTextGeneration;
use App\Models\User;
use App\Support\StudioAi\StudioLanguage;
use Database\Factories\StudioPlanTextGenerationFactory;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

use function Pest\Laravel\actingAs;

/**
 * The post's language changed on the Post step, in a real browser: saved at
 * once; nothing sent while the languages are gone through; once the last one
 * has stayed chosen, the card asks by itself for the post written again in
 * it, shows only what is written in it — “Writing in …” meanwhile — and then
 * has its thread asked for.
 *
 * The job runs in the test, as a worker would, with OpenAI faked.
 */
beforeEach(function () {
    Storage::fake('public');
    Queue::fake();
    Http::preventStrayRequests();
    configureStudioDiscussionGeneration();
    $this->admin = User::factory()->admin()->create();
    actingAs($this->admin);
});

it('writes the post again in the last language gone through, once it has stayed chosen, then asks for its thread', function () {
    [studioPersonaWithProfile(), studioPersonaWithProfile(), studioPersonaWithProfile()];
    [$second, $third] = array_values(array_diff(supportedLocales(), [config('locales.default')]));
    $plan = studioPlanWithStoredPhoto(['description' => null]);
    answerInPlanLanguage();
    runStudioImageAnalysisJob(requestStudioImageAnalysis($this->admin, $plan));
    $first = config('locales.default').': '.StudioPlanTextGenerationFactory::titles()[0];
    $again = $third.': '.StudioPlanTextGenerationFactory::titles()[0];
    $page = visitAdminEditor("/admin/studio-plans/{$plan->id}/edit");
    $wire = "window.Livewire.all().find((component) => component.name.endsWith('EditStudioPlan')).\$wire";
    $titles = "[...document.querySelectorAll('[data-suggestion-list=\"titles\"] .rg-admin-studio__suggestion-text')].map((text) => text.lastChild.textContent.trim())";
    $meta = "document.querySelector('[data-suggestion-list=\"titles\"] .rg-admin-studio__suggestion-meta').textContent.trim()";

    waitForScript($page, $titles.'[0]', $first);

    // Through two languages, one after the other: each saved at once, nothing sent.
    $page->script("{$wire}.set('postLanguage', '{$second}')");
    waitForScript($page, $meta, 'Writing in '.StudioLanguage::name($second).'…');
    $page->script("{$wire}.set('postLanguage', '{$third}')");
    waitForScript($page, $meta, 'Writing in '.StudioLanguage::name($third).'…');

    expect($plan->fresh()->language)->toBe($third)
        ->and($page->script($titles))->toBe([]);
    Queue::assertPushed(AnalyzeStudioPlanImageJob::class, 1);

    // Settled: one request, by itself, in the last one.
    waitForScript($page, "document.querySelector('[data-suggestions]')?.dataset.suggestions", 'queued', 10.0);
    Queue::assertPushed(AnalyzeStudioPlanImageJob::class, 2);

    runStudioImageAnalysisJob(StudioPlanImageAnalysis::query()->sole());

    waitForScript($page, $titles.'[0]', $again, 10.0);
    waitForScript($page, "document.querySelector('[data-suggestions]')?.dataset.thread", 'writing', 10.0);

    expect(StudioPlanTextGeneration::query()->latest('id')->value('language'))->toBe($third)
        ->and($page->script("document.getElementById('rg-admin-studio-title').value"))->toBe($again)
        ->and($page->script($titles))->not->toContain($first);
    Queue::assertPushed(AnalyzeStudioPlanImageJob::class, 2);
    Queue::assertPushed(GenerateStudioDiscussionJob::class, 1);
});
