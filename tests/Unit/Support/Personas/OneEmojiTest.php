<?php

use App\Support\Personas\OneEmoji;

it('takes one emoji, however it is built', function (string $emoji) {
    expect(OneEmoji::is($emoji))->toBeTrue();
})->with([
    'shown as an emoji by default' => ['🙈'],
    'a face' => ['😏'],
    'asked to be one with U+FE0F' => ["\u{2764}\u{FE0F}"],
    'a skin tone' => ['👍🏽'],
    'joined into one' => ['😮‍💨'],
    'a family of joined people' => ['👩‍💻'],
    'a keycap' => ["1\u{FE0F}\u{20E3}"],
    'a keycap without U+FE0F' => ["#\u{20E3}"],
    'a flag' => ['🇺🇦'],
]);

it('refuses what is not one emoji', function (mixed $value) {
    expect(OneEmoji::is($value))->toBeFalse();
})->with([
    'nothing' => [''],
    'a letter' => ['a'],
    'a digit' => ['7'],
    'a space' => [' '],
    'a symbol that reads as text' => ['©'],
    'a check mark that reads as text' => ['✔'],
    'two emoji' => ['🙈🙉'],
    'an emoji and a letter' => ['🙈a'],
    'one regional indicator alone' => ["\u{1F1FA}"],
    'not a string' => [42],
    'broken UTF-8' => ["\xF0\x9F"],
]);

it('reads emoji with no PCRE emoji property, which a host linking an older PCRE refuses outright', function () {
    $properties = 'Emoji|Emoji_Presentation|Emoji_Modifier|Emoji_Modifier_Base|Emoji_Component|Extended_Pictographic|Regional_Indicator';

    $app = dirname(__DIR__, 4).'/app';
    $files = [];

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($app, FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file->getExtension() === 'php' && preg_match('/\\\\[pP]\{(?:'.$properties.')\}/', (string) file_get_contents($file->getPathname())) === 1) {
            $files[] = substr($file->getPathname(), strlen($app) + 1);
        }
    }

    expect(is_dir($app))->toBeTrue()
        ->and($files)->toBe([]);
});
