<?php

use App\Enums\PersonaEmojiFrequency;
use App\Enums\StudioDiscussionGenerationMode;
use App\Models\StudioPlanImageAnalysis;
use App\Support\StudioAi\StudioDiscussionContext;
use App\Support\StudioAi\StudioDiscussionPrompt;
use App\Support\StudioAi\StudioRandom;
use App\Support\StudioAi\StudioSiteMemory;
use App\Support\StudioAi\StudioThreadBriefs;
use App\Support\StudioAi\StudioThreadComposer;
use App\Support\StudioAi\StudioThreadSlot;
use App\Support\StudioAi\StudioThreadWriter;
use App\Support\StudioAi\StudioTypingHabits;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request as PsrRequest;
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

    return new StudioDiscussionPrompt(StudioDiscussionGenerationMode::FullDiscussion, $context, $slots, adultsConfirmed: true, latestOffsetSeconds: 2_592_000);
}

function composerSlot(string $key, int $persona, bool $emojiOnly = false, ?string $replyTo = null): StudioThreadSlot
{
    return new StudioThreadSlot($key, $replyTo, $replyTo !== null ? 'agree and add' : null, 'en', $emojiOnly ? ['emoji_only'] : ['compliment'], ['smile'], [], [], 3, null, [], $persona, 60, $emojiOnly);
}

function composer(): StudioThreadComposer
{
    return new StudioThreadComposer(app(StudioThreadWriter::class), new StudioTypingHabits(StudioRandom::seeded(1)));
}

it('asks once more only while there is time for another request, keeping the texts turned down flagged otherwise', function () {
    expect(StudioThreadComposer::LEAST_SECONDS_FOR_ANOTHER)->toBe(25);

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

it('lets comments of one thread share words — a plain compliment repeated, a reply picking up its comment\'s words — and turns down only a phrase the site already has', function () {
    $clara = studioPersonaWithProfile();
    $context = StudioDiscussionContext::of($this->plan, StudioPlanImageAnalysis::query()->where('studio_plan_id', $this->plan->id)->first(), [$this->anna->id, $this->boris->id, $clara->id]);
    $prompt = new StudioDiscussionPrompt(StudioDiscussionGenerationMode::FullDiscussion, $context, [
        composerSlot('c1', $this->anna->id),
        composerSlot('c2', $this->boris->id, replyTo: 'c1'),
        composerSlot('c3', $clara->id),
    ], adultsConfirmed: true, latestOffsetSeconds: 2_592_000);
    Http::fake(['api.openai.com/*' => Http::response(studioThreadBody([
        'c1' => 'What a gorgeous smile she has',
        'c2' => 'Honestly what a gorgeous smile',
        'c3' => 'Such a gorgeous smile on her',
    ]))]);

    $result = composer()->compose($prompt, app(StudioThreadBriefs::class)->for($prompt, $this->plan->id), 70);

    Http::assertSentCount(1);
    expect($result->flagged)->toBe([]);
});

it('asks again for the replies to a comment written again, so they do not answer words it no longer has', function () {
    $clara = studioPersonaWithProfile();
    $context = StudioDiscussionContext::of($this->plan, StudioPlanImageAnalysis::query()->where('studio_plan_id', $this->plan->id)->first(), [$this->anna->id, $this->boris->id, $clara->id]);
    $prompt = new StudioDiscussionPrompt(StudioDiscussionGenerationMode::FullDiscussion, $context, [
        composerSlot('c1', $this->anna->id),
        composerSlot('c2', $this->boris->id),
        composerSlot('c3', $clara->id, replyTo: 'c2'),
    ], adultsConfirmed: true, latestOffsetSeconds: 2_592_000);
    Http::fakeSequence('api.openai.com/*')
        // c2 opens as c1 does: c2 is written again, and c3, which quotes it, with it.
        ->push(studioThreadBody(['c1' => 'Lovely light here', 'c2' => 'Lovely boats too', 'c3' => 'Agreed, the boats']))
        ->push(studioThreadBody(['c2' => 'Stunning mist too', 'c3' => 'Right, the mist']));

    $result = composer()->compose($prompt, app(StudioThreadBriefs::class)->for($prompt, $this->plan->id), 70);

    $again = studioRequestData(Http::recorded()[1][0]);

    expect(array_column($again['slots'], 'slot'))->toBe(['c2', 'c3'])
        ->and(array_column($again['existing_comments'], 'text'))->toBe(['Lovely light here'])
        ->and($again['recently_used_comments'])->toContain('Lovely boats too')->not->toContain('Agreed, the boats')
        ->and($result->texts)->toMatchArray(['c1' => 'Lovely light here', 'c2' => 'Stunning mist too', 'c3' => 'Right, the mist'])
        ->and($result->flagged)->toBe([]);
});

it('reports the last request\'s HTTP status — none when it got no answer', function () {
    $prompt = composerPrompt($this, [composerSlot('c1', $this->anna->id), composerSlot('c2', $this->boris->id)]);
    $sent = 0;
    Http::fake(function () use (&$sent) {
        if (++$sent === 1) {
            return Http::response(studioThreadBody(['c1' => 'Gorgeous smile there', 'c2' => 'Gorgeous eyes too']));
        }

        throw new ConnectException('Timed out', new PsrRequest('POST', 'https://api.openai.com/v1/responses'));
    });

    $result = composer()->compose($prompt, app(StudioThreadBriefs::class)->for($prompt, $this->plan->id), 70);

    expect($sent)->toBe(2)
        ->and($result->flagged)->toBe(['c2'])
        ->and($result->call->httpStatus)->toBeNull();
});

it('rechecks what the second request writes with the texts it leaves as they were, and flags a reply left under a comment written again', function (array $second, array $flagged) {
    $clara = studioPersonaWithProfile();
    $context = StudioDiscussionContext::of($this->plan, StudioPlanImageAnalysis::query()->where('studio_plan_id', $this->plan->id)->first(), [$this->anna->id, $this->boris->id, $clara->id]);
    $prompt = new StudioDiscussionPrompt(StudioDiscussionGenerationMode::FullDiscussion, $context, [
        composerSlot('c1', $this->anna->id),
        composerSlot('c2', $this->boris->id),
        composerSlot('c3', $clara->id, replyTo: 'c2'),
    ], adultsConfirmed: true, latestOffsetSeconds: 2_592_000);
    Http::fakeSequence('api.openai.com/*')
        ->push(studioThreadBody(['c1' => 'Lovely light here', 'c2' => 'Lovely boats too', 'c3' => 'Agreed, the boats']))
        // Only c2 comes back: c3 keeps its first text.
        ->push(studioThreadBody($second));

    $result = composer()->compose($prompt, app(StudioThreadBriefs::class)->for($prompt, $this->plan->id), 70);

    expect($result->texts['c3'])->toBe('Agreed, the boats')
        ->and($result->texts['c2'])->toBe($second['c2'])
        ->and($result->flagged)->toBe($flagged);
})->with([
    'opening as the reply left as it was does' => [['c2' => 'Agreed, the mist'], ['c2', 'c3']],
    'a fresh opening' => [['c2' => 'Stunning mist too'], ['c3']],
]);

it('holds a text against the texts the request told as already used, as it does the site\'s', function () {
    $prompt = composerPrompt($this, [composerSlot('c1', $this->anna->id)]);
    $brief = app(StudioThreadBriefs::class)->for($prompt, $this->plan->id);
    // As a comment written again is told: its old words are no longer wanted.
    $brief = $brief->again($brief->slots, [], ['Love that red dress on her']);
    Http::fakeSequence('api.openai.com/*')
        ->push(studioThreadBody(['c1' => 'Love that red dress']))
        ->push(studioThreadBody(['c1' => 'Such a warm smile']));

    $result = composer()->compose($prompt, $brief, 70);

    Http::assertSentCount(2);
    expect($result->texts['c1'])->toBe('Such a warm smile')
        ->and($result->flagged)->toBe([]);
});

it('holds a comment only against the comments the model was told the site already has', function () {
    $prompt = composerPrompt($this, [composerSlot('c1', $this->anna->id)]);
    $brief = app(StudioThreadBriefs::class)->for($prompt, $this->plan->id);
    $told = new StudioSiteMemory([], ['Okay I am blushing now', ...array_map(fn (int $i): string => "Older comment number {$i}", range(1, StudioSiteMemory::COMMENTS_TOLD))]);
    $older = new StudioSiteMemory([], [...array_map(fn (int $i): string => "Newer comment number {$i}", range(1, StudioSiteMemory::COMMENTS_TOLD)), 'Okay I am blushing now']);

    expect($told->repeatsComment('okay i am done'))->toBeTrue()
        // The 151st newest was never told: nothing is turned down for it.
        ->and($older->repeatsComment('okay i am done'))->toBeFalse()
        ->and($older->commentsTold())->not->toContain('Okay I am blushing now');
});
