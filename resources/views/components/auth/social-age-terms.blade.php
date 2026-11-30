{{--
    What continuing with Google or Facebook confirms, beside their buttons:
    signing in that way can make an account, so it confirms 18 or older and
    accepts the terms and the privacy policy, as the email form's box does
    (RegisterSocialUserAction records it). Each link opens in a new tab.
--}}
@props([
    'linkClass' => 'font-semibold text-rg-text2 underline underline-offset-2 hover:text-rg-text',
    'testid' => 'social-age-terms',
])

@php
    $link = fn (string $route, string $text): string => '<a href="'.e(route($route)).'" target="_blank" rel="noopener" class="'.e($linkClass).'">'.e($text).'</a>';
@endphp

<p {{ $attributes }} data-testid="{{ $testid }}">{!! __('auth.social.age_terms', ['terms' => $link('pages.terms', __('auth.register.terms_link')), 'privacy' => $link('pages.privacy', __('auth.register.privacy_link'))]) !!}</p>
