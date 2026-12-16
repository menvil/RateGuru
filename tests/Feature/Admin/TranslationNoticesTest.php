<?php

use App\Actions\Translations\AnswerSiteTextQuestionAction;
use App\Actions\Translations\AskAboutSiteTextAction;
use App\Actions\Translations\DecideSiteTextSuggestionAction;
use App\Actions\Translations\RevertSiteTextSuggestionAction;
use App\Actions\Translations\SettleSiteTextSuggestionsAction;
use App\Actions\Translations\SuggestSiteTextChangeAction;
use App\Enums\SiteTextSuggestionStatus;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Livewire\Admin\TranslationNotices;
use App\Livewire\Notifications\NotificationBell;
use App\Models\ProjectSettings;
use App\Models\SiteTextSuggestion;
use App\Models\User;
use App\Notifications\PostApprovedNotification;
use App\Notifications\SiteTextReviewNotice;
use App\Support\Translations\SiteTextReviewNotifier;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;

/**
 * Translation notices: a translator is told, in the admin panel, what became
 * of their suggestions and questions — accepted, not accepted, answered, on
 * the site — and never in the site's own bell.
 */
beforeEach(function () {
    ProjectSettings::factory()->create();
});

function noticesOf(User $user): array
{
    return $user->notifications()->where('type', SiteTextReviewNotice::class)->get()->map(fn ($notice): string => $notice->data['event'])->all();
}

it('tells a translator their suggestion was accepted, not accepted, answered, and on the site', function () {
    $translator = User::factory()->translator()->create();
    $admin = User::factory()->admin()->create();
    $accepted = suggestFor($translator, 'ui.nav.hot', 'bg', 'translation', 'Актуални');
    app(DecideSiteTextSuggestionAction::class)->accept($admin, $accepted->id);
    $rejected = app(SuggestSiteTextChangeAction::class)->handle($translator, 'ui.nav.top', 'bg', 'translation', 'Върхът', null, siteText('ui.nav.top', 'bg')->fingerprint());
    app(DecideSiteTextSuggestionAction::class)->reject($admin, $rejected->id, 'One word.');
    $question = app(AskAboutSiteTextAction::class)->handle($translator, 'ui.nav.new', 'bg', 'Newest or new?', siteText('ui.nav.new', 'bg')->fingerprint());
    app(AnswerSiteTextQuestionAction::class)->handle($admin, $question->id, 'Newest.');
    // As if a release had brought it.
    SiteTextSuggestion::query()->whereKey($accepted->id)->update(['accepted' => trans('ui.nav.hot', [], 'bg'), 'current' => 'Горещи']);
    app(SettleSiteTextSuggestionsAction::class)->handle();

    expect(noticesOf($translator))->toEqualCanonicalizing(['accepted', 'rejected', 'answered', 'live'])
        ->and($translator->notifications()->where('data->event', 'rejected')->sole()->data['reason'])->toBe('One word.')
        ->and(noticesOf($admin))->toBe([]);
});

it('tells nobody of a decision rolled back, of their own decision, or once they no longer translate', function () {
    $translator = User::factory()->translator()->create();
    $admin = User::factory()->admin()->create();

    $suggestion = suggestFor($translator, 'ui.nav.hot', 'bg', 'translation', 'Актуални');

    try {
        DB::transaction(function () use ($suggestion, $admin): void {
            app(DecideSiteTextSuggestionAction::class)->accept($admin, $suggestion->id);

            throw new RuntimeException('Something after it failed.');
        });
    } catch (RuntimeException) {
    }

    $own = app(SuggestSiteTextChangeAction::class)->handle($admin, 'ui.nav.new', 'bg', 'translation', 'Нови', null, siteText('ui.nav.new', 'bg')->fingerprint());
    app(DecideSiteTextSuggestionAction::class)->accept($admin, $own->id);

    $former = User::factory()->translator()->create();
    $suggestion = app(SuggestSiteTextChangeAction::class)->handle($former, 'ui.nav.top', 'bg', 'translation', 'Върхът', null, siteText('ui.nav.top', 'bg')->fingerprint());
    $former->update(['role' => UserRole::User]);
    app(DecideSiteTextSuggestionAction::class)->reject($admin, $suggestion->id, 'No.');

    expect(noticesOf($translator))->toBe([])
        ->and(noticesOf($admin))->toBe([])
        ->and(noticesOf($former))->toBe([]);
});

it('shows a translator\'s notices in the panel\'s bell, read once the list is opened, and never in the site\'s', function () {
    $translator = User::factory()->translator()->create();
    app(DecideSiteTextSuggestionAction::class)->reject(User::factory()->admin()->create(), suggestFor($translator, 'ui.nav.hot', 'bg', 'translation', 'Актуални')->id, 'One word.');
    $this->actingAs($translator);

    $bell = Livewire::test(TranslationNotices::class);

    expect($bell->html())->toContain('Translation notices, 1 not read');

    $bell->call('openNotices');

    expect($bell->html())->toContain('Your suggestion for ui.nav.hot (Bulgarian) was not accepted.')->toContain('One word.')->toContain('Open the line')
        ->and($translator->unreadNotifications()->count())->toBe(0)
        ->and(Livewire::test(NotificationBell::class)->get('notifications'))->toHaveCount(0);
});

it('draws no bell for anyone who does not translate', function () {
    $this->actingAs(User::factory()->moderator()->create());

    expect(Livewire::test(TranslationNotices::class)->html())->not->toContain('Translation notices');
});

it('draws the bell for an administrator only once there is a notice for them', function () {
    $admin = User::factory()->admin()->create();
    $this->actingAs($admin);

    expect(Livewire::test(TranslationNotices::class)->html())->not->toContain('Translation notices')
        ->and(Livewire::test(TranslationNotices::class)->html())->not->toContain('<button');

    $admin->notify(new SiteTextReviewNotice(SiteTextSuggestion::factory()->create(['author_id' => $admin->id]), SiteTextReviewNotice::REJECTED));

    expect(Livewire::test(TranslationNotices::class)->html())->toContain('Translation notices');
});

it('takes back an acceptance\'s notice when the acceptance is taken back, and tells of one replaced by another change', function () {
    $admin = User::factory()->admin()->create();
    $first = User::factory()->translator()->create();
    $second = User::factory()->translator()->create();
    $accepted = suggestFor($first, 'ui.nav.hot', 'bg', 'translation', 'Актуални');
    app(DecideSiteTextSuggestionAction::class)->accept($admin, $accepted->id);
    app(DecideSiteTextSuggestionAction::class)->reopen($admin, $accepted->id);

    expect(noticesOf($first))->toBe([]);

    app(DecideSiteTextSuggestionAction::class)->accept($admin, $accepted->id);
    app(DecideSiteTextSuggestionAction::class)->accept($admin, suggestFor($second, 'ui.nav.hot', 'bg', 'translation', 'Горещи')->id);

    expect(noticesOf($first))->toEqualCanonicalizing(['accepted', 'replaced'])
        ->and(noticesOf($second))->toBe(['accepted']);
});

it('tells a translator their change on the site was taken back, and an administrator nothing of a revert of their own', function () {
    $admin = User::factory()->admin()->create();
    $translator = User::factory()->translator()->create();
    $live = SiteTextSuggestion::factory()->create(['author_id' => $translator->id, 'status' => SiteTextSuggestionStatus::Live, 'current' => 'Горещи', 'accepted' => trans('ui.nav.hot', [], 'bg'), 'english' => trans('ui.nav.hot', [], 'en'), 'closed_at' => now(), 'decided_by' => $admin->id]);

    $back = app(RevertSiteTextSuggestionAction::class)->handle($admin, $live->id);
    // As if a release had brought the revert.
    SiteTextSuggestion::query()->whereKey($back->id)->update(['current' => 'Something it never read', 'accepted' => trans('ui.nav.hot', [], 'bg')]);
    app(SettleSiteTextSuggestionsAction::class)->handle();

    expect(noticesOf($translator))->toBe(['reverted'])
        ->and(noticesOf($admin))->toBe([]);
});

it('marks the notices an opening read as new, once, and reads only the viewer\'s own of this kind', function () {
    $translator = User::factory()->translator()->create();
    $other = User::factory()->translator()->create();
    $admin = User::factory()->admin()->create();
    app(DecideSiteTextSuggestionAction::class)->accept($admin, suggestFor($translator, 'ui.nav.hot', 'bg', 'translation', 'Актуални')->id);
    app(DecideSiteTextSuggestionAction::class)->accept($admin, suggestFor($other, 'ui.nav.top', 'bg', 'translation', 'Върхът')->id);
    $translator->notifications()->create(['id' => (string) Str::uuid(), 'type' => PostApprovedNotification::class, 'data' => ['message_key' => 'ui.notifications.messages.post_approved', 'message_params' => []]]);
    $this->actingAs($translator);

    // The site's bell leaves it out even while it is not read.
    expect(Livewire::test(NotificationBell::class)->get('notifications')->pluck('type')->all())->toBe([PostApprovedNotification::class]);

    $bell = Livewire::test(TranslationNotices::class)->call('openNotices');

    expect($bell->html())->toContain('rg-admin-translation-notices__item--unread')
        ->and($other->unreadNotifications()->count())->toBe(1)
        ->and($translator->unreadNotifications()->pluck('type')->all())->toBe([PostApprovedNotification::class]);

    $again = Livewire::test(TranslationNotices::class)->call('openNotices');

    expect($again->html())->not->toContain('rg-admin-translation-notices__item--unread')->toContain('was accepted. It comes with a release.');
});

it('names a question and an English suggestion as such, each leading to its line', function () {
    $translator = User::factory()->translator()->create();
    $admin = User::factory()->admin()->create();
    app(AnswerSiteTextQuestionAction::class)->handle($admin, askAbout($translator, 'ui.nav.new', 'bg', 'Newest?')->id, 'Yes, the newest.');
    app(DecideSiteTextSuggestionAction::class)->accept($admin, suggestFor($translator, 'ui.nav.hot', 'bg', 'english', 'Trending')->id);
    $this->actingAs($translator);

    $html = Livewire::test(TranslationNotices::class)->call('openNotices')->html();

    expect($html)->toContain('Your question about ui.nav.new (Bulgarian) was answered.')->toContain('Yes, the newest.')
        ->and($html)->toContain('Your English suggestion for ui.nav.hot was accepted.')
        ->and($html)->toContain('key=ui.nav.new');
});

it('opens nothing for someone who does not translate', function () {
    $this->actingAs(User::factory()->moderator()->create());

    Livewire::test(TranslationNotices::class)->call('openNotices')->assertSet('open', false);
});

it('reads the newest notices the list shows, in one order when they came at the same moment, and the rest on the next opening', function () {
    $translator = User::factory()->translator()->create();
    $suggestion = SiteTextSuggestion::factory()->create(['author_id' => $translator->id]);
    $ids = array_map(fn (int $n): string => sprintf('00000000-0000-4000-8000-%012d', $n), range(1, 21));

    foreach ($ids as $id) {
        $translator->notifications()->create(['id' => $id, 'type' => SiteTextReviewNotice::class, 'data' => (new SiteTextReviewNotice($suggestion, SiteTextReviewNotice::REJECTED))->toArray($translator)]);
    }

    // All at the same moment: the order is the ids', newest first.
    DatabaseNotification::query()->update(['created_at' => now()->subMinute(), 'updated_at' => now()->subMinute()]);
    $this->actingAs($translator);

    $first = Livewire::test(TranslationNotices::class)->call('openNotices');

    expect($first->get('justRead'))->toBe(array_reverse(array_slice($ids, 1)))
        ->and(array_column($first->viewData('notices'), 'id'))->toBe(array_reverse(array_slice($ids, 1)))
        ->and($translator->unreadNotifications()->pluck('id')->all())->toBe([$ids[0]]);

    $again = Livewire::test(TranslationNotices::class)->call('openNotices');

    // The one left first, as read now; then the newest others, as many as the list shows.
    expect($again->get('justRead'))->toBe([$ids[0]])
        ->and(array_column($again->viewData('notices'), 'id'))->toBe([$ids[0], ...array_reverse(array_slice($ids, 2))])
        ->and($translator->unreadNotifications()->count())->toBe(0);
});

it('asks a translator\'s unread count once a render, and an administrator without notices only whether there is one', function () {
    $notices = function (): array {
        DB::flushQueryLog();
        Livewire::test(TranslationNotices::class);

        return collect(DB::getQueryLog())->pluck('query')->filter(fn (string $query): bool => preg_match('/from [`"]notifications[`"]/', $query) === 1)->values()->all();
    };
    DB::enableQueryLog();

    $this->actingAs(User::factory()->translator()->create());
    $translator = $notices();

    $this->actingAs(User::factory()->admin()->create());
    $admin = $notices();

    expect($translator)->toHaveCount(1)
        ->and($translator[0])->toContain('count(*)')
        ->and($admin)->toHaveCount(1)
        ->and($admin[0])->toContain('exists');
});

it('tells of a decision only while it is the one made: undone and made again otherwise meanwhile, the old notice is not written', function () {
    $translator = User::factory()->translator()->create();
    $admin = User::factory()->admin()->create();
    $suggestion = SiteTextSuggestion::factory()->create(['author_id' => $translator->id, 'status' => SiteTextSuggestionStatus::Accepted, 'accepted' => 'Актуални', 'decided_by' => $admin->id, 'decided_at' => now()]);

    DB::transaction(function () use ($suggestion, $admin): void {
        app(SiteTextReviewNotifier::class)->tell($suggestion, SiteTextReviewNotice::ACCEPTED, $admin->id);
        // Another administrator took it back and accepted it edited before the notice was written.
        SiteTextSuggestion::query()->whereKey($suggestion->id)->update(['accepted' => 'Горещи']);
    });

    expect($translator->notifications()->count())->toBe(0);

    app(SiteTextReviewNotifier::class)->tell($suggestion->fresh(), SiteTextReviewNotice::ACCEPTED, $admin->id);

    expect($translator->notifications()->count())->toBe(1);
});

it('tells of one decision once, however many times it is told', function () {
    $translator = User::factory()->translator()->create();
    $admin = User::factory()->admin()->create();
    $suggestion = SiteTextSuggestion::factory()->create(['author_id' => $translator->id, 'status' => SiteTextSuggestionStatus::Accepted, 'accepted' => 'Актуални', 'decided_by' => $admin->id, 'decided_at' => now()]);

    // An acceptance undone and made again the same within one second: both its tellings find it standing.
    app(SiteTextReviewNotifier::class)->tell($suggestion, SiteTextReviewNotice::ACCEPTED, $admin->id);
    app(SiteTextReviewNotifier::class)->tell($suggestion, SiteTextReviewNotice::ACCEPTED, $admin->id);

    expect($translator->notifications()->count())->toBe(1);
});

it('writes no notice to an account closed between the decision and the notice', function () {
    $translator = User::factory()->translator()->create();
    $admin = User::factory()->admin()->create();
    $suggestion = SiteTextSuggestion::factory()->create(['author_id' => $translator->id, 'status' => SiteTextSuggestionStatus::Rejected, 'reason' => 'No.', 'decided_by' => $admin->id, 'decided_at' => now()]);

    DB::transaction(function () use ($suggestion, $admin, $translator): void {
        app(SiteTextReviewNotifier::class)->tell($suggestion, SiteTextReviewNotice::REJECTED, $admin->id);
        // The account is closed before the notice is written.
        User::query()->whereKey($translator->id)->update(['status' => UserStatus::Deleted]);
    });

    expect(DatabaseNotification::query()->count())->toBe(0);
});

it('leaves a Translation notice unread when the site\'s bell is asked to read it', function () {
    $translator = User::factory()->translator()->create();
    $translator->notify(new SiteTextReviewNotice(SiteTextSuggestion::factory()->create(['author_id' => $translator->id]), SiteTextReviewNotice::REJECTED));
    $this->actingAs($translator);

    Livewire::test(NotificationBell::class)->call('markAsRead', $translator->notifications()->sole()->id);

    expect($translator->unreadNotifications()->count())->toBe(1);
});

it('tells of a replacement only while the change that replaced it is still the one that closed it', function () {
    $translator = User::factory()->translator()->create();
    $admin = User::factory()->admin()->create();
    $line = ['key' => 'ui.nav.hot', 'locale' => 'bg'];
    $by = SiteTextSuggestion::factory()->create([...$line, 'status' => SiteTextSuggestionStatus::Accepted, 'accepted' => 'Горещи', 'decided_by' => $admin->id, 'decided_at' => now()]);
    $other = SiteTextSuggestion::factory()->create([...$line, 'status' => SiteTextSuggestionStatus::Accepted, 'accepted' => 'Нови', 'decided_by' => $admin->id, 'decided_at' => now()]);
    $replaced = SiteTextSuggestion::factory()->create([...$line, 'author_id' => $translator->id, 'status' => SiteTextSuggestionStatus::Superseded, 'superseded_by' => $by->id, 'accepted' => 'Актуални', 'decided_by' => $admin->id, 'decided_at' => now(), 'closed_at' => now()]);

    DB::transaction(function () use ($replaced, $admin, $by, $other): void {
        app(SiteTextReviewNotifier::class)->tell($replaced, SiteTextReviewNotice::REPLACED, $admin->id, $by);
        // Undone and closed by another change before the notice was written.
        SiteTextSuggestion::query()->whereKey($replaced->id)->update(['superseded_by' => $other->id]);
    });

    expect($translator->notifications()->count())->toBe(0);

    app(SiteTextReviewNotifier::class)->tell($replaced->fresh(), SiteTextReviewNotice::REPLACED, $admin->id, $other);

    expect($translator->notifications()->count())->toBe(1);
});

it('still tells of a replacement when the change that replaced it was replaced in turn before the notice', function () {
    $translator = User::factory()->translator()->create();
    $admin = User::factory()->admin()->create();
    $line = ['key' => 'ui.nav.hot', 'locale' => 'bg'];
    $by = SiteTextSuggestion::factory()->create([...$line, 'status' => SiteTextSuggestionStatus::Accepted, 'accepted' => 'Горещи', 'decided_by' => $admin->id, 'decided_at' => now()]);
    $next = SiteTextSuggestion::factory()->create([...$line, 'status' => SiteTextSuggestionStatus::Accepted, 'accepted' => 'Нови', 'decided_by' => $admin->id, 'decided_at' => now()]);
    $replaced = SiteTextSuggestion::factory()->create([...$line, 'author_id' => $translator->id, 'status' => SiteTextSuggestionStatus::Superseded, 'superseded_by' => $by->id, 'accepted' => 'Актуални', 'decided_by' => $admin->id, 'decided_at' => now(), 'closed_at' => now()]);

    DB::transaction(function () use ($replaced, $admin, $by, $next): void {
        app(SiteTextReviewNotifier::class)->tell($replaced, SiteTextReviewNotice::REPLACED, $admin->id, $by);
        SiteTextSuggestion::query()->whereKey($by->id)->update(['status' => SiteTextSuggestionStatus::Superseded, 'superseded_by' => $next->id, 'closed_at' => now()]);
    });

    expect($translator->notifications()->where('data->event', SiteTextReviewNotice::REPLACED)->count())->toBe(1);
});
