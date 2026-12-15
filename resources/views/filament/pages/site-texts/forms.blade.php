{{--
    A line's text in one language: one box, or for a line with a number its
    forms one under another, each named by the numbers that choose it. The
    names are the administration's English; the text is the language's own,
    and its :placeholders are isolated left to right, so a right-to-left line
    keeps ":count" whole instead of turning it into "count:". Each form's html
    is the text escaped first and only then marked (SiteTextsPage::marked()).
--}}
@if (count($forms) === 1 && $forms[0]['name'] === null)
    <div class="rg-admin-translation-row__source" lang="{{ $code }}" dir="{{ $direction }}">{!! $forms[0]['html'] !!}</div>
@else
    <dl class="rg-admin-translation-row__source rg-admin-site-text__forms">
        @foreach ($forms as $form)
            <div class="rg-admin-site-text__form">
                <dt>{{ $form['name'] }}</dt>
                <dd lang="{{ $code }}" dir="{{ $direction }}">{!! $form['html'] !!}</dd>
            </div>
        @endforeach
    </dl>
@endif
