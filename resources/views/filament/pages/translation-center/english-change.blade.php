{{--
    What changed in a text's English since something was made from it — a
    translation saved, a site text checked (EnglishChange): the changed
    sentences, the words taken out and put in marked, and a note when the text
    is long. Shared by Translation Center's two lists.
--}}
<div class="rg-admin-translation-row__changes" lang="en">
    @if ($change->changed === 0)
        <p class="rg-admin-translation-row__change-more">Only spaces or line breaks changed: check the translation keeps the ones that matter.</p>
    @endif
    @foreach ($change->sentences as $sentence)
        <p class="rg-admin-translation-row__change">@foreach ($sentence as $part)@if ($part['kind'] === 'removed')<del><span class="rg-admin-sr-only">Removed: </span>{{ $part['text'] }}</del>@elseif ($part['kind'] === 'added')<ins><span class="rg-admin-sr-only">Added: </span>{{ $part['text'] }}</ins>@else{{ $part['text'] }}@endif{{-- --}}@endforeach</p>
    @endforeach
    @if ($change->unlisted() > 0)
        <p class="rg-admin-translation-row__change-more">and {{ $change->unlisted() }} more {{ \Illuminate\Support\Str::plural('sentence', $change->unlisted()) }}</p>
    @endif
</div>
@if ($change->long && $change->changed > 0)
    <p class="rg-admin-translation-row__change-note">A long text: read the whole translation again, since a change can alter the sentences around it.</p>
@endif
