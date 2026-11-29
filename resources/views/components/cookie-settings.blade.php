{{--
    The Cookies page's switch: necessary cookies always on; measurement on
    until the visitor turns it off, which the page's own script remembers in
    a cookie (MeasurementChoice::MEASUREMENT_COOKIE) — from then on their
    visitor cookie lasts the session alone and the site's pages record no
    visit of theirs. Telling people from bots stays on either way.
--}}
@use('App\Support\Privacy\MeasurementChoice')

@props(['off' => false])

<section
    id="cookie-settings"
    x-data="{ measuring: @js(! $off) }"
    x-effect="document.cookie = measuring ? '{{ MeasurementChoice::MEASUREMENT_COOKIE }}=; Max-Age=0; Path=/; SameSite=Lax' : '{{ MeasurementChoice::MEASUREMENT_COOKIE }}=off; Max-Age=31536000; Path=/; SameSite=Lax'"
    class="mt-6 grid gap-3 rounded-rgCard border border-rg-border bg-rg-card p-4 sm:p-5"
    data-testid="cookie-settings"
>
    <h2 class="text-base font-semibold text-rg-text">{{ __('ui.cookie_settings.title') }}</h2>

    <div class="flex items-start justify-between gap-4 rounded-[10px] border border-rg-border bg-rg-surface p-3">
        <div class="min-w-0">
            <p class="text-sm font-semibold text-rg-text">{{ __('ui.cookie_settings.necessary') }}</p>
            <p class="text-[13px] text-rg-muted">{{ __('ui.cookie_settings.necessary_hint') }}</p>
        </div>
        <span class="shrink-0 text-xs font-semibold text-rg-muted">{{ __('ui.cookie_settings.always_on') }}</span>
    </div>

    <label for="cookie-measurement" class="flex cursor-pointer items-start justify-between gap-4 rounded-[10px] border border-rg-border bg-rg-surface p-3">
        <span class="min-w-0">
            <span class="block text-sm font-semibold text-rg-text">{{ __('ui.cookie_settings.measurement') }}</span>
            <span class="block text-[13px] text-rg-muted">{{ __('ui.cookie_settings.measurement_hint') }}</span>
        </span>
        <x-ui.checkbox id="cookie-measurement" x-model="measuring" class="mt-1 size-5 shrink-0" data-testid="cookie-measurement" />
    </label>

    <p class="text-[13px] text-rg-text2" aria-live="polite">
        <span x-show="measuring">{{ __('ui.cookie_settings.on') }}</span>
        <span x-show="! measuring" x-cloak>{{ __('ui.cookie_settings.off') }}</span>
    </p>
</section>
