@extends('layouts.app')

@section('title', $title)
@section('description', __('seo.pages.'.$pageKey, ['site' => $siteName]))

@section('content')
    <article
        class="mx-auto max-w-[820px]"
        data-testid="static-page"
        data-page="{{ $pageKey }}"
    >
        <p class="text-sm font-medium uppercase tracking-normal text-rg-accent2">
            <bdi>{{ $siteName }}</bdi>
        </p>

        {{-- The page's standard title (ui.page_titles): the site's own words, in the page's direction. --}}
        <h1 class="mt-3 text-xl font-bold text-rg-text">
            {{ $title }}
        </h1>

        @if ($pageKey === 'cookies')
            <x-cookie-settings :off="\App\Support\Privacy\MeasurementChoice::isOff(request())" />
        @endif

        <x-ui.card variant="panel" class="mt-6">
            {{-- Markdown, its HTML stripped (PageMarkdown): the page's own text, never markup. --}}
            <div {{ \App\Support\Locale\WrittenText::dir($content) }} class="rg-page-prose text-sm leading-6 text-rg-text2" data-testid="static-page-content">
                {{ \App\Support\Pages\PageMarkdown::toHtml($content) }}
            </div>
        </x-ui.card>
    </article>
@endsection
