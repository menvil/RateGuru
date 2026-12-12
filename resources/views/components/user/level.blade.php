@props(['user' => null])

@php
    /*
     * A member's site level by their name (docs/architecture/engagement.md, "On
     * the site"): its number in a small pill, its name in the title and for
     * assistive technology — “Level 4 · Connoisseur”. Nothing while
     * Engagement is off on the site, for a member who hides it, for staff or
     * a Persona, a deleted account, or a member without XP yet.
     */
    $profile = $user !== null && app(\App\Support\Engagement\EngagementOnSite::class)->showsLevelOf($user) ? $user->engagementProfile : null;
    $level = $profile !== null && $profile->xp > 0 ? app(\App\Support\Engagement\SiteLevels::class)->of($profile) : null;
@endphp

@if ($level !== null)
    @php
        $named = __('engagement.level_named', ['level' => $level['level'], 'name' => $level['name']]);
    @endphp
    <span {{ $attributes->class('inline-flex shrink-0 items-center rounded-full border border-rg-accent-border bg-rg-accent-soft px-1.5 align-middle text-[11px] font-semibold leading-4 text-rg-accent') }} title="{{ $named }}" data-testid="user-level">
        <span aria-hidden="true">{{ __('engagement.level_short', ['level' => $level['level']]) }}</span>
        <span class="sr-only">{{ $named }}</span>
    </span>
@endif
