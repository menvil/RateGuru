{{--
    The box every email sign-up form asks to be ticked: 18 or older, and the
    terms and the privacy policy accepted — each opened in a new tab, so the
    form keeps what was typed. RegisterUserRequest refuses a sign-up without
    it. The class names are the surface's own: the auth panel's or a game's.
    The box draws no focus ring on a click, as x-ui.checkbox does, but one
    from the keyboard (focus-visible), as a required field must show where
    the keyboard is; it sits level with the first line of its text.
--}}
@props([
    'id',
    'checked' => false,
    'labelClass' => 'text-sm text-rg-text2',
    'linkClass' => 'font-semibold text-rg-accent2 underline underline-offset-2 hover:text-rg-accent',
    'testid' => 'age-terms',
    // An expression that makes the box required only on its own step of a form that has several (a game's sign-up).
    'requiredWhen' => null,
    // The id of the message saying why the box was refused, while one shows: the box reads it as its description.
    'error' => null,
])

@php
    $link = fn (string $route, string $text): string => '<a href="'.e(route($route)).'" target="_blank" rel="noopener" class="'.e($linkClass).'">'.e($text).'</a>';
@endphp

<label for="{{ $id }}" {{ $attributes->class(['flex items-start gap-2']) }} data-testid="{{ $testid }}">
    <input type="checkbox" id="{{ $id }}" name="age_terms" value="1" @if ($requiredWhen === null) required @else x-bind:required="{{ $requiredWhen }}" @endif @checked($checked) @if ($error !== null) aria-invalid="true" aria-describedby="{{ $error }}" @endif class="mt-0.5 size-4 shrink-0 rounded border-rg-border2 bg-rg-card text-rg-accent checked:border-rg-accent checked:bg-rg-accent focus:outline-none focus:ring-0 focus:ring-offset-0 focus-visible:ring-2 focus-visible:ring-rg-accent focus-visible:ring-offset-2 focus-visible:ring-offset-rg-bg" data-testid="{{ $testid }}-box">
    <span class="{{ $labelClass }}">{!! __('auth.register.age_terms', ['terms' => $link('pages.terms', __('auth.register.terms_link')), 'privacy' => $link('pages.privacy', __('auth.register.privacy_link'))]) !!}</span>
</label>
