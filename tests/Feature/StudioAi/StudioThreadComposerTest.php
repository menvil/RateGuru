<?php

use App\Enums\PersonaEmojiFrequency;
use App\Enums\StudioDiscussionGenerationMode;
use App\Models\StudioPlanImageAnalysis;
use App\Support\StudioAi\StudioDiscussionContext;
use App\Support\StudioAi\StudioDiscussionPrompt;
use App\Support\StudioAi\StudioRandom;
use App\Support\StudioAi\StudioThreadBriefs;
use App\Support\StudioAi\StudioThreadComposer;
use App\Support\StudioAi\StudioThreadSlot;
use App\Support\StudioAi\StudioThreadWriter;
use App\Support\StudioAi\StudioTypingHabits;
use Illuminate\Support\Facades\Http;

/**
 * A thread's texts, slot by slot: the model's words, held to the checks; one
 * more request for the slots turned down, only while there is time for it;
 * a slot of emoji alone typed by the code, never sent; and every text typed
 * as its Persona types.
 */
beforeEach(function () {
    Http::preventStrayRequests();
    configureStudioDiscussionGeneration();
    $this->plan = discussionReadyStudioPlan();
    [$this->anna, $this->boris] = [studioPersonaWithProfile(['favourite_emoji' => ['🌊']]), studioPersonaWithProfile()];
});

function composerPrompt($test, array $slots): StudioDiscussionPrompt
{
    $context = StudioDiscussionContext::of($test->plan, StudioPlanImageAnalysis::query()->where('studio_plan_id', $test->plan->id)->first(), [$test->anna->id, $test->boris->id]);

    return new StudioDiscussionPrompt(StudioDiscussionGenerationMode::FullDiscussion, $context, $slots, 2_592_000);
}

function composerSlot(string $key, int $persona, bool $emojiOnly = false): StudioThreadSlot
{
    return new StudioThreadSlot($key, null, null, 'en', $emojiOnly ? ['emoji_only'] : ['compliment'], ['smile'], [], [], 3, null, [], $persona, 60, $emojiOnly);
}

function composer(): StudioThreadComposer
{
    return new StudioThreadComposer(app(StudioThreadWriter::class), new StudioTypingHabits(StudioRandom::seeded(1)));
}

it('asks once more only while there is time for another request, keeping the texts turned down flagged otherwise', function () {
    $prompt = composerPrompt($this, [composerSlot('c1', $this->anna->id), composerSlot('c2', $this->boris->id)]);
    Http::fake(['api.openai.com/*' => Http::response(studioThreadBody(['c1' => 'Gorgeous smile there', 'c2' => 'Gorgeous eyes too']))]);

    $result = composer()->compose($prompt, app(StudioThreadBriefs::class)->for($prompt, $this->plan->id), StudioThreadComposer::LEAST_SECONDS_FOR_ANOTHER - 1);

    Http::assertSentCount(1);
    expect($result->texts)->toBe(['c1' => 'Gorgeous smile there', 'c2' => 'Gorgeous eyes too'])
        ->and($result->flagged)->toBe(['c2']);
});

it('keeps the first text, flagged, when the second request fails', function () {
    $prompt = composerPrompt($this, [composerSlot('c1', $this->anna->id), composerSlot('c2', $this->boris->id)]);
    Http::fakeSequence('api.openai.com/*')
        ->push(studioThreadBody(['c1' => 'Gorgeous smile there', 'c2' => 'Gorgeous eyes too']))
        ->push('Oops', 503);

    $result = composer()->compose($prompt, app(StudioThreadBriefs::class)->for($prompt, $this->plan->id), 70);

    Http::assertSentCount(2);
    expect($result->texts['c2'])->toBe('Gorgeous eyes too')
        ->and($result->flagged)->toBe(['c2'])
        ->and($result->call->httpStatus)->toBe(503);
});

it('types a slot of emoji alone in code, never asking the model for it', function () {
    $prompt = composerPrompt($this, [composerSlot('c1', $this->anna->id, emojiOnly: true), composerSlot('c2', $this->boris->id)]);
    Http::fake(['api.openai.com/*' => studioThreadResponder()]);

    $result = composer()->compose($prompt, app(StudioThreadBriefs::class)->for($prompt, $this->plan->id), 70);

    Http::assertSent(fn ($request): bool => array_column(studioRequestData($request)['slots'], 'slot') === ['c2']);
    expect($result->texts['c1'])->toMatch('/^(🌊){1,3}$/u')
        ->and($result->texts['c2'])->toBe('Lovely indeed');
});

it('asks nothing at all for a thread of emoji alone', function () {
    $this->anna->personaProfile->forceFill(['emoji_frequency' => PersonaEmojiFrequency::Frequent])->save();
    $prompt = composerPrompt($this, [composerSlot('c1', $this->anna->id, emojiOnly: true)]);
    Http::fake();

    $result = composer()->compose($prompt, app(StudioThreadBriefs::class)->for($prompt, $this->plan->id), 70);

    Http::assertNothingSent();
    expect($result->texts['c1'])->toMatch('/^(🌊){1,3}$/u');
});
