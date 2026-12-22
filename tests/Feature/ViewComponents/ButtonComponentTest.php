<?php

use App\Support\View\ButtonLook;
use Illuminate\Support\Facades\Blade;

it('renders a UI button with slot content', function () {
    $html = Blade::render('<x-ui.button>Upload</x-ui.button>');

    expect($html)
        ->toContain('Upload')
        ->toContain('bg-rg-accent')
        ->toContain('text-rg-onAccent');
});

it('renders supported button options', function () {
    $html = Blade::render('<x-ui.button variant="danger" size="lg" type="submit" disabled full-width>Delete</x-ui.button>');

    expect($html)
        ->toContain('Delete')
        ->toContain('type="submit"')
        ->toMatch('/\sdisabled(?=[\s>])/')
        ->toContain('bg-[rgba(239,68,68,0.12)]')
        ->toContain('w-full');
});

it('looks as ButtonLook says, by its variant and size, an unknown one as the usual', function () {
    expect(Blade::render('<x-ui.button variant="secondary" size="sm" class="mt-1">Go</x-ui.button>'))
        ->toContain('class="'.ButtonLook::classes('secondary', 'sm').' mt-1"')
        ->and(ButtonLook::classes('no-such', 'no-such'))->toBe(ButtonLook::classes('primary', 'md'))
        ->and(ButtonLook::classes(fullWidth: true, elevated: true))->toContain(' w-full')->toContain(' shadow-rgUpload');
});

it('renders the danger button with pointer cursor', function () {
    $html = Blade::render('<x-danger-button>Delete Account</x-danger-button>');

    expect($html)
        ->toContain('Delete Account')
        ->toContain('cursor-pointer');
});
