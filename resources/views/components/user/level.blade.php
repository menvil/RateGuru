@props(['user' => null])

@php
    /*
     * A member's site level and title by their name (docs/architecture/
     * engagement.md, "On the site", "Titles"): the level's number in a small
     * pill, its name in the title and for assistive technology — “Level 4 ·
     * Connoisseur” — and the title they chose to show, in their reader's
     * language. Nothing while Engagement is off on the site, for staff or a
     * Persona, a deleted account; no level for a member who hides it or has no
     * XP yet, no title for one who shows none or whose title is no longer active.
     */
    $onSite = app(\App\Support\Engagement\EngagementOnSite::class);
    $profile = $user !== null && $onSite->showsLevelOf($user) ? $user->engagementProfile : null;
    $level = $profile !== null && $profile->xp > 0 ? app(\App\Support\Engagement\SiteLevels::class)->of($profile) : null;
    $title = $user !== null && $user->shown_title_id !== null && $onSite->isForMember($user) ? $user->shownTitle : null;
    $titleName = $title?->status === \App\Models\EngagementTitle::ACTIVE ? \App\Support\Translations\TranslatableField::resolve($title->name_translations, $title->name) : null;
@endphp

@if ($level !== null)
    @php
        $named = __('engagement.level_named', ['level' => $level['level'], 'name' => $level['name']]);
    @endphp
    <span {{ $attributes->class('inline-flex shrink-0 items-center rounded-full border border-rg-accentBorder bg-rg-accentSoft px-1.5 align-middle text-[11px] font-semibold leading-4 text-rg-accent') }} title="{{ $named }}" data-testid="user-level">
        <span aria-hidden="true">{{ __('engagement.level_short', ['level' => $level['level']]) }}</span>
        <span class="sr-only">{{ $named }}</span>
    </span>
@endif
@if ($titleName !== null)
    <span class="inline-flex min-w-0 shrink items-center gap-0.5 rounded-full border border-rg-border bg-rg-card2 px-1.5 align-middle text-[11px] font-semibold leading-4 text-rg-text2" title="{{ __('engagement.title_named', ['name' => $titleName]) }}" data-testid="user-title">
        <svg aria-hidden="true" class="h-3 w-3 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M11.562 3.266a.5.5 0 0 1 .876 0L15.39 8.87a1 1 0 0 0 1.516.294L21.183 5.5a.5.5 0 0 1 .798.519l-2.834 10.246a1 1 0 0 1-.956.734H5.81a1 1 0 0 1-.957-.734L2.02 6.02a.5.5 0 0 1 .798-.519l4.276 3.664a1 1 0 0 0 1.516-.294z"/><path d="M5 21h14"/></svg>
        <span class="truncate" aria-hidden="true">{{ $titleName }}</span>
        <span class="sr-only">{{ __('engagement.title_named', ['name' => $titleName]) }}</span>
    </span>
@endif
