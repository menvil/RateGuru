{{--
    The Cookies page's switch: necessary cookies always on; measurement on
    until the visitor turns it off. The switch tells the server
    (MeasurementChoiceController), which remembers the choice in a cookie and
    applies it at once: from then on the visitor cookie lasts the session
    alone and the site's pages record no visit. Telling people from bots stays
    on either way. Back returns to the page the visitor came from on this
    site, or to the home page.
--}}
@props(['off' => false])

<section
    id="cookie-settings"
    x-data="{
        measuring: @js(! $off),
        failed: false,
        saving: false,
        save() {
            {{-- One choice on its way at a time: the switch holds still until the server has answered, so what it shows is what was saved. --}}
            const wanted = this.measuring;
            this.failed = false;
            this.saving = true;
            fetch(@js(route('pages.cookies.measurement')), {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content },
                body: JSON.stringify({ measuring: wanted }),
            }).then((response) => {
                if (! response.ok) { throw new Error(response.status); }
                {{-- The installed app tells today's open again once it may be measured (resources/js/push.js). --}}
                window.dispatchEvent(new CustomEvent('rg:measurement-changed', { detail: { measuring: wanted } }));
            }).catch(() => {
                this.measuring = ! wanted;
                this.failed = true;
            }).finally(() => {
                this.saving = false;
            });
        },
        back(event) {
            if (window.history.length > 1 && document.referrer.startsWith(window.location.origin + '/')) {
                event.preventDefault();
                window.history.back();
            }
        },
    }"
    class="mt-6 grid scroll-mt-24 gap-3 rounded-rgCard border border-rg-border bg-rg-card p-4 sm:p-5"
    data-testid="cookie-settings"
>
    <div class="flex items-center justify-between gap-3">
        <h2 class="text-base font-semibold text-rg-text">{{ __('ui.cookie_settings.title') }}</h2>
        <a
            href="{{ route('feed') }}"
            x-on:click="back($event)"
            class="inline-flex h-8 shrink-0 items-center gap-1.5 rounded-[8px] border border-rg-border2 px-3 text-sm font-medium text-rg-text2 transition-colors hover:border-rg-muted hover:text-rg-text"
            data-testid="cookie-settings-back"
        ><span aria-hidden="true">←</span> {{ __('ui.cookie_settings.back') }}</a>
    </div>

    <div class="flex items-start justify-between gap-4 rounded-[10px] border border-rg-border bg-rg-surface p-3">
        <div class="min-w-0">
            <p class="text-sm font-semibold text-rg-text">{{ __('ui.cookie_settings.necessary') }}</p>
            <p class="text-sm leading-6 text-rg-muted">{{ __('ui.cookie_settings.necessary_hint') }}</p>
        </div>
        <span class="shrink-0 text-sm font-medium text-rg-muted">{{ __('ui.cookie_settings.always_on') }}</span>
    </div>

    <label for="cookie-measurement" class="flex cursor-pointer items-start justify-between gap-4 rounded-[10px] border border-rg-border bg-rg-surface p-3">
        <span class="min-w-0">
            <span class="block text-sm font-semibold text-rg-text">{{ __('ui.cookie_settings.measurement') }}</span>
            <span class="block text-sm leading-6 text-rg-muted">{{ __('ui.cookie_settings.measurement_hint') }}</span>
        </span>
        <x-ui.checkbox id="cookie-measurement" x-model="measuring" x-on:change="save()" x-bind:disabled="saving" class="mt-1 size-5 shrink-0" data-testid="cookie-measurement" />
    </label>

    <p class="text-sm leading-6 text-rg-text2" aria-live="polite" data-testid="cookie-settings-state">
        <span x-show="failed" x-cloak class="text-rg-danger">{{ __('ui.cookie_settings.failed') }}</span>
        <span x-show="! failed && measuring">{{ __('ui.cookie_settings.on') }}</span>
        <span x-show="! failed && ! measuring" x-cloak>{{ __('ui.cookie_settings.off') }}</span>
    </p>
</section>
