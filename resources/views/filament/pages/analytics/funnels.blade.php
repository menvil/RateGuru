@php
    /*
     * Analytics → Funnels (FunnelsTab): the list of funnels and goals
     * (FunnelList), and over it the editor of the one being built
     * (FunnelEditor) — each a component of its own, so counting a funnel or
     * typing in the editor never reads the page again. A list of another
     * period, or of goals alone, is another list: the answer to a count of the
     * one before, still on its way, is let go with it. The control that asked
     * for it is drawn anew with it, and has the focus again.
     */
@endphp

<div
    x-data="{
        focused: '',
        remember(control) {
            const choice = control.closest('[role=radiogroup][id]')
            this.focused = choice ? `#${choice.id} [aria-checked=true]` : (control.id && `#${control.id}`)
        },
        restore(drawn) {
            this.$nextTick(() => document.activeElement === document.body && this.focused && drawn.querySelector(this.focused)?.focus({ preventScroll: true }))
        },
    }"
    x-on:focusin="remember($event.target)"
>
    <livewire:admin.funnel-list :period="$data['period']" :from="$data['from']" :to="$data['to']" :only="$data['only']" :key="implode(' ', ['funnel-list', $data['period'], $data['from'], $data['to'], $data['only']])" />
</div>

@if ($data['building'] !== '')
    <livewire:admin.funnel-editor :build="$data['building']" :period="$data['period']" :from="$data['from']" :to="$data['to']" :key="'funnel-editor-'.$data['building']" />
@endif
