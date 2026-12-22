<?php

use App\Support\View\ButtonLook;

it('core ui components use theme token classes', function (string $path) {
    expect(file_exists(resource_path($path)))->toBeTrue();
    expect(file_get_contents(resource_path($path)))->toContain('rg-');
})->with([
    'views/components/ui/card.blade.php',
    'views/components/ui/input.blade.php',
    'views/components/ui/textarea.blade.php',
    'views/components/ui/modal.blade.php',
    'views/components/ui/drawer.blade.php',
    'views/components/ui/skeleton.blade.php',
    'views/components/ui/empty-state.blade.php',
    'views/components/ui/error-message.blade.php',
    'views/components/ui/badge.blade.php',
]);

it('core button component does not use raw background colors', function () {
    // The button's look is ButtonLook's, which a list of many buttons draws its own with too.
    $looks = array_map(fn (string $variant): string => ButtonLook::classes($variant), ['primary', 'secondary', 'ghost', 'danger']);

    foreach ([file_get_contents(resource_path('views/components/ui/button.blade.php')), ...$looks] as $content) {
        expect($content)->not->toContain('bg-white')
            ->not->toContain('bg-black')
            ->not->toContain('bg-gray-')
            ->not->toContain('bg-zinc-');
    }

    // What a variant adds to the look they share is in the theme's colours.
    foreach (['primary', 'secondary', 'ghost'] as $variant) {
        $own = array_diff(explode(' ', ButtonLook::classes($variant)), explode(' ', ButtonLook::classes('danger')));

        expect(implode(' ', $own))->toContain('text-rg-');
    }
});

it('core card component does not use raw background colors', function () {
    $content = file_get_contents(resource_path('views/components/ui/card.blade.php'));

    expect($content)->not->toContain('bg-white');
    expect($content)->not->toContain('bg-black');
    expect($content)->not->toContain('bg-gray-');
    expect($content)->not->toContain('bg-zinc-');
});

it('core input component does not use raw background colors', function () {
    $content = file_get_contents(resource_path('views/components/ui/input.blade.php'));

    expect($content)->not->toContain('bg-white');
    expect($content)->not->toContain('bg-black');
});
