<?php

use App\Actions\Studio\SetStudioPlanLanguageAction;
use App\Enums\StudioPlanStatus;
use App\Exceptions\Studio\CannotManageStudioPlanException;
use App\Models\StudioPlan;
use App\Models\User;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;

/**
 * The post's language saved on its own the moment it is chosen: only the
 * language and the version change, against the version the editor holds; a
 * boost, a plan past its Draft, one changed meanwhile or a language the site
 * is not installed with is refused, and a plan in that language already is
 * left as it is.
 */
beforeEach(function () {
    Queue::fake();
    $this->admin = User::factory()->admin()->create();
    [$this->language] = array_values(array_diff(supportedLocales(), [config('locales.default')]));
});

it('saves the language alone, raising the version, the caller\'s plan with it', function () {
    $plan = StudioPlan::factory()->create(['title' => 'Saved title', 'description' => 'Saved description.']);
    $before = $plan->fresh()->only(['title', 'description', 'author_user_id', 'category_id', 'tag_ids', 'publication_mode', 'image_asset_id']);

    expect(app(SetStudioPlanLanguageAction::class)->handle($this->admin, $plan, $this->language, 1))->toBeTrue()
        ->and($plan)->language->toBe($this->language)->lock_version->toBe(2)
        ->and($plan->fresh())->language->toBe($this->language)->lock_version->toBe(2)
        ->and($plan->fresh()->only(array_keys($before)))->toEqual($before);
});

it('writes nothing for a plan in that language already, whatever version it is at: nothing written over is no conflict', function () {
    $plan = StudioPlan::factory()->create(['language' => $this->language]);

    expect(app(SetStudioPlanLanguageAction::class)->handle($this->admin, $plan, $this->language, 1))->toBeFalse()
        ->and($plan->fresh()->lock_version)->toBe(1);

    $plan->forceFill(['lock_version' => 3])->save();

    expect(app(SetStudioPlanLanguageAction::class)->handle($this->admin, $plan, $this->language, 1))->toBeFalse()
        ->and($plan->fresh()->lock_version)->toBe(3);
});

it('brings the caller\'s plan up to date when it writes nothing, so a save made meanwhile is seen', function () {
    $plan = StudioPlan::factory()->create(['language' => $this->language, 'title' => 'As loaded']);
    StudioPlan::query()->whereKey($plan->id)->update(['lock_version' => 4, 'title' => 'Saved meanwhile']);

    expect(app(SetStudioPlanLanguageAction::class)->handle($this->admin, $plan, $this->language, 1))->toBeFalse()
        ->and($plan)->lock_version->toBe(4)->title->toBe('Saved meanwhile');
});

it('refuses a plan changed, closed or gone meanwhile, an administrator who may not, and a boost', function (Closure $make, string $refusal) {
    [$plan, $admin, $version] = $make($this->admin);

    $thrown = null;

    try {
        app(SetStudioPlanLanguageAction::class)->handle($admin, $plan, $this->language, $version);
    } catch (CannotManageStudioPlanException $exception) {
        $thrown = $exception;
    }

    expect($thrown)->not->toBeNull()
        ->and(match ($refusal) {
            'stale' => $thrown->isStale(),
            'closed' => $thrown->isNotDraft(),
            'gone' => $thrown->isGone(),
            'not allowed' => $thrown->isNotAllowed(),
            default => ! $thrown->isStale() && ! $thrown->isNotDraft() && ! $thrown->isGone() && ! $thrown->isNotAllowed(),
        })->toBeTrue();

    expect(StudioPlan::query()->whereKey($plan->id)->value('language'))->not->toBe($this->language);
})->with([
    'saved by somebody else since' => [fn (User $admin): array => [StudioPlan::factory()->create(['lock_version' => 2]), $admin, 1], 'stale'],
    'approved since' => [fn (User $admin): array => [StudioPlan::factory()->create(['status' => StudioPlanStatus::Approved]), $admin, 1], 'closed'],
    'deleted since' => [function (User $admin): array {
        $plan = StudioPlan::factory()->create();
        StudioPlan::query()->whereKey($plan->id)->delete();

        return [$plan, $admin, 1];
    }, 'gone'],
    'a moderator' => [fn (): array => [StudioPlan::factory()->create(), User::factory()->moderator()->create(), 1], 'not allowed'],
    'comments for a published post' => [fn (User $admin): array => [studioBoostOf(memberPublishedPost('2026-12-01 00:00:00')), $admin, 1], 'boost'],
]);

it('refuses a language the site is not installed with, as the editor\'s language field', function () {
    $plan = StudioPlan::factory()->create();

    expect(fn () => app(SetStudioPlanLanguageAction::class)->handle($this->admin, $plan, unsupportedLocale(), 1))
        ->toThrow(fn (ValidationException $exception) => expect($exception->errors())->toBe(['language' => ['Choose the post’s language from the list.']]));

    expect($plan->fresh())->language->toBe(config('locales.default'))->lock_version->toBe(1);
});
