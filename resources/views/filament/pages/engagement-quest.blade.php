@php
    /*
     * One quest (EngagementQuestPage): the header band with its status and
     * figures; the quest's name and status; its kind and schedule, a personal
     * one's audience; its tasks; its reward. One draft, saved from the top bar;
     * the browser counts the unsaved changes (filament.pages.editor.script). A
     * quest members were offered shows what it keeps as text, with Duplicate.
     */
    use App\Filament\Pages\EngagementQuestPage;
    use App\Models\EngagementQuest;
    use App\Support\Engagement\QuestRewards;

    $tones = ['active' => 'success', 'draft' => 'neutral', 'archived' => 'outline'];
    $kind = $data['kind'];
@endphp

<div
    class="rg-admin rg-admin-screen"
    x-data
    x-effect="$store.adminEditor.changes = rgAdminEditorListChanges($wire.data, $wire.saved)"
    x-on:beforeunload.window="if (rgAdminEditorListChanges($wire.data, $wire.saved) > 0) { $event.preventDefault(); $event.returnValue = '' }"
>
    @include('filament.pages.editor.script')

    <section class="rg-admin-page-header" aria-labelledby="rg-admin-engagement-quest-title">
        <div class="rg-admin-page-header__text">
            <h1 id="rg-admin-engagement-quest-title" class="rg-admin-page-header__title">
                {{ $saved['name'] }}
                <x-admin.ui.badge :tone="$tones[$saved['status']] ?? 'neutral'">{{ ucfirst($saved['status']) }}</x-admin.ui.badge>
            </h1>
            <p class="rg-admin-page-header__description">{{ EngagementQuest::KINDS[$saved['kind']] ?? '' }} quest · {{ $savedReward }}</p>
        </div>
        <dl class="rg-admin-stats">
            @if ($saved['kind'] === EngagementQuest::PERSONAL)
                <div class="rg-admin-stat">
                    <dt class="rg-admin-stat__label">Offered to</dt>
                    <dd class="rg-admin-stat__value">{{ number_format($offered) }}</dd>
                </div>
            @endif
            <div class="rg-admin-stat">
                <dt class="rg-admin-stat__label">Completed</dt>
                <dd class="rg-admin-stat__value">{{ number_format($completed) }}</dd>
            </div>
            <div class="rg-admin-stat">
                <dt class="rg-admin-stat__label">Completed, 7 days</dt>
                <dd class="rg-admin-stat__value">{{ number_format($completedLately) }}</dd>
            </div>
        </dl>
    </section>

    <div class="rg-admin-screen__body">
        @error('data')
            <x-admin.ui.inline-notice tone="warning">{{ $message }}</x-admin.ui.inline-notice>
        @enderror

        @if ($locked)
            <x-admin.ui.inline-notice tone="info">
                Members were offered this quest, so its kind, schedule, audience, tasks and reward stay as they were. Its name and status still change. To change the rest, duplicate it into a new draft.
                <x-slot:actions>
                    <x-admin.ui.button size="sm" icon="copy" wire:click="duplicate">Duplicate</x-admin.ui.button>
                </x-slot:actions>
            </x-admin.ui.inline-notice>
        @endif

        <div class="rg-admin-engagement-levels__cards">
            <x-admin.ui.card title="Quest" description="The English reference text. Other languages are Translation Center’s.">
                <div class="rg-admin-engagement-medal__fields">
                    <x-admin.ui.text-field label="Name" id="rg-admin-engagement-quest-name" :value="$data['name']" hint="What members see over its tasks. 60 characters at most." maxlength="60" wire:model="data.name" />
                    <div class="rg-admin-field">
                        <div class="rg-admin-field__head"><span class="rg-admin-label" id="rg-admin-engagement-quest-status">Status</span></div>
                        <x-admin.ui.segmented label="Status" :value="$data['status']" :options="$locked ? ['active' => 'Active', 'archived' => 'Archived'] : ['draft' => 'Draft', 'active' => 'Active', 'archived' => 'Archived']" wire:model.live="data.status" />
                        <p class="rg-admin-hint">Active: offered to members. Archived: no longer offered; what members got stays.</p>
                    </div>
                </div>
                <x-slot:footer class="rg-admin-settings__translations">
                    <x-admin.ui.icon name="languages" :size="16" />
                    <span class="rg-admin-settings__translations-text">{{ $translations['text'] }}</span>
                    @if ($translations['href'] !== null)
                        <a href="{{ $translations['href'] }}" class="rg-admin-link rg-admin-link--arrow">Translate <x-admin.ui.icon name="arrow-right" :size="14" /></a>
                    @else
                        <span class="rg-admin-hint">Translation Center lists it once it is active and members see Engagement.</span>
                    @endif
                </x-slot:footer>
            </x-admin.ui.card>

            <x-admin.ui.card title="When it is offered">
                <div class="rg-admin-engagement-medal__fields">
                    <fieldset class="rg-admin-engagement-medal__fieldset" @disabled($locked)>
                        <x-admin.ui.segmented label="Kind" :value="$kind" :options="EngagementQuest::KINDS" wire:model.live="data.kind" />
                    </fieldset>

                    @if ($kind === EngagementQuest::DAILY)
                        <div class="rg-admin-field">
                            <span class="rg-admin-label">Offered on</span>
                            <div class="rg-admin-quests__days" role="group" aria-label="Weekdays it is offered on">
                                @foreach (EngagementQuestPage::WEEKDAYS as $day => $label)
                                    <button type="button" class="rg-admin-quests__day" aria-pressed="{{ in_array($day, $data['days'], true) ? 'true' : 'false' }}" @disabled($locked) wire:click="toggleDay({{ $day }})">{{ $label }}</button>
                                @endforeach
                            </div>
                            <p class="rg-admin-hint">A new one each of those days, at the member’s own midnight.</p>
                        </div>
                    @elseif ($kind === EngagementQuest::WEEKLY)
                        <p class="rg-admin-hint">A new one every Monday, at the member’s own midnight.</p>
                    @elseif ($kind === EngagementQuest::SEASONAL)
                        <div class="rg-admin-quests__dates">
                            <x-admin.ui.text-field type="date" label="From" id="rg-admin-engagement-quest-from" :value="$data['starts_on']" :disabled="$locked" wire:model.live="data.starts_on" />
                            <x-admin.ui.text-field type="date" label="To" id="rg-admin-engagement-quest-to" :value="$data['ends_on']" :disabled="$locked" wire:model.live="data.ends_on" />
                        </div>
                        <p class="rg-admin-hint">Offered every day between them, by the member’s own days; its tasks count those days.</p>
                    @else
                        <x-admin.ui.switch
                            layout="row"
                            label="Offered to everyone"
                            id="rg-admin-engagement-quest-everyone"
                            :checked="$data['everyone']"
                            on-hint="Every member, once."
                            off-hint="Only members who match the condition below, once they do; it stays offered after."
                            :disabled="$locked"
                            wire:model.live="data.everyone"
                        />
                    @endif
                </div>
            </x-admin.ui.card>
        </div>

        @if ($kind === EngagementQuest::PERSONAL && ! $data['everyone'])
            <x-admin.ui.card title="Offered to" description="Members who match this are offered the quest, once.">
                @if ($locked)
                    <ul class="rg-admin-quests__rows">
                        @foreach ($savedAudience as $row)
                            <li>{{ $row }}</li>
                        @endforeach
                    </ul>
                @else
                    <livewire:admin.engagement-condition-editor wire:model="data.audience" :tiers="false" :tasks="false" :period="null" :key="'audience-'.$questId" />
                @endif
            </x-admin.ui.card>
        @endif

        <x-admin.ui.card title="Tasks" :description="$period === null ? 'Every one is to be done. Each counts over its own period.' : 'Every one is to be done, within the quest’s '.['today' => 'day', 'week' => 'week', 'season' => 'season'][$period['type']].'.'">
            @if ($locked)
                <ul class="rg-admin-quests__rows">
                    @foreach ($savedTasks as $row)
                        <li>{{ $row }}</li>
                    @endforeach
                </ul>
            @else
                <livewire:admin.engagement-condition-editor wire:model="data.tasks" :tiers="false" :tasks="true" :period="$period" :key="'tasks-'.$questId" />
            @endif
        </x-admin.ui.card>

        <x-admin.ui.card title="Reward" description="Given when every task is done. Each kind once.">
            @if ($locked)
                <p>{{ $savedReward }}</p>
            @else
                <ol class="rg-admin-quests__rewards">
                    @foreach ($data['rewards'] as $index => $reward)
                        <li class="rg-admin-quests__reward" wire:key="reward-{{ $index }}-{{ $reward['type'] }}">
                            <label class="rg-admin-sr-only" for="rg-admin-quest-reward-{{ $index }}">Reward {{ $index + 1 }}</label>
                            <select id="rg-admin-quest-reward-{{ $index }}" class="rg-admin-condition__select rg-admin-condition__select--auto" wire:change="pickReward({{ $index }}, $event.target.value)">
                                @foreach (QuestRewards::KINDS as $type => $label)
                                    <option value="{{ $type }}" @selected($type === $reward['type']) @disabled($type !== $reward['type'] && in_array($type, array_column($data['rewards'], 'type'), true))>{{ $label }}</option>
                                @endforeach
                            </select>
                            @if ($reward['type'] === QuestRewards::XP)
                                <x-admin.ui.number-stepper label="XP" hide-label :id="'rg-admin-quest-reward-xp-'.$index" :value="$reward['xp']" :min="5" :max="QuestRewards::MOST_XP" :step="5" wire:model.live.debounce.400ms="data.rewards.{{ $index }}.xp">
                                    <x-slot:unit>XP</x-slot:unit>
                                </x-admin.ui.number-stepper>
                            @elseif ($reward['type'] === QuestRewards::MEDAL)
                                <label class="rg-admin-sr-only" for="rg-admin-quest-reward-medal-{{ $index }}">Medal</label>
                                <select id="rg-admin-quest-reward-medal-{{ $index }}" class="rg-admin-condition__select rg-admin-condition__select--auto" wire:model.live="data.rewards.{{ $index }}.medal">
                                    @foreach ($medals as $key => $name)
                                        <option value="{{ $key }}">{{ $name }}</option>
                                    @endforeach
                                </select>
                            @else
                                <x-admin.ui.number-stepper label="Freezes" hide-label :id="'rg-admin-quest-reward-freezes-'.$index" :value="$reward['count']" :min="1" :max="QuestRewards::MOST_FREEZES" wire:model.live.debounce.400ms="data.rewards.{{ $index }}.count">
                                    <x-slot:unit>freezes, up to the most a member holds</x-slot:unit>
                                </x-admin.ui.number-stepper>
                            @endif
                            <x-admin.ui.icon-button variant="ghost" icon="trash-2" :label="'Remove reward '.($index + 1)" :disabled="count($data['rewards']) < 2" wire:click="removeReward({{ $index }})" />
                        </li>
                    @endforeach
                </ol>
                @if (count($data['rewards']) < count(QuestRewards::KINDS))
                    <x-admin.ui.button variant="ghost" size="sm" icon="plus" wire:click="addReward">Add reward</x-admin.ui.button>
                @endif
            @endif
        </x-admin.ui.card>
    </div>
</div>
