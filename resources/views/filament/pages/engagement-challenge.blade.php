@php
    /*
     * One challenge (EngagementChallengePage): the header band with its stage and figures; its texts and status; when
     * it runs and who it is for; its tasks; the reward; the prize with its seats and the control group; its rules;
     * and, once members were shown it, its report. One draft, saved from the top bar; the browser counts the unsaved
     * changes (filament.pages.editor.script). What members were entered on shows as text, with Duplicate.
     */
    use App\Actions\Engagement\SaveEngagementChallengeAction;
    use App\Models\EngagementChallenge;
    use Carbon\CarbonImmutable;
    use App\Support\Engagement\QuestRewards;

    $tones = ['live' => 'success', 'scheduled' => 'info', 'paused' => 'warning', 'closed' => 'outline', 'finished' => 'outline', 'draft' => 'neutral'];
    $statuses = $saved['status'] === EngagementChallenge::FINISHED
        ? ['finished' => 'Finished']
        : ($entered ? ['live' => 'Live', 'paused' => 'Paused', 'finished' => 'Finished'] : ['draft' => 'Draft', 'live' => 'Live', 'paused' => 'Paused', 'finished' => 'Finished']);
    $percent = fn (?float $share): string => $share === null ? '—' : number_format($share * 100, 0).' %';
@endphp

<div
    class="rg-admin rg-admin-screen"
    x-data
    x-effect="$store.adminEditor.changes = rgAdminEditorListChanges($wire.data, $wire.saved)"
    x-on:beforeunload.window="if (rgAdminEditorListChanges($wire.data, $wire.saved) > 0 || ($wire.codes ?? '').trim() !== '') { $event.preventDefault(); $event.returnValue = '' }"
>
    @include('filament.pages.editor.script')

    <section class="rg-admin-page-header" aria-labelledby="rg-admin-engagement-challenge-title">
        <div class="rg-admin-page-header__text">
            <h1 id="rg-admin-engagement-challenge-title" class="rg-admin-page-header__title">
                {{ $saved['name'] }}
                <x-admin.ui.badge :tone="$tones[$stage] ?? 'neutral'">{{ ucfirst($stage) }}</x-admin.ui.badge>
            </h1>
            <p class="rg-admin-page-header__description">{{ $savedReward }}{{ $saved['has_prize'] && $saved['prize'] !== '' ? ' · '.number_format($saved['prizes']).' × '.$saved['prize'] : '' }}</p>
        </div>
        @if ($figures !== null)
            <dl class="rg-admin-stats">
                <div class="rg-admin-stat">
                    <dt class="rg-admin-stat__label">Joined</dt>
                    <dd class="rg-admin-stat__value">{{ number_format($figures['joined']) }}</dd>
                </div>
                <div class="rg-admin-stat">
                    <dt class="rg-admin-stat__label">Did it</dt>
                    <dd class="rg-admin-stat__value">{{ number_format($figures['completed']) }}</dd>
                </div>
                <div class="rg-admin-stat">
                    <dt class="rg-admin-stat__label">Prizes waiting</dt>
                    <dd class="rg-admin-stat__value">{{ number_format($figures['review']) }}</dd>
                </div>
            </dl>
        @endif
    </section>

    <div class="rg-admin-screen__body">
        @error('data')
            <x-admin.ui.inline-notice tone="warning">{{ $message }}</x-admin.ui.inline-notice>
        @enderror

        @if ($entered)
            <x-admin.ui.inline-notice tone="info">
                Members were shown this challenge, so who it is for, its days, tasks, reward, control group, opening and prize stay as they were{{ $joined ? ', and its rules, which members accepted as they joined' : '' }}. Its name, description, closing, number of prizes — which can only grow — overbooking and status still change. To change the rest, duplicate it into a new draft.
                <x-slot:actions>
                    <x-admin.ui.button size="sm" icon="copy" wire:click="duplicate">Duplicate</x-admin.ui.button>
                </x-slot:actions>
            </x-admin.ui.inline-notice>
        @endif

        @if ($figures !== null)
            <x-admin.ui.card title="Report" description="Who it was shown to, who joined and did it, and its prizes.">
                @php
                    $lines = [
                        ['eye', 'Shown it', number_format($figures['shown'])],
                        ['eye-off', 'Kept out, the control group', number_format($figures['control'])],
                        ['log-in', 'Joined', number_format($figures['joined']).($figures['seats'] !== null ? ' · '.number_format($figures['seated']).' of '.number_format($figures['seats']).' seats taken' : '')],
                        ['loader', 'Doing it now', number_format($figures['doing'])],
                        ['circle-check', 'Did it', number_format($figures['completed'])],
                        ['clock', 'Out of time', number_format($figures['expired'])],
                        ...($saved['has_prize'] ? [
                            ['award', 'Prizes waiting for a check · given · refused', number_format($figures['review']).' · '.number_format($figures['approved']).' · '.number_format($figures['rejected'])],
                            ['ban', 'Did it once the prizes ran out', number_format($figures['missed'])],
                        ] : []),
                        ['percent', 'Of those whose time is up, did it', $percent($figures['finishing'])],
                    ];
                @endphp
                <dl class="rg-admin-detail-list">
                    @foreach ($lines as [$icon, $label, $value])
                        <div class="rg-admin-detail-row">
                            <x-admin.ui.icon :name="$icon" class="rg-admin-detail-row__icon" />
                            <dt class="rg-admin-detail-row__label">{{ $label }}</dt>
                            <dd class="rg-admin-detail-row__value rg-admin-tabular">{{ $value }}</dd>
                        </div>
                    @endforeach
                </dl>
                @if ($figures['overbooking'] !== null)
                    <p class="rg-admin-hint">At this share, about {{ $figures['overbooking'] }} % overbooking fills its prizes. Set it lower to keep members who do it from finding the prizes gone.</p>
                @endif
                @if ($effect !== null)
                    <p class="rg-admin-hint">
                        Did its tasks in its days: {{ $percent($effect['shown']) }} of members shown it, {{ $percent($effect['control']) }} of those kept out — of the latest whose days are over, {{ number_format($effect['measured']['shown']) }} shown it and {{ number_format($effect['measured']['control']) }} kept out. Measured {{ CarbonImmutable::parse($effect['measured_at'])->utc()->format('j M, H:i') }} UTC.
                    </p>
                @elseif ($measuring)
                    {{-- Measured in the background: it reads the facts of every member sampled. --}}
                    <p class="rg-admin-hint">Its effect against those kept out is being measured. Reload in a minute to see it.</p>
                @endif
            </x-admin.ui.card>
        @endif

        <div class="rg-admin-engagement-levels__cards">
            <x-admin.ui.card title="Challenge" description="The English reference text. Other languages are Translation Center’s.">
                <div class="rg-admin-engagement-medal__fields">
                    <x-admin.ui.text-field label="Name" id="rg-admin-engagement-challenge-name" :value="$data['name']" hint="What members see on its card. 80 characters at most." maxlength="80" wire:model="data.name" />
                    <x-admin.ui.textarea label="Description" id="rg-admin-engagement-challenge-description" :value="$data['description']" :rows="2" :limit="SaveEngagementChallengeAction::MOST_DESCRIPTION" hint="A line or two under its name: what it is about." wire:model="data.description" />
                    <div class="rg-admin-field">
                        <div class="rg-admin-field__head"><span class="rg-admin-label" id="rg-admin-engagement-challenge-status">Status</span></div>
                        @if (count($statuses) > 1)
                            <x-admin.ui.segmented label="Status" :value="$data['status']" :options="$statuses" wire:model.live="data.status" />
                            <p class="rg-admin-hint">Live: members join it between its dates. Paused: no one new joins; those in it go on. Finished: over, for everyone.</p>
                        @else
                            <p>Finished: over for everyone. Duplicate it to run it again.</p>
                        @endif
                    </div>
                </div>
                <x-slot:footer class="rg-admin-settings__translations">
                    <x-admin.ui.icon name="languages" :size="16" />
                    <span class="rg-admin-settings__translations-text">{{ $translations['text'] }}</span>
                    @if ($translations['href'] !== null)
                        <a href="{{ $translations['href'] }}" class="rg-admin-link rg-admin-link--arrow">Translate <x-admin.ui.icon name="arrow-right" :size="14" /></a>
                    @else
                        <span class="rg-admin-hint">Translation Center lists its texts once it is out of draft and members see Engagement.</span>
                    @endif
                </x-slot:footer>
            </x-admin.ui.card>

            <x-admin.ui.card title="When and for whom">
                <div class="rg-admin-engagement-medal__fields">
                    <div class="rg-admin-quests__dates">
                        <x-admin.ui.text-field type="date" label="Opens" id="rg-admin-engagement-challenge-opens" :value="$data['opens_on']" :disabled="$entered" hint="At the start of the day, UTC." wire:model.live="data.opens_on" />
                        <x-admin.ui.text-field type="date" label="Closes" id="rg-admin-engagement-challenge-closes" :value="$data['closes_on']" hint="No one joins from this day on. Empty: it stays open." wire:model.live="data.closes_on" />
                    </div>
                    <x-admin.ui.number-stepper label="Days each member has" id="rg-admin-engagement-challenge-days" :value="$data['days']" :min="1" :max="EngagementChallenge::MOST_DAYS" :disabled="$entered" hint="From the moment they join to do its tasks." wire:model.live.debounce.400ms="data.days" />
                    <fieldset class="rg-admin-engagement-medal__fieldset" @disabled($entered)>
                        <x-admin.ui.segmented label="For" :value="$data['who']" :options="['everyone' => 'Every member', 'new' => 'New members', 'away' => 'Members away']" wire:model.live="data.who" />
                    </fieldset>
                    @if ($data['who'] === 'new')
                        <p class="rg-admin-hint">Members who signed up since it opened.</p>
                    @elseif ($data['who'] === 'away')
                        <x-admin.ui.number-stepper label="Away at least" id="rg-admin-engagement-challenge-away" :value="$data['away_days']" :min="1" :max="365" :disabled="$entered" hint="Days with nothing done on the site, before the day they are shown it." wire:model.live.debounce.400ms="data.away_days">
                            <x-slot:unit>days</x-slot:unit>
                        </x-admin.ui.number-stepper>
                    @endif
                    <x-admin.ui.text-field label="Countries of sign-up" id="rg-admin-engagement-challenge-countries" :value="$data['countries']" :disabled="$entered" hint="Two-letter codes, a comma between them, as US, CA. Empty: every country. A prize for another country is a challenge of its own." wire:model="data.countries" />
                    <p class="rg-admin-hint">Only members with a confirmed address take part, never staff or Personas.</p>
                </div>
            </x-admin.ui.card>
        </div>

        <x-admin.ui.card title="Tasks" description="Every one is to be done, counted from the moment a member joins to the moment they are due.">
            @if ($entered)
                <ul class="rg-admin-quests__rows">
                    @foreach ($savedTasks as $row)
                        <li>{{ $row }}</li>
                    @endforeach
                </ul>
            @else
                <livewire:admin.engagement-condition-editor wire:model="data.tasks" :tiers="false" :tasks="true" :period="$joinedPeriod" :key="'tasks-'.$challengeId" />
            @endif
        </x-admin.ui.card>

        <div class="rg-admin-engagement-levels__cards">
            <x-admin.ui.card title="Reward" description="Everyone who does its tasks gets it, prize or not. Each kind once.">
                @if ($entered)
                    <p>{{ $savedReward }}</p>
                @else
                    <ol class="rg-admin-quests__rewards">
                        @foreach ($data['rewards'] as $index => $reward)
                            <li class="rg-admin-quests__reward" wire:key="reward-{{ $index }}-{{ $reward['type'] }}">
                                <label class="rg-admin-sr-only" for="rg-admin-challenge-reward-{{ $index }}">Reward {{ $index + 1 }}</label>
                                <select id="rg-admin-challenge-reward-{{ $index }}" class="rg-admin-condition__select rg-admin-condition__select--auto" wire:change="pickReward({{ $index }}, $event.target.value)">
                                    @foreach (QuestRewards::KINDS as $type => $label)
                                        <option value="{{ $type }}" @selected($type === $reward['type']) @disabled($type !== $reward['type'] && in_array($type, array_column($data['rewards'], 'type'), true))>{{ $label }}</option>
                                    @endforeach
                                </select>
                                @if ($reward['type'] === QuestRewards::XP)
                                    <x-admin.ui.number-stepper label="XP" hide-label :id="'rg-admin-challenge-reward-xp-'.$index" :value="$reward['xp']" :min="5" :max="QuestRewards::MOST_XP" :step="5" wire:model.live.debounce.400ms="data.rewards.{{ $index }}.xp">
                                        <x-slot:unit>XP</x-slot:unit>
                                    </x-admin.ui.number-stepper>
                                @elseif ($reward['type'] === QuestRewards::MEDAL)
                                    <label class="rg-admin-sr-only" for="rg-admin-challenge-reward-medal-{{ $index }}">Medal</label>
                                    <select id="rg-admin-challenge-reward-medal-{{ $index }}" class="rg-admin-condition__select rg-admin-condition__select--auto" wire:model.live="data.rewards.{{ $index }}.medal">
                                        @foreach ($medals as $key => $name)
                                            <option value="{{ $key }}">{{ $name }}</option>
                                        @endforeach
                                    </select>
                                @else
                                    <x-admin.ui.number-stepper label="Freezes" hide-label :id="'rg-admin-challenge-reward-freezes-'.$index" :value="$reward['count']" :min="1" :max="QuestRewards::MOST_FREEZES" wire:model.live.debounce.400ms="data.rewards.{{ $index }}.count">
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

            <x-admin.ui.card title="Prize" description="A gift card’s code for the first members who do it, checked by an administrator before it is given.">
                <div class="rg-admin-engagement-medal__fields">
                    <x-admin.ui.switch
                        layout="row"
                        label="A prize"
                        id="rg-admin-engagement-challenge-prized"
                        :checked="$data['has_prize']"
                        on-hint="The first members who do it get a code, as many as there are prizes."
                        off-hint="Only the reward."
                        :disabled="$entered"
                        wire:model.live="data.has_prize"
                    />
                    @if ($data['has_prize'])
                        <x-admin.ui.text-field label="What it is" id="rg-admin-engagement-challenge-prize" :value="$data['prize']" :disabled="$entered" hint="As members read it: “A $5 Amazon gift card”. 120 characters at most." maxlength="120" wire:model="data.prize" />
                        <x-admin.ui.number-stepper label="Prizes" id="rg-admin-engagement-challenge-prizes" :value="$data['prizes']" :min="1" :max="SaveEngagementChallengeAction::MOST_PRIZES" hint="Its budget: how many codes it gives." wire:model.live.debounce.400ms="data.prizes" />
                        <x-admin.ui.number-stepper label="Overbooking" id="rg-admin-engagement-challenge-overbooking" :value="$data['overbooking']" :min="0" :max="EngagementChallenge::MOST_OVERBOOKING" :step="5" hint="More members may join than there are prizes, as an airline sells seats: not everyone does it in time. The first to do it get the prizes; those after, the reward." wire:model.live.debounce.400ms="data.overbooking">
                            <x-slot:unit>%</x-slot:unit>
                        </x-admin.ui.number-stepper>
                        <p class="rg-admin-hint">{{ $seatsSay }}</p>
                    @endif
                </div>
            </x-admin.ui.card>
        </div>

        @if ($codeCounts !== null)
            <x-admin.ui.card title="Codes" :description="number_format($codeCounts['left']).' of '.number_format($codeCounts['loaded']).' loaded left to give. Engagement → Prizes gives the next one as a prize is given, or one typed there.'">
                <div class="rg-admin-engagement-medal__fields">
                    <x-admin.ui.textarea label="Codes to load" id="rg-admin-engagement-challenge-codes" :value="$codes" :rows="4" hint="One a line: a gift card's code, or a link to claim it. Kept encrypted." wire:model="codes" />
                    @error('codes')
                        <x-admin.ui.inline-notice tone="warning">{{ $message }}</x-admin.ui.inline-notice>
                    @enderror
                    <div>
                        <x-admin.ui.button size="sm" icon="plus" wire:click="addCodes">Load codes</x-admin.ui.button>
                    </div>
                </div>
            </x-admin.ui.card>
        @endif

        <div class="rg-admin-engagement-levels__cards">
            <x-admin.ui.card title="Control group" description="Members it is for who never see it, to measure what it changes.">
                <div class="rg-admin-engagement-medal__fields">
                    <x-admin.ui.number-stepper label="Kept out" id="rg-admin-engagement-challenge-control" :value="$data['control']" :min="0" :max="EngagementChallenge::MOST_CONTROL" :disabled="$entered" hint="The report sets how many of them did its tasks anyway against those shown it. 0: everyone sees it." wire:model.live.debounce.400ms="data.control">
                        <x-slot:unit>%</x-slot:unit>
                    </x-admin.ui.number-stepper>
                </div>
            </x-admin.ui.card>

            <x-admin.ui.card title="Rules" description="What members accept as they join, and say they are 18 or older. Needed to go live.">
                <x-admin.ui.textarea label="Rules" id="rg-admin-engagement-challenge-rules" :value="$data['rules']" :rows="6" :limit="SaveEngagementChallengeAction::MOST_RULES" :disabled="$joined" hint="Who may take part, the dates, one prize a person, how prizes are checked." wire:model="data.rules" />
            </x-admin.ui.card>
        </div>
    </div>
</div>
