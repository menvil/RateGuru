<?php

use App\Enums\UserStatus;
use App\Models\StudioDiscussionNode;
use App\Models\StudioPlan;
use App\Models\StudioPlanVote;
use App\Models\User;
use App\Support\Studio\StudioAuthorForLanguage;

/**
 * Who a plan's author is to be once its post is given another language,
 * asked without a page: an author whose own language it is stays, and one
 * chosen by hand that writes it; any other gives way — to the saved author
 * when the language is its own, else to one whose own it is, one who writes
 * it besides only once none is left, one with no vote on the post first
 * within each — and never for another who only writes it besides.
 */
beforeEach(function () {
    [$this->english, $this->russian] = [config('locales.default'), collect(supportedLocales())->first(fn (string $code): bool => $code !== config('locales.default'))];
    $this->plan = StudioPlan::factory()->create();
});

/** The id of who takes the author's place, or none when the author stays. */
function authorForLanguage(int $author, string $language, bool $byHand = false, ?int $saved = null, ?int $plan = null): ?int
{
    return app(StudioAuthorForLanguage::class)->replacement($author, $language, $byHand, $saved, $plan)?->id;
}

it('keeps an author whose own language the new one is, chosen by hand or not', function () {
    $native = studioPersonaWithProfile(['languages' => [$this->english, $this->russian]])->id;
    studioPersonaWithProfile(['languages' => [$this->english]]);

    expect(authorForLanguage($native, $this->english))->toBeNull()
        ->and(authorForLanguage($native, $this->english, byHand: true))->toBeNull();
});

it('replaces an author who writes the new language only besides, unless chosen by hand', function () {
    $dima = studioPersonaWithProfile(['languages' => [$this->russian, $this->english]])->id;
    $anna = studioPersonaWithProfile(['languages' => [$this->english]])->id;

    expect(authorForLanguage($dima, $this->english))->toBe($anna)
        ->and(authorForLanguage($dima, $this->english, byHand: true))->toBeNull();
});

it('replaces an author who does not write the new language, even one chosen by hand', function () {
    $boris = studioPersonaWithProfile(['languages' => [$this->russian]])->id;
    $anna = studioPersonaWithProfile(['languages' => [$this->english]])->id;

    expect(authorForLanguage($boris, $this->english))->toBe($anna)
        ->and(authorForLanguage($boris, $this->english, byHand: true))->toBe($anna);
});

it('brings the saved author back when the new language is its own, before anyone drawn', function () {
    $saved = studioPersonaWithProfile(['languages' => [$this->english]])->id;
    $current = studioPersonaWithProfile(['languages' => [$this->russian]])->id;
    collect(range(1, 4))->each(fn () => studioPersonaWithProfile(['languages' => [$this->english]]));
    // Saved, but the new language is only one it writes besides: drawn afresh instead.
    $savedBesides = studioPersonaWithProfile(['languages' => [$this->russian, $this->english]])->id;

    foreach (range(1, 4) as $ignored) {
        expect(authorForLanguage($current, $this->english, saved: $saved))->toBe($saved)
            ->and(authorForLanguage($current, $this->english, saved: $savedBesides))->not->toBe($savedBesides)->not->toBeNull();
    }
});

it('draws one whose own language it is before one who writes it besides, one with no vote on the post first within each', function () {
    $current = studioPersonaWithProfile(['languages' => [$this->russian]])->id;
    $nativeVoter = studioPersonaWithProfile(['languages' => [$this->english]])->id;
    $besides = studioPersonaWithProfile(['languages' => [$this->russian, $this->english]])->id;
    StudioPlanVote::factory()->create(['studio_plan_id' => $this->plan->id, 'persona_user_id' => $nativeVoter]);
    // A vote on a comment is no vote on the post.
    $node = StudioDiscussionNode::factory()->for($this->plan, 'plan')->create(['persona_user_id' => $current]);
    StudioPlanVote::factory()->onComment($node)->create(['persona_user_id' => $besides]);

    // The only one of its own votes on the post: drawn all the same, before one who writes it besides.
    expect(authorForLanguage($current, $this->english, plan: $this->plan->id))->toBe($nativeVoter);

    $nativeFree = studioPersonaWithProfile(['languages' => [$this->english]])->id;

    foreach (range(1, 4) as $ignored) {
        expect(authorForLanguage($current, $this->english, plan: $this->plan->id))->toBe($nativeFree);
    }

    // None of its own left: one who writes it besides.
    User::query()->whereKey([$nativeVoter, $nativeFree])->update(['status' => UserStatus::Limited]);

    expect(authorForLanguage($current, $this->english, plan: $this->plan->id))->toBe($besides);
});

it('never swaps an author who writes the language besides for another who only does, and keeps any when nobody writes it', function () {
    $dima = studioPersonaWithProfile(['languages' => [$this->russian, $this->english]])->id;
    studioPersonaWithProfile(['languages' => [$this->russian, $this->english]]);
    $boris = studioPersonaWithProfile(['languages' => [$this->russian]])->id;
    $nobody = collect(supportedLocales())->first(fn (string $code): bool => ! in_array($code, [$this->english, $this->russian], true));

    expect(authorForLanguage($dima, $this->english))->toBeNull()
        ->and(authorForLanguage($boris, $nobody))->toBeNull();
});
