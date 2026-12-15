{{--
    A medal's General tab: its English texts and collection, how it is given
    (once, in tiers, or again each week or month) with its XP, hidden until
    earned and the window it can be earned in, and its status. A medal members
    have keeps its key and how it is given: those fields say so, read-only.
--}}
@php
    use App\Actions\Engagement\SaveEngagementMedalAction;

    $type = $data['type'];
@endphp

<div class="rg-admin-engagement-levels__cards">
    <x-admin.ui.card title="Medal" description="The English reference text. Other languages are Translation Center’s.">
        <div class="rg-admin-engagement-medal__fields">
            <x-admin.ui.text-field
                label="Name"
                id="rg-admin-engagement-medal-name"
                :value="$data['name']"
                hint="On profiles, in the notification and next to a nickname. 40 characters at most."
                :error="$errors->first('data.name') ?: null"
                maxlength="40"
                wire:model="data.name"
            />
            <x-admin.ui.locked-identifier
                label="Key"
                id="rg-admin-engagement-medal-key"
                :value="$data['key']"
                :locked="$given"
                locked-note="Fixed: members have it"
                hint="What awards name it by. Fixed once a member has it, so renaming the medal never touches them."
                :error="$errors->first('data.key') ?: null"
                wire:model="data.key"
            />
            <x-admin.ui.textarea
                label="Description"
                id="rg-admin-engagement-medal-description"
                :value="$data['description']"
                :limit="160"
                :hint="$type === 'tiers' ? '{count} is the tier’s threshold: “Cast {count} votes” reads “Cast 50 votes” at Silver. A | separates a form for each number: “Cast {count} vote|Cast {count} votes”.' : 'What it takes to earn it, as the member reads it.'"
                :error="$errors->first('data.description') ?: null"
                wire:model="data.description"
            />
            @php($collectionError = $errors->first('data.collection') ?: null)
            <div class="rg-admin-field">
                <label class="rg-admin-label" for="rg-admin-engagement-medal-collection">Collection</label>
                <select
                    id="rg-admin-engagement-medal-collection"
                    class="rg-admin-condition__select"
                    wire:model="data.collection"
                    aria-describedby="rg-admin-engagement-medal-collection-{{ $collectionError === null ? 'hint' : 'error' }}"
                    @if ($collectionError !== null) aria-invalid="true" @endif
                >
                    {{-- A medal in none yet says so, rather than showing the first collection as chosen. --}}
                    @if (($data['collection'] ?? '') === '')
                        <option value="" disabled>Choose a collection</option>
                    @endif
                    @foreach ($collections as $key => $name)
                        <option value="{{ $key }}">{{ $name }}</option>
                    @endforeach
                </select>
                {{-- A medal saved before collections were asked for, or one whose collection was deleted meanwhile, is
                     told why it cannot be saved here, beside the field. --}}
                @if ($collectionError !== null)
                    <p id="rg-admin-engagement-medal-collection-error" class="rg-admin-error">
                        <x-admin.ui.icon name="circle-alert" :size="12" />
                        {{ $collectionError }}
                    </p>
                @else
                    <p id="rg-admin-engagement-medal-collection-hint" class="rg-admin-hint">Medals are shown on a profile by collection.</p>
                @endif
            </div>
        </div>

        <x-slot:footer class="rg-admin-settings__translations">
            <x-admin.ui.icon name="languages" :size="16" />
            <span class="rg-admin-settings__translations-text">{{ $translations['text'] }}</span>
            @if ($translations['translate'] !== null)
                <a href="{{ $translations['translate'] }}" class="rg-admin-link rg-admin-link--arrow">Translate <x-admin.ui.icon name="arrow-right" :size="14" /></a>
            @endif
            @if ($translations['update'] !== null)
                {{-- A translation made from English since changed: Translation Center's Needs update, on the first. --}}
                <a href="{{ $translations['update'] }}" class="rg-admin-link rg-admin-link--arrow">Update <x-admin.ui.icon name="arrow-right" :size="14" /></a>
            @endif
        </x-slot:footer>
    </x-admin.ui.card>

    <div class="rg-admin-engagement-medal__stack">
        <x-admin.ui.card title="How it is given">
            <div class="rg-admin-engagement-medal__fields">
                @if ($given)
                    <x-admin.ui.inline-notice tone="info">Members have this medal, so how it is given stays. Make a new medal to give it another way.</x-admin.ui.inline-notice>
                @endif
                <fieldset class="rg-admin-engagement-medal__fieldset" @disabled($given)>
                    <x-admin.ui.radio-cards
                        label="How it is given"
                        :value="$type"
                        :options="[
                            'once' => ['label' => 'Once', 'help' => 'Earned one time and kept.'],
                            'tiers' => ['label' => 'Tiers', 'help' => 'One medal that grows: Bronze at the first threshold, then Silver, up to Diamond.'],
                            'repeat' => ['label' => 'Again', 'help' => 'Earned again each week or month the member meets it.'],
                        ]"
                        wire:model.live="data.type"
                    />
                    @if ($type === 'repeat')
                        <x-admin.ui.segmented label="Each" :value="$data['repeat'] ?? 'week'" :options="['week' => 'Each week', 'month' => 'Each month']" wire:model="data.repeat" />
                    @endif
                </fieldset>
                @error('data.type')
                    <p class="rg-admin-condition__error" role="alert">{{ $message }}</p>
                @enderror

                @if ($type === 'tiers')
                    <p class="rg-admin-hint">Each tier brings its own XP, set with the tiers on the Condition tab. A member who reaches Gold at once gets Bronze, Silver and Gold together.</p>
                @else
                    <div class="rg-admin-switch-row rg-admin-engagement-levels__setting">
                        <div class="rg-admin-switch-row__text">
                            <div class="rg-admin-switch-row__head"><span class="rg-admin-switch-row__label" aria-hidden="true">XP for earning it</span></div>
                            <p id="rg-admin-engagement-medal-xp-about" class="rg-admin-switch-row__hint">{{ $type === 'repeat' ? 'Each time it is earned again.' : 'Once, when it is earned.' }}</p>
                        </div>
                        <x-admin.ui.number-stepper hide-label label="XP for earning it" id="rg-admin-engagement-medal-xp" :value="$data['xp']" :min="0" :max="SaveEngagementMedalAction::MOST_XP" :error="$errors->first('data.xp') ?: null" aria-describedby="rg-admin-engagement-medal-xp-about" wire:model="data.xp">
                            <x-slot:unit>XP</x-slot:unit>
                        </x-admin.ui.number-stepper>
                    </div>
                @endif

                <x-admin.ui.switch
                    layout="row"
                    label="Hidden until earned"
                    id="rg-admin-engagement-medal-hidden"
                    :checked="$data['hidden']"
                    on-hint="Members see a silhouette and no condition, so it stays a surprise."
                    off-hint="Members see it, and what it takes, before they earn it."
                    wire:model="data.hidden"
                />

                <div class="rg-admin-field">
                    <span class="rg-admin-label">Can be earned</span>
                    <x-admin.ui.segmented label="Can be earned" :value="$data['available']" :options="['always' => 'Always', 'period' => 'Only in a period']" wire:model.live="data.available" />
                    @if ($data['available'] === 'period')
                        <div class="rg-admin-engagement-medal__dates">
                            <label class="rg-admin-condition__date">From <input type="date" class="rg-admin-condition__select" wire:model="data.from"></label>
                            <label class="rg-admin-condition__date">to <input type="date" class="rg-admin-condition__select" wire:model="data.to"></label>
                        </div>
                        @foreach (['data.from', 'data.to'] as $field)
                            @error($field)
                                <p class="rg-admin-condition__error" role="alert">{{ $message }}</p>
                            @enderror
                        @endforeach
                        <p class="rg-admin-hint">From the start of the first day to the end of the last, in UTC.</p>
                    @endif
                </div>
            </div>
        </x-admin.ui.card>

        <x-admin.ui.card title="Status">
            <div class="rg-admin-engagement-medal__fields">
                <x-admin.ui.segmented label="Status" :value="$data['status']" :options="['draft' => 'Draft', 'active' => 'Active', 'archived' => 'Archived']" wire:model.live="data.status" />
                @error('data.status')
                    <p class="rg-admin-condition__error" role="alert">{{ $message }}</p>
                @enderror
                @if ($data['status'] === 'active' && $saved['status'] !== 'active')
                    <x-admin.ui.inline-notice tone="info">Saving switches it on: the members who already earn it get it in the background, with its XP, and are not told one by one.</x-admin.ui.inline-notice>
                @elseif ($data['status'] === 'archived')
                    <x-admin.ui.inline-notice tone="info">An archived medal stays on the profiles of the members who have it. Nobody new earns it.</x-admin.ui.inline-notice>
                @elseif ($data['status'] === 'draft')
                    <p class="rg-admin-hint">A draft is given to nobody.</p>
                @endif
            </div>
        </x-admin.ui.card>
    </div>
</div>
