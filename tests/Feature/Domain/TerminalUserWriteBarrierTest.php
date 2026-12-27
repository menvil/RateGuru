<?php

use App\Actions\Auth\ResetPasswordAction;
use App\Actions\Auth\UpdatePasswordAction;
use App\Actions\Auth\VerifyEmailAction;
use App\Actions\Locale\ChangeLocaleAction;
use App\Actions\Posts\SavePostAction;
use App\Actions\Profile\AnonymizeUserAccountAction;
use App\Actions\Users\SetNoticeChoiceAction;
use App\Actions\Users\UpdateContentModePreferenceAction;
use App\Actions\Users\UpdateThemePreferenceAction;
use App\Enums\FeedContentMode;
use App\Enums\NoticeKind;
use App\Enums\ThemePreference;
use App\Enums\UserStatus;
use App\Exceptions\SavedPosts\CannotSavePostException;
use App\Models\Post;
use App\Models\PostSave;
use App\Models\ProjectSettings;
use App\Models\User;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\ValidationException;

/*
 * Terminal-state invariant: UserStatus::Deleted is an irreversible
 * anonymized tombstone. After anonymization commits, no stale request may
 * write mutable User state back into that row. Living sanctions
 * (Limited/Banned/Shadowbanned) keep their private/security operations.
 */

function staleThenAnonymized(): User
{
    $user = User::factory()->create();

    // Anonymization commits behind the stale instance's back.
    app(AnonymizeUserAccountAction::class)->execute(User::findOrFail($user->id));

    expect($user->isTombstoned())->toBeFalse();

    return $user;
}

it('rejects a stale password update against a tombstone without mutating it', function () {
    $stale = staleThenAnonymized();
    $tombstone = $stale->fresh();
    $passwordBefore = $tombstone->password;
    $anonymizedAt = $tombstone->anonymized_at;

    expect(fn () => app(UpdatePasswordAction::class)->execute($stale, 'new-secret-password'))
        ->toThrow(ValidationException::class);

    $after = $stale->fresh();
    expect($after->password)->toBe($passwordBefore)
        ->and($after->status)->toBe(UserStatus::Deleted)
        ->and($after->anonymized_at?->equalTo($anonymizedAt))->toBeTrue();
});

it('lets every living sanctioned account still change its password', function (string $state) {
    $user = User::factory()->{$state}()->create();
    $before = $user->password;

    app(UpdatePasswordAction::class)->execute($user, 'new-secret-password');

    expect($user->fresh()->password)->not->toBe($before);
})->with(['limited', 'banned', 'shadowbanned']);

it('rejects a stale password reset for a tombstone generically, without event or mutation', function () {
    Event::fake([PasswordReset::class]);

    // The exact race shape: the broker resolved the user BEFORE
    // anonymization committed, so its callback runs with a stale
    // Active-looking instance. Mock the broker seam to deliver exactly
    // that; the locked re-read inside the callback must see Deleted.
    $stale = User::factory()->create();
    $email = $stale->email;
    app(AnonymizeUserAccountAction::class)->execute(User::findOrFail($stale->id));

    expect($stale->isTombstoned())->toBeFalse();

    $fresh = $stale->fresh();
    $passwordBefore = $fresh->password;
    $rememberBefore = $fresh->remember_token;

    Password::shouldReceive('broker->reset')
        ->once()
        ->andReturnUsing(function (array $credentials, callable $callback) use ($stale): string {
            $callback($stale, $credentials['password']);

            return Password::PASSWORD_RESET;
        });

    try {
        app(ResetPasswordAction::class)->execute([
            'token' => 'stale-token',
            'email' => $email,
            'password' => 'brand-new-password',
        ]);
        $this->fail('Expected ValidationException.');
    } catch (ValidationException $e) {
        // Generic outcome only: nothing reveals the account was deleted.
        $message = implode(' ', $e->errors()['email'] ?? []);
        expect($message)->toBe(__(Password::INVALID_USER))
            ->and(mb_strtolower($message))->not->toContain('delet');
    }

    $after = $stale->fresh();
    expect($after->password)->toBe($passwordBefore)
        ->and($after->remember_token)->toBe($rememberBefore);
    Event::assertNotDispatched(PasswordReset::class);
});

it('performs an ordinary password reset for a living account', function () {
    Event::fake([PasswordReset::class]);

    $user = User::factory()->create();
    $token = Password::createToken($user);
    $before = $user->password;

    app(ResetPasswordAction::class)->execute([
        'token' => $token,
        'email' => $user->email,
        'password' => 'brand-new-password',
    ]);

    expect($user->fresh()->password)->not->toBe($before);
    Event::assertDispatched(PasswordReset::class);
});

it('never re-verifies email on a tombstone through a stale request', function () {
    $user = User::factory()->unverified()->create();
    $stale = User::findOrFail($user->id);

    app(AnonymizeUserAccountAction::class)->execute(User::findOrFail($user->id));

    expect(app(VerifyEmailAction::class)->execute($stale, sha1($stale->getEmailForVerification())))->toBeFalse();

    expect($user->fresh()->email_verified_at)->toBeNull();
});

it('still verifies email for living accounts and reports already-verified', function () {
    $user = User::factory()->unverified()->create();

    expect(app(VerifyEmailAction::class)->execute($user, sha1($user->getEmailForVerification())))->toBeTrue()
        ->and($user->fresh()->email_verified_at)->not->toBeNull()
        ->and(app(VerifyEmailAction::class)->execute($user->fresh(), sha1($user->getEmailForVerification())))->toBeFalse();
});

it('keeps session locale but never persists preferences to a tombstone', function () {
    $stale = staleThenAnonymized();
    $localeBefore = $stale->fresh()->locale;

    $request = Request::create('/locale', 'POST');
    $request->setLaravelSession(app('session.store'));
    $request->setUserResolver(fn () => $stale);

    app(ChangeLocaleAction::class)->execute('ru', $request);

    expect($request->session()->get('locale'))->toBe('ru')
        ->and($stale->fresh()->locale)->toBe($localeBefore);
});

it('never persists theme, content mode or notification preferences to a tombstone', function () {
    $stale = staleThenAnonymized();
    $fresh = $stale->fresh();
    $themeBefore = $fresh->theme_preference;
    $modeBefore = $fresh->content_mode;
    $noticesBefore = collect(NoticeKind::cases())->mapWithKeys(fn (NoticeKind $kind): array => [$kind->value => $fresh->wantsNotice($kind)])->all();

    app(UpdateThemePreferenceAction::class)->handle($stale, ThemePreference::Dark);
    app(UpdateContentModePreferenceAction::class)->handle($stale, FeedContentMode::Sfw);
    foreach (NoticeKind::cases() as $kind) {
        expect(app(SetNoticeChoiceAction::class)->handle($stale, $kind, ! $noticesBefore[$kind->value]))->toBeFalse();
    }

    $after = $stale->fresh();
    expect($after->theme_preference)->toBe($themeBefore)
        ->and($after->content_mode)->toBe($modeBefore)
        ->and(collect(NoticeKind::cases())->mapWithKeys(fn (NoticeKind $kind): array => [$kind->value => $after->wantsNotice($kind)])->all())->toBe($noticesBefore);
});

it('still persists preferences for living sanctioned accounts', function (string $state) {
    $user = User::factory()->{$state}()->create(['locale' => 'en']);

    app(UpdateThemePreferenceAction::class)->handle($user, ThemePreference::Dark);
    app(UpdateContentModePreferenceAction::class)->handle($user, FeedContentMode::Sfw);

    expect($user->fresh()->theme_preference)->toBe(ThemePreference::Dark->value)
        ->and($user->fresh()->content_mode)->toBe('sfw');
})->with(['limited', 'banned', 'shadowbanned']);

// ------------------------------------------------------- saved-post races

it('cannot recreate a PostSave through a stale request after anonymization', function () {
    ProjectSettings::factory()->create(['feature_flags' => ['show_saved_posts' => true]]);

    $stale = staleThenAnonymized();
    $post = Post::factory()->published()->create();

    expect(fn () => app(SavePostAction::class)->handle($stale, $post))
        ->toThrow(CannotSavePostException::class);

    expect(PostSave::query()->where('user_id', $stale->id)->count())->toBe(0);
});

it('removes saves via PR-B cleanup when the save committed first', function () {
    ProjectSettings::factory()->create(['feature_flags' => ['show_saved_posts' => true]]);

    $user = User::factory()->create();
    $post = Post::factory()->published()->create();

    app(SavePostAction::class)->handle($user, $post);
    expect(PostSave::query()->where('user_id', $user->id)->count())->toBe(1);

    app(AnonymizeUserAccountAction::class)->execute(User::findOrFail($user->id));

    // Final tombstone state: zero PostSave rows.
    expect(PostSave::query()->where('user_id', $user->id)->count())->toBe(0);
});
