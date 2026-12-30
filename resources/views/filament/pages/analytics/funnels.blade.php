@php
    /*
     * Analytics → Funnels (FunnelsTab): the list of funnels and goals
     * (FunnelList), or the one opened from it, step by step (FunnelScreen),
     * with the people of a step over it (FunnelPeople); and over either the editor of the one being built (FunnelEditor) —
     * each a component of its own, so counting a funnel or typing in the
     * editor never reads the page again. A list or a screen of another
     * period, or that shows something else, is another one: the answer to a
     * count of the one before, still on its way, is let go with it. The
     * control that asked for it is drawn anew with it, and has the focus
     * again; where it is no more, what it led to has it.
     */
    $view = $data['funnel'] === '' ? ['funnel-list', $data['only']] : ['funnel-screen', $data['funnel'], $data['split'], $data['with'], $data['traffic'], $data['before'] ? 'before' : '', $data['over'] ? 'over' : '', $data['inside']];
    $key = implode(' ', [...$view, $data['period'], $data['from'], $data['to']]);
@endphp

<div
    x-data="{
        focused: '',
        remember(control) {
            const choice = control.closest('[role=radiogroup][id]')
            this.focused = choice ? `#${choice.id} [aria-checked=true]` : (control.id && `#${control.id}`)
        },
        restore(drawn, otherwise = null) {
            this.$nextTick(() => {
                if (document.activeElement === document.body && this.focused) {
                    ;(drawn.querySelector(this.focused) ?? (otherwise && drawn.querySelector(otherwise)))?.focus({ preventScroll: true })
                }
            })
        },
    }"
    x-on:focusin="remember($event.target)"
>
    @if ($data['funnel'] === '')
        <livewire:admin.funnel-list :period="$data['period']" :from="$data['from']" :to="$data['to']" :only="$data['only']" :key="$key" />
    @else
        <livewire:admin.funnel-screen :funnel-id="(int) $data['funnel']" :period="$data['period']" :from="$data['from']" :to="$data['to']" :split="$data['split']" :with="$data['with']" :before="$data['before']" :traffic="$data['traffic']" :over="$data['over']" :inside="$data['inside']" :key="$key" />
    @endif
</div>

@if ($data['people'] !== [] && $data['building'] === '')
    <livewire:admin.funnel-people :funnel-id="(int) $data['funnel']" :period="$data['period']" :from="$data['from']" :to="$data['to']" :choice="$data['people']" :at="$data['cameBackFrom']" :q="$data['lookedFor']" :key="implode(' ', ['funnel-people', $data['funnel'], $data['people']['step'], $data['period'], $data['from'], $data['to']])" />
@endif

@if ($data['building'] !== '')
    <livewire:admin.funnel-editor :build="$data['building']" :period="$data['period']" :from="$data['from']" :to="$data['to']" :who="$data['builtFor']" :key="'funnel-editor-'.$data['building'].($data['builtFor'] === [] ? '' : '-'.md5(serialize($data['builtFor'])))" />
@endif
