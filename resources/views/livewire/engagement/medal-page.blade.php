{{--
    A medal's page: its picture, name and tier, how it is earned, how rare it
    is, the tiers of a medal in tiers, when the viewer earned it, and who
    earned it recently.
--}}
<div data-testid="medal-page" class="mx-auto w-full max-w-[820px] min-w-0 px-4 py-6 sm:px-6">
    <section class="flex flex-col items-center gap-3 rounded-xl border border-rg-border bg-rg-card p-6 text-center sm:flex-row sm:items-start sm:text-start">
        @include('engagement.medal-art', ['art' => $medal['art'], 'artAvif' => $medal['artAvif'] ?? null, 'tier' => $medal['tier'], 'size' => 96, 'alt' => $medal['name']])
        <div class="min-w-0">
            <h1 class="text-xl font-bold text-rg-text">{{ $medal['name'] }}</h1>
            @if ($medal['tierName'] !== null)
                <p class="text-sm font-semibold text-rg-accent">{{ $medal['tierName'] }}</p>
            @endif
            <h2 class="mt-3 text-xs font-semibold uppercase tracking-wide text-rg-muted">{{ __('engagement.medals.how') }}</h2>
            <p class="mt-1 text-sm text-rg-text2">{{ $medal['description'] }}</p>
            <p class="mt-3 text-xs text-rg-muted" data-testid="medal-rarity">{{ __('engagement.medals.rarity', ['share' => \App\Support\Locale\LocalNumber::decimal($medal['rarity'], 1)]) }}</p>
            @if ($mine !== null)
                <p class="mt-1 text-xs font-semibold text-rg-good" data-testid="medal-mine">{{ __('engagement.medals.earned_on', ['date' => $mine->awarded_at->locale(app()->getLocale())->isoFormat('LL')]) }}</p>
            @endif
        </div>
    </section>

    @if ($tiers !== [])
        <section class="mt-4 rounded-xl border border-rg-border bg-rg-card p-5" aria-labelledby="medal-tiers">
            <h2 id="medal-tiers" class="text-base font-semibold text-rg-text">{{ __('engagement.medals.tiers') }}</h2>
            <ol class="mt-3 space-y-3">
                @foreach ($tiers as $tier)
                    <li class="flex items-center gap-3">
                        @include('engagement.medal-art', ['art' => $tier['art'], 'artAvif' => $tier['artAvif'] ?? null, 'tier' => $tier['tier'], 'size' => 40, 'alt' => $tier['tierName']])
                        <div class="min-w-0">
                            <p class="text-sm font-semibold text-rg-text">{{ $tier['tierName'] }}</p>
                            <p class="text-xs text-rg-muted">{{ $tier['description'] }}</p>
                        </div>
                    </li>
                @endforeach
            </ol>
        </section>
    @endif

    <section class="mt-4 rounded-xl border border-rg-border bg-rg-card p-5" aria-labelledby="medal-recent">
        <h2 id="medal-recent" class="text-base font-semibold text-rg-text">{{ __('engagement.medals.recent') }}</h2>
        @if ($recent->isEmpty())
            <p class="mt-2 text-sm text-rg-muted">{{ __('engagement.medals.none_yet') }}</p>
        @else
            <ul class="mt-3 flex flex-wrap gap-3" data-testid="medal-recent">
                @foreach ($recent as $holder)
                    <li>
                        <a href="{{ route('profile.show', $holder->username) }}" wire:navigate class="flex items-center gap-2 rounded-full border border-rg-border px-2 py-1 text-xs font-semibold text-rg-text2 hover:bg-rg-card2">
                            <x-ui.avatar :src="$holder->resolved_avatar_url" :srcset="$holder->resolved_avatar_srcset" :avif-srcset="$holder->resolved_avatar_avif_srcset" :name="$holder->resolved_display_name" size="sm" />
                            <bdi>{{ '@'.$holder->username }}</bdi>
                        </a>
                    </li>
                @endforeach
            </ul>
        @endif
    </section>
</div>
