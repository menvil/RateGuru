<?php

use App\Models\ProjectSettings;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Log;

/*
 * The privacy policy and the cookies page describe notifications and the
 * installed app: the project's English page gets each line in place of the
 * one it extends, as shipped before, without its content's translations; a
 * line the page says already, or that the project rewrote, stays as it is.
 */

function notificationsLegalPagesMigration(): object
{
    return require database_path('migrations/2026_12_13_100000_describe_notifications_and_the_installed_app_on_the_privacy_and_cookies_pages.php');
}

/** A page as the repository ships it now, without what it says about notifications and the installed app. */
function pageBeforeNotifications(string $page): string
{
    $content = (string) config("static-pages.defaults.{$page}.en.content");

    return match ($page) {
        'privacy' => (string) preg_replace(
            ['/\n\n\*\*Notifications\.\*\*[^\n]*\n\n\*\*The installed app\.\*\*[^\n]*/', '/\n- \*\*(To send the notifications you turned on\*\*|Push services\.\*\*|Notifications:\*\*|The installed app:\*\*)[^\n]*/', '/follows, saved posts and notifications, [^\n]*? are deleted or replaced\./'],
            ['', '', 'follows, saved posts and notifications are deleted or replaced.'],
            $content,
        ),
        'cookies' => (string) preg_replace(['/\n\nWhere the site may ask about notifications[^\n]*/', '/\n\nOn an iPhone, iPad or Mac, the app Safari adds[^\n]*/'], '', $content),
    };
}

it('describes notifications and the installed app on both pages, dropping their content’s translations and keeping the titles', function () {
    ProjectSettings::factory()->create(['static_pages' => [
        'privacy' => ['en' => ['title' => 'Privacy', 'content' => pageBeforeNotifications('privacy')], 'de' => ['title' => 'Datenschutz', 'content' => 'Übersetzt.']],
        'cookies' => ['en' => ['title' => 'Cookies', 'content' => pageBeforeNotifications('cookies')], 'de' => ['title' => 'Cookies', 'content' => 'Übersetzt.']],
        'terms' => ['en' => ['content' => 'Our terms.'], 'de' => ['content' => 'Übersetzt.']],
    ]]);

    expect(pageBeforeNotifications('privacy'))->not->toContain('push service')->not->toContain('installed app')
        ->and(pageBeforeNotifications('cookies'))->not->toContain('rg.push')->not->toContain('one-time code');

    notificationsLegalPagesMigration()->up();

    expect(ProjectSettings::query()->sole()->static_pages)->toBe([
        'privacy' => ['en' => ['title' => 'Privacy', 'content' => config('static-pages.defaults.privacy.en.content')], 'de' => ['title' => 'Datenschutz']],
        'cookies' => ['en' => ['title' => 'Cookies', 'content' => config('static-pages.defaults.cookies.en.content')], 'de' => ['title' => 'Cookies']],
        'terms' => ['en' => ['content' => 'Our terms.'], 'de' => ['content' => 'Übersetzt.']],
    ]);
});

it('adds each line only where the page still has the one it extends, and never twice', function () {
    $privacy = (string) preg_replace('/- \*\*Content rating\.\*\*[^\n]*/', '- **Content rating.** Our own words.', pageBeforeNotifications('privacy'));
    ProjectSettings::factory()->create(['static_pages' => [
        'privacy' => ['en' => ['content' => $privacy]],
        'cookies' => ['en' => ['content' => 'Our own page.'], 'de' => ['content' => 'Übersetzt.']],
    ]]);

    notificationsLegalPagesMigration()->up();
    notificationsLegalPagesMigration()->up();

    $pages = ProjectSettings::query()->sole()->static_pages;

    expect($pages['cookies'])->toBe(['en' => ['content' => 'Our own page.'], 'de' => ['content' => 'Übersetzt.']])
        ->and($pages['privacy']['en']['content'])->not->toContain('**Push services.**')
        ->and(substr_count($pages['privacy']['en']['content'], '**Notifications.**'))->toBe(1)
        ->and(substr_count($pages['privacy']['en']['content'], '- **Notifications:** '))->toBe(1)
        ->and(substr_count($pages['privacy']['en']['content'], 'To send the notifications you turned on'))->toBe(1)
        ->and($pages['privacy']['en']['content'])->toContain('the installed app\'s opens are deleted or replaced.');
});

it('leaves a line the project added to, and finds the lines of a page saved with Windows line ends', function () {
    $games = '**Games.** Your answers and results, and whether you chose to leave an email address in a game — we never send anything to an address left there. A member\'s result page shows their username.';
    ProjectSettings::factory()->create(['static_pages' => [
        'privacy' => ['en' => ['content' => str_replace($games, $games.' Results go after 30 days.', pageBeforeNotifications('privacy'))]],
        'cookies' => ['en' => ['content' => str_replace("\n", "\r\n", pageBeforeNotifications('cookies'))]],
    ]]);

    Log::spy();

    notificationsLegalPagesMigration()->up();

    $pages = ProjectSettings::query()->sole()->static_pages;

    // The text it could not place is named in the deploy's log, for the operator to write in by hand.
    Log::shouldHaveReceived('warning')->once();
    Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context): bool => $message === 'legal_pages.notifications_text_missing'
        && $context['page'] === 'privacy' && str_starts_with($games, $context['line']) && $context['how'] === 'add after'
        // It carries the text to write in by hand, as the shipped page has it.
        && str_contains((string) config('static-pages.defaults.privacy.en.content'), $games."\n\n".$context['text']));

    expect($pages['privacy']['en']['content'])->toContain($games.' Results go after 30 days.')
        ->not->toContain('**The installed app.**')
        ->toContain('**Push services.**')
        ->and(substr_count($pages['cookies']['en']['content'], 'rg.push.seen'))->toBe(1)
        ->and(substr_count($pages['cookies']['en']['content'], 'one-time code'))->toBe(1);
});

it('leaves pages that say it already, saved with Windows line ends, as they are', function () {
    $pages = [
        'privacy' => ['en' => ['content' => str_replace("\n", "\r\n", (string) config('static-pages.defaults.privacy.en.content'))], 'de' => ['content' => 'Übersetzt.']],
        'cookies' => ['en' => ['content' => str_replace("\n", "\r\n", (string) config('static-pages.defaults.cookies.en.content'))], 'de' => ['content' => 'Übersetzt.']],
    ];
    ProjectSettings::factory()->create(['static_pages' => $pages]);

    notificationsLegalPagesMigration()->up();

    expect(ProjectSettings::query()->sole()->static_pages)->toBe($pages);
});

it('leaves a project without settings, or without the pages, as it is', function () {
    notificationsLegalPagesMigration()->up();

    expect(ProjectSettings::query()->count())->toBe(0);

    ProjectSettings::factory()->create(['static_pages' => []]);
    notificationsLegalPagesMigration()->up();

    expect(ProjectSettings::query()->sole()->static_pages)->toBe([]);
});

it('says to replace a rewritten line the deploy would have replaced, with the line as shipped', function () {
    $deletion = 'You can delete your account in your profile settings at any time.';
    $page = pageBeforeNotifications('privacy');
    $line = collect(explode("\n", $page))->first(fn (string $text): bool => str_starts_with($text, $deletion));
    ProjectSettings::factory()->create(['static_pages' => ['privacy' => ['en' => ['content' => str_replace($line, $line.' We answer within a week.', $page)]]]]);
    Log::spy();

    notificationsLegalPagesMigration()->up();

    Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context): bool => $context['how'] === 'replace with'
        && str_starts_with($context['text'], $deletion)
        && str_contains((string) config('static-pages.defaults.privacy.en.content'), $context['text']));
});

it('leaves a page that would grow past what Project settings saves as it is, and says each line it would have added', function (int $over) {
    $page = pageBeforeNotifications('privacy');
    $lines = (new ReflectionClassConstant(notificationsLegalPagesMigration(), 'LINES'))->getValue()['privacy'];
    $growth = array_sum(array_map(fn (array $line): int => mb_strlen($line[1]) - mb_strlen($line[0]), $lines));
    // Padded with a letter of two bytes, so a limit counted in bytes would be caught: the page with the lines is 20,000 characters, or one more.
    $long = $page."\n\n".str_repeat('é', 20000 + $over - $growth - mb_strlen($page) - 2);
    ProjectSettings::factory()->create(['static_pages' => ['privacy' => ['en' => ['content' => $long], 'de' => ['content' => 'Übersetzt.']]]]);
    $warned = [];
    Log::listen(function (MessageLogged $logged) use (&$warned): void {
        $warned[] = $logged->context;
    });

    notificationsLegalPagesMigration()->up();

    $saved = ProjectSettings::query()->sole()->static_pages;

    if ($over === 0) {
        expect(mb_strlen($saved['privacy']['en']['content']))->toBe(20000)
            ->and($warned)->toBe([]);

        return;
    }

    expect($saved)->toBe(['privacy' => ['en' => ['content' => $long], 'de' => ['content' => 'Übersetzt.']]])
        ->and(array_column($warned, 'reason'))->toBe(array_fill(0, count($lines), 'too_long'))
        ->and(array_column($warned, 'line'))->toBe(array_map(fn (array $line): string => mb_substr($line[0], 0, 80), $lines))
        ->and(str_contains($warned[0]['fix'], '20,000'))->toBeTrue();
})->with(['exactly the limit' => 0, 'one character over' => 1]);
