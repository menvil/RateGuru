{{--
    A line's text in one language, drawn by the browser: one box, or for a
    line with a number its forms one under another, each named by the
    numbers that choose it. forms is the expression for the line's forms
    (text.english, text.translation, text.checked), when an optional condition
    for drawing them at all. The names are the administration's English; the
    text is the language's own, and its :placeholders are isolated left to
    right, so a right-to-left line keeps ":count" whole instead of turning it
    into "count:". marked() escapes each form first and only then marks it,
    as SiteTextsPage::marked() does.
--}}
@php
    $when = isset($when) ? "({$when}) && " : '';
@endphp
<template x-if="{{ $when }}single({{ $forms }})">
    <div class="rg-admin-translation-row__source" lang="{{ $code }}" dir="{{ $direction }}" x-html="marked({{ $forms }}[0].text)"></div>
</template>
<template x-if="{{ $when }}named({{ $forms }})">
    <dl class="rg-admin-translation-row__source rg-admin-site-text__forms">
        <template x-for="(form, index) in {{ $forms }}" x-bind:key="index">
            <div class="rg-admin-site-text__form">
                <dt x-text="form.name"></dt>
                <dd lang="{{ $code }}" dir="{{ $direction }}" x-html="marked(form.text)"></dd>
            </div>
        </template>
    </dl>
</template>
