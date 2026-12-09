{{--
    Under Final title or Final description: the text the administrator gave —
    typed, or an option chosen — in a language the post no longer has stays
    as it is when the post is written again in its language, and says so
    while the field still holds that very text (EditsStudioPlan::$ownTexts).
    Changed by hand, or replaced by an option, it says nothing more. The field
    is compared trimmed as the server trims the text it keeps
    (EditsStudioPlan::ownText()), non-breaking spaces and all.
--}}
@php($kept = $ownTextsShown[$field] ?? null)
@if ($kept !== null)
    <div
        class="rg-admin-studio__own-text"
        wire:key="studio-own-{{ $field }}-{{ md5($kept['text']) }}-{{ $kept['language'] }}"
        x-data
        x-show="String($wire.{{ $model }} ?? '').trim() === @js($kept['text'])"
        data-testid="studio-own-{{ $field }}"
    >
        <x-admin.ui.inline-notice tone="info">Your {{ $noun }} was given in {{ $kept['languageName'] }}, and the post is in {{ $postLanguageName }} now. It stays as you gave it: choose or type one in {{ $postLanguageName }}.</x-admin.ui.inline-notice>
    </div>
@endif
