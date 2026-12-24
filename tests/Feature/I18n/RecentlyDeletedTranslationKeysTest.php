<?php

use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Lang;

it('exposes recently-deleted keys in every locale', function (string $locale) {
    foreach ([
        'ui.recently_deleted.title',
        'ui.recently_deleted.description',
        'ui.recently_deleted.empty_title',
        'ui.recently_deleted.empty_description',
        'ui.recently_deleted.deleted_on',
        'ui.recently_deleted.expired',
        'ui.recently_deleted.restore',
        'ui.recently_deleted.restored',
        'ui.recently_deleted.unavailable',
    ] as $key) {
        expect(Lang::hasForLocale($key, $locale))->toBeTrue("Missing {$key} for {$locale}");
    }
})->with(representativeLocales());

it('pluralizes russian days-left correctly across teen and composite counts', function () {
    App::setLocale('ru');

    $line = fn (int $count): string => trans_choice('ui.recently_deleted.days_left', $count, [
        'count' => $count,
        'date' => '1 Jan 2027',
    ]);

    // Russian one|few|many rules: 21 -> день, 22 -> дня, 25 -> дней,
    // and the teens (11/12) always take the many form. The zero state is
    // its own key so no explicit {0} shifts the positional indexes.
    expect(__('ui.recently_deleted.less_than_day', ['date' => '1 Jan 2027']))->toContain('меньше суток')
        ->and($line(1))->toContain('1 день')
        ->and($line(3))->toContain('3 дня')
        ->and($line(5))->toContain('5 дней')
        ->and($line(11))->toContain('11 дней')
        ->and($line(12))->toContain('12 дней')
        ->and($line(21))->toContain('21 день')
        ->and($line(22))->toContain('22 дня')
        ->and($line(25))->toContain('25 дней');
});

it('pluralizes english and bulgarian days-left for singular and plural counts', function (string $locale, string $one, string $many) {
    App::setLocale($locale);

    $line = fn (int $count): string => trans_choice('ui.recently_deleted.days_left', $count, [
        'count' => $count,
        'date' => '1 Jan 2027',
    ]);

    expect($line(1))->toContain($one)
        ->and($line(21))->toContain($many);
})->with([
    'en' => ['en', '1 day left', '21 days left'],
    'bg' => ['bg', '1 ден', '21 дни'],
]);

it('says within how many days a post can be restored in the form the number takes after "within"', function (string $locale, int $days, string $within) {
    App::setLocale($locale);

    foreach (['ui.post.delete_confirm_description', 'ui.recently_deleted.description'] as $line) {
        expect(trans_choice($line, $days, ['days' => $days]))->toContain($within);
    }
})->with([
    'one in English' => ['en', 1, 'for 1 day'],
    'the days a post is kept, in English' => ['en', 21, 'for 21 days'],
    'the days a post is kept, in Russian' => ['ru', 21, 'течение 21 дня'],
    'two in Russian' => ['ru', 22, 'течение 22 дней'],
    'eleven in Russian' => ['ru', 11, 'течение 11 дней'],
]);
