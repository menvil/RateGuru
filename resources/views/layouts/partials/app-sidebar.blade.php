<aside data-testid="app-sidebar" class="hidden w-60 shrink-0 flex-col border-e border-rg-border bg-rg-sidebar px-4 py-5 lg:sticky lg:top-[60px] lg:flex lg:h-[calc(100vh-60px)] lg:overflow-y-auto lg:overscroll-contain">
    @include('layouts.partials.app-sidebar-content', ['cookieNotice' => $cookieNoticeDue ?? false])
</aside>
