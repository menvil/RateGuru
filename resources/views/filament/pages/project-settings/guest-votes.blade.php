{{--
    Whether guests vote, and how their waiting votes are shown
    (docs/architecture/guest-votes.md): the switch for the whole of it and how
    a waiting vote looks, then when the sign-in dialog opens by itself and how
    long a guest's votes are kept.
--}}
<x-admin.ui.card flush>
    @foreach (\App\Filament\Pages\ProjectSettingsPage::GUEST_VOTE_SWITCHES as $switch => [$label, $help])
        <x-admin.ui.switch
            layout="row"
            :label="$label"
            :id="'rg-admin-settings-guest-votes-'.$switch"
            :checked="$data['guest_votes'][$switch]"
            :on-hint="$help"
            :off-hint="$help"
            wire:model.live="data.guest_votes.{{ $switch }}"
        />
    @endforeach
</x-admin.ui.card>

<x-admin.ui.card>
    <x-admin.ui.radio-cards
        label="Open the sign-in dialog for the waiting votes"
        :options="\App\Filament\Pages\ProjectSettingsPage::GUEST_VOTE_WINDOWS"
        :value="$data['guest_votes']['open_window']"
        wire:model.live="data.guest_votes.open_window"
    />

    @if ($data['guest_votes']['open_window'] === \App\Support\Votes\GuestVoteSettings::OPEN_AFTER_VOTES)
        <x-admin.ui.text-field
            label="At these numbers of waiting votes"
            name="guest-votes-open-after"
            :value="$data['guest_votes']['open_after']"
            placeholder="3, 10"
            hint="Whole numbers, separated by commas: the dialog opens by itself when a guest has that many votes waiting, once each a visit. Up to {{ \App\Support\Votes\GuestVoteSettings::MOST_OPENINGS }} numbers."
            :error="$errors->first('data.guest_votes.open_after') ?: null"
            wire:model="data.guest_votes.open_after"
        />
    @endif
</x-admin.ui.card>

<x-admin.ui.card flush>
    <div class="rg-admin-settings__numbers">
        <x-admin.ui.number-stepper
            label="Keep a guest’s waiting votes for"
            id="rg-admin-settings-guest-votes-keep-days"
            :value="$data['guest_votes']['keep_days']"
            :min="1"
            :max="\App\Support\Votes\GuestVoteSettings::LONGEST_KEEP_DAYS"
            unit="days"
            :range="'1–'.\App\Support\Votes\GuestVoteSettings::LONGEST_KEEP_DAYS"
            hint="Then they are deleted, never counted. An account’s waiting votes wait for it to confirm its email: eight days at most, as long as an account that never confirms is kept."
            :error="$errors->first('data.guest_votes.keep_days') ?: null"
            wire:model="data.guest_votes.keep_days"
        />
    </div>
</x-admin.ui.card>
