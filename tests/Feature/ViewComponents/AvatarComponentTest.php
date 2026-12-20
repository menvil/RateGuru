<?php

use Illuminate\Support\Facades\Blade;

it('renders an image when src is provided', function () {
    $html = Blade::render(<<<'BLADE'
        <x-ui.avatar
            src="https://example.com/avatar.jpg"
            name="Ada Lovelace"
            size="md"
        />
    BLADE);

    expect($html)
        ->toContain('src="https://example.com/avatar.jpg"')
        ->toContain('alt="Ada Lovelace"')
        ->not->toContain('AL');
});

it('renders readable fallback initials when src is missing', function () {
    $html = Blade::render(<<<'BLADE'
        <x-ui.avatar name="Grace Hopper" size="md" />
    BLADE);

    expect($html)
        ->toContain('G')
        ->toContain('bg-gradient-to-br')
        ->toContain('text-white')
        ->not->toContain('<img');
});

it('handles nullable and blank names without empty accessible labels', function (?string $name, string $expectedLabel) {
    $html = Blade::render('<x-ui.avatar :name="$name" />', ['name' => $name]);

    expect($html)
        ->toContain('role="img"')
        ->toContain('aria-label="'.$expectedLabel.'"');
})->with([
    'null name' => [null, '?'],
    'blank name' => ['   ', '?'],
]);

it('supports sm md and lg sizes', function (string $size, string $expectedClass) {
    $html = Blade::render(<<<BLADE
        <x-ui.avatar name="Katherine Johnson" size="$size" />
    BLADE);

    expect($html)->toContain($expectedClass);
})->with([
    'sm' => ['sm', 'size-6'],
    'md' => ['md', 'size-7'],
    'lg' => ['lg', 'size-9'],
]);

it('asks for the size it is drawn at, holds its box before it loads, and loads lazily unless told not to', function (string $size, int $pixels) {
    $html = Blade::render('<x-ui.avatar :size="$size" src="/a.jpg" srcset="/a-64.jpg 64w, /a-256.jpg 256w" avif-srcset="/a-64.avif 64w, /a-256.avif 256w" name="Ivan" />', ['size' => $size]);

    expect($html)
        // On the img itself: the AVIF source carries the same sizes, and an img without them falls back to the screen's width.
        ->toMatch('/<img\b[^>]*\ssizes="'.$pixels.'px"/')
        ->toContain("width=\"{$pixels}\"")
        ->toContain("height=\"{$pixels}\"")
        ->toContain('loading="lazy"')
        // The AVIF source is chosen for the same size.
        ->toMatch('/a-256\.avif 256w"\s+sizes="'.$pixels.'px"/');

    expect(Blade::render('<x-ui.avatar src="/a.jpg" name="Ivan" loading="eager" />'))->toContain('loading="eager"')
        // Without a srcset there is nothing to choose between.
        ->not->toContain('sizes=');
})->with([
    'sm' => ['sm', 24],
    'md' => ['md', 28],
    'xl' => ['xl', 42],
    '2xl' => ['2xl', 64],
]);
