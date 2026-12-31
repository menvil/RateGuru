<?php

use App\Models\RatingGroup;
use Carbon\CarbonImmutable;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Js;
use Illuminate\View\ViewException;

/**
 * The x-admin.ui.* components: the semantics and accessibility baseline every
 * Admin v2 screen inherits from them.
 */
it('draws decorative icons hidden from assistive technology, and named ones as images', function () {
    $this->blade('<x-admin.ui.icon name="flag" />')
        ->assertSee('aria-hidden="true"', false)
        ->assertSee('stroke-width="1.75"', false)
        ->assertDontSee('role="img"', false);

    $this->blade('<x-admin.ui.icon name="hard-drive" :size="18" label="Media diagnostics" />')
        ->assertSee('role="img"', false)
        ->assertSee('aria-label="Media diagnostics"', false)
        ->assertSee('width="18"', false)
        ->assertDontSee('aria-hidden', false);
});

it('keeps an icon with a blank label decorative', function () {
    $this->blade('<x-admin.ui.icon name="flag" label="" />')
        ->assertSee('aria-hidden="true"', false)
        ->assertDontSee('role="img"', false)
        ->assertDontSee('<title>', false);
});

it('draws the icons Growth → Experiments uses with the reference’s Lucide geometry', function (string $name, string $geometry) {
    $this->blade('<x-admin.ui.icon name="'.$name.'" />')->assertSee($geometry, false);
})->with([
    'flask-conical' => ['flask-conical', '<path d="M10 2v7.527a2 2 0 0 1-.211.896L4.72 20.55a1 1 0 0 0 .9 1.45h12.76a1 1 0 0 0 .9-1.45l-5.069-10.127A2 2 0 0 1 14 9.527V2"/>'],
    'user-round' => ['user-round', '<circle cx="12" cy="8" r="5"/><path d="M20 21a8 8 0 0 0-16 0"/>'],
    'user-check' => ['user-check', '<polyline points="16 11 18 13 22 9"/>'],
    'history' => ['history', '<path d="M3 12a9 9 0 1 0 9-9 9.75 9.75 0 0 0-6.74 2.74L3 8"/>'],
    'route' => ['route', '<path d="M9 19h8.5a3.5 3.5 0 0 0 0-7h-11a3.5 3.5 0 0 1 0-7H15"/>'],
]);

it('draws the icons Growth → Analytics uses with the reference’s Lucide geometry', function (string $name, string $geometry) {
    $this->blade('<x-admin.ui.icon name="'.$name.'" />')->assertSee($geometry, false);
})->with([
    'circle-help' => ['circle-help', '<path d="M9.09 9a3 3 0 0 1 5.83 1c0 2-3 3-3 3"/><path d="M12 17h.01"/>'],
    'circle-pause' => ['circle-pause', '<line x1="10" x2="10" y1="15" y2="9"/><line x1="14" x2="14" y1="15" y2="9"/>'],
    'hourglass' => ['hourglass', '<path d="M17 22v-4.172a2 2 0 0 0-.586-1.414L12 12l-4.414 4.414A2 2 0 0 0 7 17.828V22"/>'],
    'scale' => ['scale', '<path d="M3 7h2c2 0 5-1 7-2 2 1 5 2 7 2h2"/>'],
    'map-pin' => ['map-pin', '<path d="M20 10c0 4.993-5.539 10.193-7.399 11.799a1 1 0 0 1-1.202 0C9.539 20.193 4 14.993 4 10a8 8 0 0 1 16 0"/><circle cx="12" cy="10" r="3"/>'],
    'plug' => ['plug', '<path d="M18 8v5a4 4 0 0 1-4 4h-4a4 4 0 0 1-4-4V8Z"/>'],
    'unplug' => ['unplug', '<path d="m12 6 6 6 2.3-2.3a2.4 2.4 0 0 0 0-3.4l-2.6-2.6a2.4 2.4 0 0 0-3.4 0Z"/>'],
    'filter' => ['filter', '<path d="M10 20a1 1 0 0 0 .553.895l2 1A1 1 0 0 0 14 21v-7a2 2 0 0 1 .517-1.341L21.74 4.67A1 1 0 0 0 21 3H3a1 1 0 0 0-.742 1.67l7.225 7.989A2 2 0 0 1 10 14z"/>'],
    'link-2' => ['link-2', '<path d="M15 7h2a5 5 0 1 1 0 10h-2"/>'],
    'radio' => ['radio', '<circle cx="12" cy="12" r="2"/>'],
    'copy-plus' => ['copy-plus', '<path d="M4 16c-1.1 0-2-.9-2-2V4c0-1.1.9-2 2-2h10c1.1 0 2 .9 2 2"/>'],
    'repeat' => ['repeat', '<path d="M3 11v-1a4 4 0 0 1 4-4h14"/>'],
    'mouse-pointer-click' => ['mouse-pointer-click', '<path d="M7.2 2.2 8 5.1"/>'],
    'badge-check' => ['badge-check', '<path d="m9 12 2 2 4-4"/>'],
    'mail-check' => ['mail-check', '<path d="m16 19 2 2 4-4"/>'],
]);

it('fails loudly on an icon it does not have', function () {
    $this->blade('<x-admin.ui.icon name="no-such-icon" />');
})->throws(ViewException::class, 'Unknown admin icon [no-such-icon]');

it('renders buttons as real buttons, links as links, and disabled ones as disabled', function () {
    $this->blade('<x-admin.ui.button variant="primary">Save changes</x-admin.ui.button>')
        ->assertSee('<button type="button"', false)
        ->assertSee('rg-admin-button--primary', false);

    $this->blade('<x-admin.ui.button href="/admin/languages">Open</x-admin.ui.button>')
        ->assertSee('<a href="/admin/languages"', false);

    expect((string) $this->blade('<x-admin.ui.button href="/admin/languages" disabled>Open</x-admin.ui.button>'))
        ->toMatch('/<button\b[^>]*\sdisabled[\s>\/]/')
        ->not->toContain('href=');

    $this->blade('<x-admin.ui.button variant="danger" size="sm" icon="check">Finalize removal</x-admin.ui.button>')
        ->assertSee('rg-admin-button--danger', false)
        ->assertSee('rg-admin-button--sm', false)
        ->assertSee('width="14"', false);
});

it('offers exactly the button variants of the contract', function (string $variant) {
    $this->blade('<x-admin.ui.button :variant="$variant">Go</x-admin.ui.button>', ['variant' => $variant])
        ->assertSee("rg-admin-button--{$variant}", false);
})->with(['primary', 'secondary', 'ghost', 'danger']);

it('rejects a button variant outside the contract', function () {
    $this->blade('<x-admin.ui.button variant="link">Go</x-admin.ui.button>');
})->throws(ViewException::class, 'Unknown admin button variant [link]');

it('names icon-only buttons for screen readers and as a tooltip', function () {
    $this->blade('<x-admin.ui.icon-button icon="ellipsis" label="More actions" variant="ghost" size="sm" />')
        ->assertSee('aria-label="More actions"', false)
        ->assertSee('title="More actions"', false)
        ->assertSee('<button type="button"', false);
});

it('draws badges by tone only, with a decorative dot', function (string $tone) {
    $this->blade('<x-admin.ui.badge :tone="$tone" dot>Label</x-admin.ui.badge>', ['tone' => $tone])
        ->assertSee("rg-admin-badge--{$tone}", false)
        ->assertSee('<span class="rg-admin-badge__dot" aria-hidden="true"></span>', false)
        ->assertSee('Label');
})->with(['success', 'warning', 'danger', 'neutral', 'outline', 'info']);

it('knows tones, not statuses', function () {
    $this->blade('<x-admin.ui.badge tone="published">Published</x-admin.ui.badge>');
})->throws(ViewException::class, 'Unknown admin badge tone [published]');

it('ties a text field to its label and its hint', function () {
    $this->blade('<x-admin.ui.text-field label="Name" name="name" hint="Shown on the public profile." :required="true" />')
        ->assertSee('<label for="rg-admin-field-name"', false)
        ->assertSee('id="rg-admin-field-name"', false)
        ->assertSee('aria-describedby="rg-admin-field-name-hint"', false)
        ->assertSee('required', false)
        ->assertSee('Required');
});

it('marks an invalid text field and says what to do instead of the hint', function () {
    $this->blade('<x-admin.ui.text-field label="Username" name="username" hint="Public as @biscuit_mum." error="biscuit_mum is already taken." />')
        ->assertSee('aria-invalid="true"', false)
        ->assertSee('aria-describedby="rg-admin-field-username-error"', false)
        ->assertSee('biscuit_mum is already taken.')
        ->assertDontSee('Public as @biscuit_mum.');
});

it('keeps a caller\'s own description alongside the field\'s hint', function () {
    $view = (string) $this->blade('<x-admin.ui.text-field label="Name" name="name" hint="Shown publicly." aria-describedby="name-policy" />');

    expect(substr_count($view, 'aria-describedby='))->toBe(1)
        ->and($view)->toContain('aria-describedby="name-policy rg-admin-field-name-hint"');

    $view = (string) $this->blade('<x-admin.ui.textarea label="Note" name="note" :limit="10" aria-describedby="note-policy" />');

    expect(substr_count($view, 'aria-describedby='))->toBe(1)
        ->and($view)->toContain('aria-describedby="note-policy rg-admin-field-note-counter"');

    // "0" is a valid ID reference and must survive the merge.
    expect((string) $this->blade('<x-admin.ui.text-field label="Code" name="code" aria-describedby="0" />'))
        ->toContain('aria-describedby="0"');
});

it('counts characters the way the server does, as code points', function () {
    // mb_strlen on the server and Array.from in the browser both count an
    // emoji as one character; a UTF-16 .length would count it as two.
    $this->blade('<x-admin.ui.textarea label="Note" name="note" :limit="10" value="🐶 Rex" />')
        ->assertSee('5 / 10')
        ->assertSee('length = Array.from($event.target.value).length', false);
});

it('really disables a disabled field', function () {
    $view = (string) $this->blade('<x-admin.ui.text-field label="Email" name="email" disabled />');

    // The input itself carries the attribute; the frame's class alone would not disable anything.
    expect($view)->toContain('rg-admin-input--disabled')
        ->toMatch('/<input\b[^>]*\sdisabled[\s>\/]/');
});

it('counts a textarea against its limit and marks it once over', function () {
    $this->blade('<x-admin.ui.textarea label="Reason" name="reason" :limit="500" :required="false" />')
        ->assertSee('0 / 500')
        ->assertSee('Optional')
        ->assertSee('aria-describedby="rg-admin-field-reason-counter"', false);

    $this->blade('<x-admin.ui.textarea label="Label" name="label" :limit="4" value="Too long" error="4 over the limit" />')
        ->assertSee('8 / 4')
        ->assertSee('rg-admin-field__counter--over', false)
        ->assertSee('rg-admin-textarea--invalid', false)
        ->assertSee('aria-describedby="rg-admin-field-label-counter rg-admin-field-label-error"', false);
});

it('draws unsaved drafts in their own textarea tones', function (string $tone) {
    $this->blade('<x-admin.ui.textarea label="Tagline" name="tagline" :tone="$tone" />', ['tone' => $tone])
        ->assertSee("rg-admin-textarea--{$tone}", false);
})->with(['info', 'changed']);

it('labels a search field by what it searches and hands bindings to the input', function () {
    $this->blade('<x-admin.ui.search-field placeholder="Search title, author or post ID" wire:model.live="search" class="rg-admin-toolbar__search" />')
        ->assertSee('aria-label="Search title, author or post ID"', false)
        ->assertSee('type="search"', false)
        ->assertSee('wire:model.live="search"', false)
        ->assertSee('<label class="rg-admin-search rg-admin-toolbar__search">', false);
});

it('gives a clearable search field a clear button for its input, in a frame that is not a label', function () {
    $html = (string) $this->blade('<x-admin.ui.search-field placeholder="Search language or locale code" id="rg-admin-languages-search" x-model="query" class="rg-admin-toolbar__search" clearable />');

    $dom = new DOMDocument;
    @$dom->loadHTML($html);
    $xpath = new DOMXPath($dom);
    $frame = $xpath->query('//*[contains(@class, "rg-admin-search ")]')->item(0);
    $clear = $xpath->query('//button[contains(@class, "rg-admin-search__clear")]')->item(0);

    // A button may not sit inside a label, so the frame is a div of its own.
    expect($frame?->nodeName)->toBe('div')
        ->and($frame->getAttribute('class'))->toBe('rg-admin-search rg-admin-toolbar__search')
        ->and($frame->hasAttribute('x-data'))->toBeTrue()
        ->and($xpath->query('//label')->length)->toBe(0);

    // The bindings still land on the input, and the button names what it does and what it acts on.
    expect($xpath->query('//input[@id="rg-admin-languages-search"][@x-model="query"][@type="search"]')->length)->toBe(1)
        ->and($clear?->getAttribute('type'))->toBe('button')
        ->and($clear->getAttribute('aria-label'))->toBe('Clear search')
        ->and($clear->getAttribute('aria-controls'))->toBe('rg-admin-languages-search')
        ->and($clear->getAttribute('x-on:click'))->toContain("dispatchEvent(new Event('input', { bubbles: true }))")->toContain('focus()');
});

it('draws no clear button on a search field that does not ask for one', function () {
    expect((string) $this->blade('<x-admin.ui.search-field placeholder="Search" />'))
        ->toContain('<label class="rg-admin-search">')
        ->not->toContain('rg-admin-search__clear')
        ->not->toContain('x-data');
});

it('shows the clear button only while the field holds text', function () {
    $css = adminComponentRules();

    expect($css)->toContain(".rg-admin-search__control:placeholder-shown ~ .rg-admin-search__clear {\n        display: none;\n    }");
});

it('renders status tabs as links with the current one marked, or as toggles', function () {
    $links = $this->blade('<x-admin.ui.tabs label="Post status" active="pending" :items="$items" />', ['items' => [
        ['id' => 'all', 'label' => 'All', 'count' => '1,262', 'href' => '?status=all'],
        ['id' => 'pending', 'label' => 'Pending', 'count' => 8, 'href' => '?status=pending'],
    ]])->assertSee('<nav aria-label="Post status"', false);

    expect((string) $links)
        ->toMatch('/href="\?status=pending" class="rg-admin-tab"\s+aria-current="page"/')
        ->not->toMatch('/href="\?status=all" class="rg-admin-tab"\s+aria-current/');

    $this->blade('<x-admin.ui.tabs active="missing" :items="$items" />', ['items' => [
        ['id' => 'missing', 'label' => 'Missing only'],
        ['id' => 'all', 'label' => 'All'],
    ]])
        ->assertSee('aria-pressed="true"', false)
        ->assertSee('aria-pressed="false"', false);
});

it('lets an in-place filter wire each toggle tab to its action', function () {
    $this->blade('<x-admin.ui.tabs active="missing" :items="$items" />', ['items' => [
        ['id' => 'missing', 'label' => 'Missing only', 'attributes' => ['wire:click' => "\$set('mode', 'missing')"]],
        ['id' => 'all', 'label' => 'All', 'attributes' => ['wire:click' => "\$set('mode', 'all')"]],
    ]])
        ->assertSee('class="rg-admin-tab" wire:click="$set(\'mode\', \'missing\')" aria-pressed="true"', false)
        ->assertSee('class="rg-admin-tab" wire:click="$set(\'mode\', \'all\')" aria-pressed="false"', false);
});

it('gives every notice tone its own icon, so the tone is not carried by colour alone', function (string $tone, string $path) {
    $this->blade('<x-admin.ui.inline-notice :tone="$tone">Explained.</x-admin.ui.inline-notice>', ['tone' => $tone])
        ->assertSee("rg-admin-notice--{$tone}", false)
        ->assertSee($path, false);
})->with([
    ['info', '<path d="M12 16v-4"/>'],
    ['warning', '<line x1="12" x2="12" y1="8" y2="12"/>'],
    ['danger', '<path d="M12 9v4"/>'],
    ['success', '<path d="m9 12 2 2 4-4"/>'],
]);

it('tells a finished queue from an empty search', function () {
    $this->blade('<x-admin.ui.empty-state icon="circle-check" tone="success" title="The queue is clear">Every post has been reviewed.</x-admin.ui.empty-state>')
        ->assertSee('rg-admin-empty-state__icon--success', false)
        ->assertSee('<h3 class="rg-admin-empty-state__title">The queue is clear</h3>', false)
        ->assertSee('Every post has been reviewed.');
});

it('hides skeleton bars from assistive technology', function () {
    $this->blade('<x-admin.ui.skeleton width="62%" height="10px" />')
        ->assertSee('aria-hidden="true"', false)
        ->assertSee('width: 62%; height: 10px;', false);
});

it('keeps a skeleton\'s size when the caller adds a style of its own', function () {
    $view = (string) $this->blade('<x-admin.ui.skeleton width="40px" height="40px" style="margin-top: 4px" />');

    expect(substr_count($view, 'style='))->toBe(1)
        ->and($view)->toContain('margin-top: 4px')
        ->toContain('width: 40px')
        ->toContain('height: 40px');
});

it('draws a card with a header, a body and a read-only footer', function () {
    $this->blade('<x-admin.ui.card title="Profile" description="Public identity."><p>Fields</p><x-slot:footer>Translations are edited in Translation Center.</x-slot:footer></x-admin.ui.card>')
        ->assertSeeInOrder(['rg-admin-card__header', 'Profile', 'Public identity.', 'rg-admin-card__body', 'Fields', 'rg-admin-card__footer', 'Translations are edited in Translation Center.'], false);
});

// Overlays and feedback ------------------------------------------------------------

it('draws a confirmation dialog named by its title and described by its body', function () {
    $view = (string) $this->blade(<<<'BLADE'
        <x-admin.ui.confirm-dialog id="disable-language" title="Disable German?" x-on:dismiss="$wire.closeConfirmation()">
            <p>Visitors currently using German will get their browser's language.</p>
            <x-slot:actions>
                <x-admin.ui.button x-on:click="dismiss()">Cancel</x-admin.ui.button>
                <x-admin.ui.button variant="primary">Disable German</x-admin.ui.button>
            </x-slot:actions>
        </x-admin.ui.confirm-dialog>
        BLADE);

    expect($view)
        ->toContain('role="dialog"')
        ->toContain('aria-modal="true"')
        ->toContain('aria-labelledby="disable-language-title"')
        ->toContain('<h2 id="disable-language-title" class="rg-admin-dialog__title">Disable German?</h2>')
        ->toContain('aria-describedby="disable-language-description"')
        ->toMatch('/id="disable-language-description"[^>]*><p>Visitors currently using German/')
        // The screen hears about a dismissal; it does not have to wire Escape or the scrim itself.
        ->toContain('x-on:dismiss="$wire.closeConfirmation()"')
        ->toContain('x-on:keydown.escape.prevent.stop="dismiss()"')
        ->toContain('x-on:mousedown.self="if ($event.offsetX < $el.clientWidth) dismiss()"')
        // Focus moves in, cannot leave and goes back; the page behind is hidden, and kept still by the layer's
        // counted lock rather than the trap's own, which two overlays removed by one answer leave on.
        ->toContain('x-trap.inert="! closing"')
        ->toContain('x-admin-scroll-lock="! closing"')
        ->not->toContain('noscroll')
        // A click on its text keeps focus in the panel, where Escape reaches it.
        ->toMatch('/role="dialog"[^>]*tabindex="-1"/')
        ->toContain('aria-label="Close"')
        ->toMatch('/rg-admin-button--primary[^>]*>\s*Disable German\s*<\/button>/');
});

it('gives each confirmation tone its own circle and icon', function (string $tone, string $path) {
    $this->blade('<x-admin.ui.confirm-dialog :tone="$tone" title="Sure?">Body.</x-admin.ui.confirm-dialog>', ['tone' => $tone])
        ->assertSee("rg-admin-dialog__icon--{$tone}", false)
        ->assertSee($path, false);
})->with([
    'default' => ['default', '<path d="M12 16v-4"/>'],
    'warning' => ['warning', '<line x1="12" x2="12" y1="8" y2="12"/>'],
    'danger' => ['danger', '<path d="m21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3"/>'],
]);

it('rejects a confirmation tone it does not have', function () {
    $this->blade('<x-admin.ui.confirm-dialog tone="info" title="Sure?">Body.</x-admin.ui.confirm-dialog>');
})->throws(ViewException::class, 'Unknown admin dialog tone [info]');

it('puts a dialog\'s details and footnote where the slots say, and a blocked one needs no confirm', function () {
    $view = (string) $this->blade(<<<'BLADE'
        <x-admin.ui.confirm-dialog tone="warning" title="Dogs can’t be deleted">
            612 posts are filed under Dogs.
            <x-slot:details><x-admin.ui.inline-notice>Deactivate it instead.</x-admin.ui.inline-notice></x-slot:details>
            <x-slot:footnote>Nothing has changed.</x-slot:footnote>
            <x-slot:actions><x-admin.ui.button x-on:click="dismiss()">Close</x-admin.ui.button></x-slot:actions>
        </x-admin.ui.confirm-dialog>
        BLADE);

    expect($view)->toMatch('/rg-admin-dialog__details">\s*<div class="rg-admin-notice/')
        ->toMatch('/rg-admin-dialog__footnote">Nothing has changed\.<\/span>/')
        ->not->toContain('rg-admin-button--primary');
});

it('draws a drawer as a labelled dialog with a close button, 448 wide or 480 for long lists', function () {
    $view = (string) $this->blade(<<<'BLADE'
        <x-admin.ui.drawer id="missing" title="Missing in German" subtitle="de · 82% project content" wide x-on:dismiss="$wire.closeMissing()">
            <x-slot:leading>🇩🇪</x-slot:leading>
            <p>Categories</p>
            <x-slot:footer>Visitors see the English text wherever a translation is missing.</x-slot:footer>
        </x-admin.ui.drawer>
        BLADE);

    expect($view)
        ->toContain('role="dialog"')
        ->toContain('aria-modal="true"')
        ->toContain('aria-labelledby="missing-title"')
        ->toContain('<h2 id="missing-title" class="rg-admin-drawer__title">Missing in German</h2>')
        ->toContain('aria-describedby="missing-subtitle"')
        ->toContain('class="rg-admin-drawer rg-admin-drawer--wide"')
        ->toContain('<span class="rg-admin-drawer__leading" aria-hidden="true">🇩🇪</span>')
        ->toMatch('/rg-admin-drawer__body">\s*<p>Categories<\/p>/')
        ->toMatch('/rg-admin-drawer__footer">Visitors see the English text/')
        ->toContain('class="rg-admin-drawer-scrim" x-on:mousedown="dismiss()" aria-hidden="true"')
        ->toContain('x-on:keydown.escape.prevent.stop="dismiss()"')
        ->toContain('x-trap.inert="! closing"')
        ->toContain('x-admin-scroll-lock="! closing"')
        ->not->toContain('noscroll')
        ->toMatch('/role="dialog"[^>]*tabindex="-1"/')
        ->toContain('aria-label="Close"');

    expect((string) $this->blade('<x-admin.ui.drawer title="Edit category">Body</x-admin.ui.drawer>'))
        ->toContain('class="rg-admin-drawer"')
        ->not->toContain('aria-describedby');
});

it('announces each toast once, from regions that are always there', function () {
    $view = (string) $this->blade('<x-admin.ui.toast-stack />');

    expect($view)
        ->toContain('aria-label="Notifications"')
        ->toContain('role="status"')
        ->toContain('role="alert"')
        // The toasts themselves are not live regions, so nothing is heard twice.
        ->and(substr_count($view, 'role="status"') + substr_count($view, 'role="alert"'))->toBe(2)
        ->and($view)->not->toContain('aria-live');
});

it('raises a toast from a browser event, keeps three at most, and lets each be dismissed by name', function () {
    $view = (string) $this->blade('<x-admin.ui.toast-stack />');

    expect($view)
        ->toContain('x-on:rg-admin-toast.window="push($event.detail)"')
        ->toContain('x-data="rgAdminToastStack({ duration: 5200 })"')
        ->toContain('aria-label="Dismiss"')
        ->toContain('aria-label="Success"')
        ->toContain('aria-label="Error"')
        ->toContain('aria-label="Info"')
        // A Livewire re-render around it does not wipe the toasts on screen.
        ->toContain('wire:ignore')
        ->and((string) file_get_contents(resource_path('js/admin/toast-stack.js')))
        ->toContain("['success', 'error', 'info'].includes(detail?.tone) ? detail.tone : 'success'")
        ->toContain('this.toasts = [...this.toasts.slice(-2), toast];');

    expect((string) $this->blade('<x-admin.ui.toast-stack :duration="300" />'))->toContain('x-data="rgAdminToastStack({ duration: 300 })"');
});

it('offers Undo on a toast as a browser event the screen listens for, which takes the toast away', function () {
    $view = (string) $this->blade('<x-admin.ui.toast-stack />');

    expect($view)
        ->toContain('<template x-if="toast.action">')
        ->toMatch('/<button type="button" class="rg-admin-toast__action" x-text="toast.action.label" x-on:click="act\(toast\)"><\/button>/')
        ->and((string) file_get_contents(resource_path('js/admin/toast-stack.js')))
        // Only a label and an event make an action; anything else raises a plain toast.
        ->toContain("typeof detail?.action?.label === 'string' && typeof detail?.action?.event === 'string' && detail.action.event !== ''")
        ->toContain('this.$dispatch(toast.action.event, toast.action.params);')
        ->toMatch('/act\(toast\) \{[^}]*this\.remove\(toast\.id\)/');
});

it('leaves closing to the screen that has something to ask first', function () {
    expect((string) $this->blade('<x-admin.ui.drawer title="Edit category">Body</x-admin.ui.drawer>'))->toContain('x-data="rgAdminOverlay({ asks: false })"')
        ->and((string) $this->blade('<x-admin.ui.drawer title="Edit funnel" asks>Body</x-admin.ui.drawer>'))->toContain('x-data="rgAdminOverlay({ asks: true })"');

    // Asked, the layer only dispatches; otherwise it hides first.
    expect(preg_replace('/\s+/', ' ', str((string) file_get_contents(resource_path('js/admin/overlay.js')))->between('dismiss() {', 'destroy() {')->toString()))
        ->toContain("if (! config.asks) { this.hide(); } this.\$dispatch('dismiss');");
});

it('lays both overlays on one layer that dismisses, hides and finds focus a home', function () {
    $view = (string) $this->blade('<x-admin.ui.overlay class="rg-admin-dialog-layer" x-on:dismiss="open = false">Panel</x-admin.ui.overlay>');

    expect($view)
        ->toContain('class="rg-admin rg-admin-dialog-layer"')
        ->toContain('x-on:dismiss="open = false"')
        ->toContain('x-show="! closing"')
        ->toContain('x-on:keydown.escape.prevent.stop="dismiss()"')
        ->toContain('x-data="rgAdminOverlay({ asks: false })"')
        ->and((string) file_get_contents(resource_path('js/admin/overlay.js')))
        ->toContain("this.\$dispatch('dismiss');")
        // The opener gone with the change it confirmed: focus goes to the heading, not nowhere.
        ->toContain("document.querySelector('main h1')");
});

it('draws a segmented control as a radio group with one checked option, reachable by Tab', function () {
    $html = (string) $this->blade('<x-admin.ui.segmented label="Show" :options="$options" value="all" x-model="mode" />', [
        'options' => ['missing' => 'Missing only', 'all' => 'All'],
    ]);

    expect($html)
        ->toContain('role="radiogroup"')
        ->toContain('aria-label="Show"')
        ->toContain("x-data=\"rgAdminRadioGroup({ selected: 'all', values: JSON.parse('[\\u0022missing\\u0022,\\u0022all\\u0022]') })\"")
        ->toContain('x-modelable="selected"')
        ->toContain('x-model="mode"')
        ->toContain('x-on:keydown.arrow-right.prevent="move(1)"')
        ->toContain('x-on:keydown.home.prevent')
        ->and(substr_count($html, 'role="radio"'))->toBe(2)
        // Only the checked option takes Tab; the arrows move the choice.
        ->and($html)->toMatch('/aria-checked="false"\s+tabindex="-1"[^>]*>\s*<span class="rg-admin-segmented__label" data-label="Missing only">/')
        ->and($html)->toMatch('/aria-checked="true"\s+tabindex="0"[^>]*>\s*<span class="rg-admin-segmented__label" data-label="All">/');
});

it('leads each segmented option with the icon it is given', function () {
    $html = (string) $this->blade('<x-admin.ui.segmented label="Sort" :options="[\'hot\' => \'Hot\', \'new\' => \'New\']" :icons="[\'hot\' => \'flame\']" value="hot" />');

    expect($html)->toMatch('/<svg[^>]*>.*?<\/svg>\s*(<!--.*?-->\s*)*<span class="rg-admin-segmented__label" data-label="Hot">/s')
        ->and(substr_count($html, '<svg'))->toBe(1);
});

it('checks the first option of a segmented control whose value is none of them', function () {
    $html = (string) $this->blade('<x-admin.ui.segmented label="Show" :options="[\'missing\' => \'Missing only\', \'all\' => \'All\']" value="everything" />');

    expect($html)->toMatch('/aria-checked="true"\s+tabindex="0"[^>]*>\s*<span class="rg-admin-segmented__label" data-label="Missing only">/');
});

it('holds a segmented control to two to four options', function (array $options) {
    $this->blade('<x-admin.ui.segmented label="Show" :options="$options" />', ['options' => $options]);
})->with([
    'one' => [['all' => 'All']],
    'five' => [['a' => 'A', 'b' => 'B', 'c' => 'C', 'd' => 'D', 'e' => 'E']],
])->throws(ViewException::class, 'A segmented control has two to four options.');

it('draws a filter dropdown as a menu button reading “Field: value”, with live counts', function () {
    $html = (string) $this->blade('<x-admin.ui.filter-dropdown id="section" label="Section" :options="$options" value="tags" x-model="section" />', ['options' => [
        ['value' => '', 'label' => 'All sections', 'trigger' => 'All'],
        ['value' => 'categories', 'label' => 'Categories', 'count' => '2 missing'],
        ['value' => 'tags', 'label' => 'Tags', 'count' => '0 missing', 'liveCount' => "missingIn('tags') + ' missing'"],
    ]]);

    expect($html)
        ->toContain('aria-haspopup="menu"')
        ->toContain('aria-expanded="false"')
        ->toContain('aria-controls="section-menu"')
        ->toContain('<span>Section: <span x-text="triggers[selected]">Tags</span></span>')
        ->toContain('id="section-menu"')
        ->toContain('role="menu"')
        ->toContain('aria-labelledby="section"')
        ->toContain('x-modelable="selected"')
        ->toContain('x-on:keydown.escape.prevent.stop="close(true)"')
        ->toContain('<span class="rg-admin-filter-dropdown__count">2 missing</span>')
        ->toContain('x-text="missingIn(&#039;tags&#039;) + &#039; missing&#039;"')
        ->and(substr_count($html, 'role="menuitemradio"'))->toBe(3)
        ->and(substr_count($html, 'aria-checked="true"'))->toBe(1);
});

it('draws a searchable combobox: a trigger with the chosen value, a search over a listbox, and a status for no match', function () {
    $html = (string) $this->blade('<x-admin.ui.combobox id="target" label="Target language" :options="$options" value="de" search-placeholder="Search 2 target languages" empty="No installed language matches." />', ['options' => [
        ['value' => 'ru', 'label' => 'Russian — Русский', 'leading' => '🇷🇺', 'meta' => 'ru · enabled · 0 missing', 'trailing' => '100%', 'trailingTone' => 'success', 'badge' => ['label' => 'Enabled', 'tone' => 'success', 'dot' => true]],
        ['value' => 'de', 'label' => 'German — Deutsch', 'leading' => '🇩🇪', 'meta' => 'de · disabled · 4 missing', 'trailing' => '96%', 'badge' => ['label' => 'Disabled', 'tone' => 'neutral', 'dot' => false]],
    ]]);

    expect($html)
        // The trigger: overline, the chosen value and its state.
        ->toContain('id="target-trigger"')
        ->toContain('aria-haspopup="listbox"')
        ->toContain('aria-controls="target-popover"')
        ->toContain('<span class="rg-admin-combobox__overline">Target language</span>')
        ->toContain('x-text="display[selected]?.label">German — Deutsch</span>')
        ->toContain('rg-admin-badge rg-admin-badge--neutral')
        // The search drives the listbox it filters.
        ->toContain('role="combobox"')
        ->toContain('aria-controls="target-listbox"')
        ->toContain('aria-autocomplete="list"')
        ->toContain('x-bind:aria-activedescendant')
        ->toContain('placeholder="Search 2 target languages"')
        ->toContain('id="target-listbox" role="listbox" aria-label="Target language"')
        ->toContain('rg-admin-combobox__option-trailing--success')
        ->toContain('role="status" x-text="anyShown ? \'\' : \'No installed language matches.\'"')
        ->and(substr_count($html, 'role="option"'))->toBe(2)
        ->and($html)->toMatch('/id="target-option-0"\s+role="option"[^>]*aria-selected="false"/')
        ->and($html)->toMatch('/id="target-option-1"\s+role="option"[^>]*aria-selected="true"/');
});

it('lets a screen decide on a combobox choice before it is taken', function () {
    $html = (string) $this->blade('<x-admin.ui.combobox label="Target language" :options="[[\'value\' => \'ru\', \'label\' => \'Russian\']]" x-on:choose="$event.preventDefault()" />');

    expect($html)
        ->toContain('x-data="rgAdminCombobox({')
        ->toContain('x-on:choose="$event.preventDefault()"')
        ->and((string) file_get_contents(resource_path('js/admin/combobox.js')))
        ->toContain("new CustomEvent('choose', { detail: { value }, bubbles: true, cancelable: true });")
        ->toContain('if (this.$root.dispatchEvent(event))');
});

it('leads a combobox of things with an icon instead of a flag, and shows identifiers in mono', function () {
    $html = (string) $this->blade('<x-admin.ui.combobox id="model" label="AI model" :options="$options" value="gpt-5-luna" />', ['options' => [
        ['value' => '', 'label' => 'All models', 'icon' => 'boxes'],
        ['value' => 'gpt-5-luna', 'label' => 'gpt-5-luna', 'icon' => 'cpu', 'mono' => true],
    ]]);

    expect($html)
        ->toContain('<span class="rg-admin-combobox__icon" aria-hidden="true">')
        ->toContain('x-show="display[selected]?.icon === \'cpu\'"')
        ->toContain('x-show="display[selected]?.icon === \'boxes\'"')
        ->not->toContain('rg-admin-combobox__leading')
        ->toContain('class="rg-admin-combobox__value rg-admin-combobox__value--mono"')
        ->toContain('<span class="rg-admin-combobox__option-label rg-admin-combobox__option-label--mono">gpt-5-luna</span>')
        ->and(substr_count($html, 'rg-admin-combobox__option-icon'))->toBe(2)
        // The icon of the option not chosen starts hidden, before Alpine runs.
        ->and($html)->toMatch('/<svg[^>]*style="display: none;?"[^>]*x-show="display\[selected\]\?\.icon === \'boxes\'"/s')
        ->and($html)->not->toContain('style=";"');
});

it('draws a date and time field: a trigger with the moment and how far it is, over a dialog with a calendar, the time and Apply', function () {
    $this->travelTo(CarbonImmutable::parse('2026-10-24 12:00:00', 'UTC'));

    $html = (string) $this->blade('<x-admin.ui.date-time-field label="Publication date and time" id="publish-at" value="2026-10-26T14:00" min="1970-01-02T00:00" max="2038-01-18T23:59" timezone="UTC" :required="false" hint="Any date from 1970 to 2038." wire:model.live="publishAt" />');

    expect($html)
        // The label names the trigger together with the moment it shows; the hint describes it.
        ->toContain('<label for="publish-at" id="publish-at-label" class="rg-admin-label">Publication date and time</label>')
        ->toContain('<span class="rg-admin-field__tag">Optional</span>')
        ->toMatch('/<button\s+type="button"\s+id="publish-at"\s+class="rg-admin-date-time__trigger"\s+aria-haspopup="dialog"\s+aria-expanded="false"\s+aria-controls="publish-at-dialog"\s+aria-labelledby="publish-at-label publish-at-value"\s+aria-describedby="publish-at-hint"/')
        ->toMatch('/x-text="chosen === null \? \'Choose a date and time\' : long\(chosen\)"\s*>Mon 26 Oct 2026 · 14:00<\/span>/')
        ->toMatch('/x-text="chosen === null \? \'\' : relative\(chosen\)\.text"\s*>in 2 days<\/span>/')
        ->toContain('<p id="publish-at-hint" class="rg-admin-hint">Any date from 1970 to 2038.</p>')
        // The value goes both ways through wire:model or x-model, its bounds and the moment the page was drawn with it.
        ->toContain('x-modelable="value"')
        ->toContain('wire:model.live="publishAt"')
        ->toContain('data-now="2026-10-24T12:00:00"')
        ->toContain("min: '1970-01-02T00:00'")
        ->toContain("max: '2038-01-18T23:59'")
        // The dialog: quick picks, the month as a grid of days under its weekdays, the months of a year, the time and Apply.
        ->toMatch('/id="publish-at-dialog"\s+role="dialog"\s+aria-labelledby="publish-at-label"/')
        ->toContain('role="group" aria-label="Quick picks"')
        ->toContain('role="grid" class="rg-admin-date-time__grid" aria-labelledby="publish-at-title"')
        ->toContain('<span role="columnheader" class="rg-admin-date-time__weekday" aria-label="Monday">Mo</span>')
        ->toContain('<span role="columnheader" class="rg-admin-date-time__weekday" aria-label="Sunday">Su</span>')
        ->toContain('role="gridcell"')
        ->toContain('x-bind:aria-current="isToday(day) ? \'date\' : false"')
        ->toContain('x-bind:aria-label="`Months of ${view.year}`"')
        ->toContain('role="group" aria-label="Time"')
        ->toContain('aria-label="Hour earlier"')
        ->toContain('aria-label="Hour later"')
        ->toContain('aria-label="5 minutes earlier"')
        ->toContain('aria-label="5 minutes later"')
        ->toContain('aria-live="polite"')
        ->and(substr_count($html, 'class="rg-admin-date-time__chip"'))->toBe(5)
        ->and($html)->toMatch('/>\s*Cancel\s*<\/button>/')
        ->and($html)->toMatch('/x-bind:disabled="draft === null \|\| ! allowed\(draft\)"[^>]*>\s*Apply\s*<\/button>/');
});

it('says how far a date and time field\'s moment is from now, the past in the due colour, with its seconds when it has any', function (string $value, string $label, string $relative, bool $past) {
    $this->travelTo(CarbonImmutable::parse('2026-10-24 12:00:00', 'UTC'));

    $html = (string) $this->blade('<x-admin.ui.date-time-field label="When" id="when" :value="$value" timezone="UTC" />', ['value' => $value]);

    expect($html)
        ->toMatch('/long\(chosen\)"\s*>'.preg_quote($label, '/').'<\/span>/')
        ->toMatch('/relative\(chosen\)\.text"\s*>'.preg_quote($relative, '/').'<\/span>/')
        ->and(str_contains($html, 'class="rg-admin-date-time__relative rg-admin-date-time__relative--past"'))->toBe($past);
})->with([
    'within the minute' => ['2026-10-24T12:00:40', 'Sat 24 Oct 2026 · 12:00:40', 'Now', false],
    'in hours' => ['2026-10-24T15:10', 'Sat 24 Oct 2026 · 15:10', 'in 3 h', false],
    'in days' => ['2026-10-26T14:00', 'Mon 26 Oct 2026 · 14:00', 'in 2 days', false],
    'minutes ago' => ['2026-10-24T11:15', 'Sat 24 Oct 2026 · 11:15', '45 min ago · in the past', true],
    'months ago' => ['2025-03-01T18:00', 'Sat 01 Mar 2025 · 18:00', '20 months ago · in the past', true],
    'years ago, with seconds' => ['2019-05-06T07:08:09', 'Mon 06 May 2019 · 07:08:09', '7 years ago · in the past', true],
]);

it('draws a date and time field with no moment as its placeholder, and an error in place of its hint', function () {
    $html = (string) $this->blade('<x-admin.ui.date-time-field label="When" id="when" value="" hint="Any date." error="Choose a date from 1970 to 2038." />');

    expect($html)
        ->toMatch('/class="rg-admin-date-time__value rg-admin-date-time__value--empty"[^>]*>Choose a date and time<\/span>/')
        ->toMatch('/x-show="chosen !== null"[^>]*style="display: none"/')
        ->toContain('class="rg-admin-date-time__trigger rg-admin-date-time__trigger--invalid"')
        ->toContain('aria-describedby="when-error"')
        ->toContain('Choose a date from 1970 to 2038.')
        ->not->toContain('Any date.');
});

it('draws a date-only field: the same trigger and calendar over a day, with the quick picks it names, no time and nothing to confirm', function () {
    $this->travelTo(CarbonImmutable::parse('2026-10-24 12:00:00', 'UTC'));

    $html = (string) $this->blade('<x-admin.ui.date-time-field date-only label="From" id="range-from" value="2026-10-20" min="2025-10-26" max="2026-10-24" timezone="UTC" :quick-picks="[\'today\', \'week-ago\', \'month-start\']" x-model="from" />');

    expect($html)
        ->toContain('class="rg-admin-field rg-admin-date-time rg-admin-date-time--date"')
        // The trigger: the day, and how many days it is from today — the past no different from the future.
        ->toMatch('/<button\s+type="button"\s+id="range-from"\s+class="rg-admin-date-time__trigger"\s+aria-haspopup="dialog"/')
        ->toMatch('/x-text="chosen === null \? \'Choose a date\' : long\(chosen\)"\s*>Tue 20 Oct 2026<\/span>/')
        ->toMatch('/relative\(chosen\)\.text"\s*>4 days ago<\/span>/')
        ->not->toContain('rg-admin-date-time__relative--past"')
        // A day both ways through x-model, and its bounds as days.
        ->toContain('x-model="from"')
        ->toContain('x-modelable="value"')
        ->toContain("value: '2026-10-20'")
        ->toContain("min: '2025-10-26'")
        ->toContain("max: '2026-10-24'")
        ->toContain('dateOnly: true')
        // Only the quick picks named, in their order.
        ->toContain('quickPicks: '.Js::from([['key' => 'today', 'label' => 'Today'], ['key' => 'week-ago', 'label' => 'A week ago'], ['key' => 'month-start', 'label' => 'Start of month']]))
        // The calendar as the date and time field draws it, without the time.
        ->toContain('role="group" aria-label="Quick picks"')
        ->toContain('role="grid" class="rg-admin-date-time__grid" aria-labelledby="range-from-title"')
        ->toContain('x-bind:aria-label="`Months of ${view.year}`"')
        ->not->toContain('role="group" aria-label="Time"')
        ->not->toContain('aria-label="Hour earlier"')
        ->not->toContain('rg-admin-date-time__chip')
        // A day clicked, or a quick pick, is taken at once: no summary to confirm, no Apply, no Cancel.
        ->toContain('x-on:click="pickDay(day)"')
        ->toContain('x-on:click="choose(preset.moment)"')
        ->not->toContain('rg-admin-date-time__footer')
        ->not->toContain('rg-admin-date-time__summary')
        ->and($html)->not->toMatch('/>\s*(Cancel|Apply|Clear)\s*<\/button>/');
});

it('says how many days a date-only field\'s day is from today, in the field\'s time zone', function (string $value, string $label, string $relative) {
    // Already the 25th in Tokyo.
    $this->travelTo(CarbonImmutable::parse('2026-10-24 18:00:00', 'UTC'));

    $html = (string) $this->blade('<x-admin.ui.date-time-field date-only label="Day" id="day" :value="$value" timezone="Asia/Tokyo" />', ['value' => $value]);

    expect($html)
        ->toMatch('/long\(chosen\)"\s*>'.preg_quote($label, '/').'<\/span>/')
        ->toMatch('/relative\(chosen\)\.text"\s*>'.preg_quote($relative, '/').'<\/span>/')
        ->not->toContain('rg-admin-date-time__relative--past"');
})->with([
    'today' => ['2026-10-25', 'Sun 25 Oct 2026', 'Today'],
    'tomorrow' => ['2026-10-26', 'Mon 26 Oct 2026', 'Tomorrow'],
    'yesterday' => ['2026-10-24', 'Sat 24 Oct 2026', 'Yesterday'],
    'days ahead' => ['2026-11-04', 'Wed 04 Nov 2026', 'in 10 days'],
    'months ago' => ['2026-07-25', 'Sat 25 Jul 2026', '3 months ago'],
    'years ahead' => ['2029-01-01', 'Mon 01 Jan 2029', 'in 2 years'],
]);

it('counts a date-only field\'s days by the calendar, across a day whose midnight daylight saving skips', function (string $now, string $value, string $label, string $relative) {
    // Santiago's clocks go from midnight straight to 01:00 on 6 September 2026: that day is 23 hours long from its first moment.
    $this->travelTo(CarbonImmutable::parse($now, 'UTC'));

    $html = (string) $this->blade('<x-admin.ui.date-time-field date-only label="Day" id="day" :value="$value" timezone="America/Santiago" />', ['value' => $value]);

    expect($html)
        ->toMatch('/long\(chosen\)"\s*>'.preg_quote($label, '/').'<\/span>/')
        ->toMatch('/relative\(chosen\)\.text"\s*>'.preg_quote($relative, '/').'<\/span>/');
})->with([
    'that day, seen the day after' => ['2026-09-07 15:00:00', '2026-09-06', 'Sun 06 Sep 2026', 'Yesterday'],
    'the day after, seen that day' => ['2026-09-06 15:00:00', '2026-09-07', 'Mon 07 Sep 2026', 'Tomorrow'],
]);

it('bounds an empty date field by its min and its max apart, so one with only a min opens at that min and not on today', function () {
    $html = (string) $this->blade('<x-admin.ui.date-time-field date-only label="Day" id="day" value="" min="2027-03-01" />');

    expect($html)->toContain("min: '2027-03-01'")
        ->toContain('max: null')
        ->and((string) file_get_contents(resource_path('js/admin/date-time-field.js')))
        ->toContain('const start = this.chosen ?? this.clamp(')
        ->toContain('return Math.min(this.maximum ?? Infinity, Math.max(this.minimum ?? -Infinity, at));');
});

it('draws an empty date-only field as its placeholder, and reads only a day as its value', function (string $value) {
    $html = (string) $this->blade('<x-admin.ui.date-time-field date-only label="Day" id="day" :value="$value" />', ['value' => $value]);

    expect($html)
        ->toMatch('/class="rg-admin-date-time__value rg-admin-date-time__value--empty"[^>]*>Choose a date<\/span>/')
        ->toMatch('/x-show="chosen !== null"[^>]*style="display: none"/');
})->with([
    'empty' => [''],
    'a moment, not a day' => ['2026-10-24T12:00'],
    'no such day' => ['2026-02-30'],
]);

it('refuses a date-only quick pick it does not know', function () {
    expect(fn () => (string) $this->blade('<x-admin.ui.date-time-field date-only label="Day" id="day" :quick-picks="[\'someday\']" />'))
        ->toThrow(ViewException::class, 'No quick pick named someday.');
});

it('draws a date range field: a trigger with the range and its days over one calendar of two months, nothing to confirm', function () {
    $this->travelTo(CarbonImmutable::parse('2026-10-24 12:00:00', 'UTC'));

    $html = (string) $this->blade('<x-admin.ui.date-range-field label="Dates" id="dates" from="2026-10-20" to="2026-11-02" min="2025-10-26" max="2026-12-31" timezone="UTC" :required="false" hint="When it runs." />');

    expect($html)
        ->toContain('class="rg-admin-field rg-admin-date-range"')
        // The label names the trigger together with the range it shows; the hint describes it.
        ->toContain('<label for="dates" id="dates-label" class="rg-admin-label">Dates</label>')
        ->toContain('<span class="rg-admin-field__tag">Optional</span>')
        ->toMatch('/<button\s+type="button"\s+id="dates"\s+class="rg-admin-date-time__trigger"\s+aria-haspopup="dialog"\s+aria-expanded="false"\s+aria-controls="dates-dialog"\s+aria-labelledby="dates-label dates-value"\s+aria-describedby="dates-hint"/')
        ->toMatch('/x-text="shown"\s*>20 Oct — 02 Nov 2026<\/span>/')
        ->toMatch('/x-text="shownLength"\s*>14 days<\/span>/')
        ->toContain('<p id="dates-hint" class="rg-admin-hint">When it runs.</p>')
        // Held by the field itself, its bounds as days, today in its time zone.
        ->toContain("from: '2026-10-20'")
        ->toContain("to: '2026-11-02'")
        ->toContain("min: '2025-10-26'")
        ->toContain("max: '2026-12-31'")
        ->toContain('most: null')
        ->toContain('openEnd: false')
        ->toContain('data-now="2026-10-24T12:00:00"')
        // The calendar: its months as grids of days under their weekdays, each named by its title, a day's role read aloud.
        ->toMatch('/id="dates-dialog"\s+role="dialog"\s+aria-labelledby="dates-label"\s+class="rg-admin-date-time__popover rg-admin-date-range__popover rg-admin-date-range__body"/')
        ->toContain('x-for="(month, index) in visible()"')
        ->toContain('role="grid" class="rg-admin-date-time__grid" x-bind:aria-labelledby="\'dates-month-\' + index"')
        ->toContain('<span role="columnheader" class="rg-admin-date-time__weekday" aria-label="Monday">Mo</span>')
        ->toContain('x-bind:aria-current="isToday(day) ? \'date\' : false"')
        ->toContain('x-bind:disabled="! reachable(day)"')
        ->toContain('aria-label="Previous month"')
        ->toContain('aria-label="Next month"')
        // A click picks a day, the pointer and the focus light the days up to it; what the calendar says is read aloud.
        ->toContain('x-on:click="pick(day)"')
        ->toContain('x-on:mouseenter="pointer = day"')
        ->toContain('x-on:focus="pointer = day"')
        ->toContain("'rg-admin-date-range__day--between': isBetween(day)")
        ->toContain('<p class="rg-admin-date-range__status" aria-live="polite" x-text="status"></p>')
        // Nothing to confirm, nothing to clear, and no limit to say.
        ->not->toContain('No end')
        ->not->toContain('days at a time')
        ->and($html)->not->toMatch('/>\s*(Cancel|Apply|Clear)\s*<\/button>/');
});

it('names a date range field\'s range as the period picker names one', function (string $from, string $to, string $shown, string $length) {
    $html = (string) $this->blade('<x-admin.ui.date-range-field label="Dates" id="dates" :from="$from" :to="$to" />', ['from' => $from, 'to' => $to]);

    expect($html)->toMatch('/x-text="shown"\s*>'.preg_quote($shown, '/').'<\/span>/')
        ->toMatch('/x-text="shownLength"\s*'.($length === '' ? 'style="display: none"\s*><\/span>' : '>'.preg_quote($length, '/').'<\/span>').'/');
})->with([
    'within a year' => ['2026-11-12', '2026-11-30', '12 Nov — 30 Nov 2026', '19 days'],
    'across years' => ['2026-12-20', '2027-01-05', '20 Dec 2026 — 05 Jan 2027', '17 days'],
    'one day' => ['2026-11-12', '2026-11-12', '12 Nov 2026', '1 day'],
    'only a start' => ['2026-11-12', '', 'From 12 Nov 2026', ''],
    'an end before the start' => ['2026-11-12', '2026-11-01', 'From 12 Nov 2026', ''],
    'no start' => ['', '2026-11-12', 'Choose the days', ''],
    'no such day' => ['2026-02-30', '2026-03-02', 'Choose the days', ''],
]);

it('gives a date range field whose end may stay open No end, and says a range has none', function () {
    $html = (string) $this->blade('<x-admin.ui.date-range-field open-end label="Dates" id="dates" from="2026-11-12" to="" error="Choose the first day." />');

    expect($html)
        ->toMatch('/x-text="shown"\s*>From 12 Nov 2026 · no end<\/span>/')
        ->toContain('openEnd: true')
        ->toContain('class="rg-admin-date-time__trigger rg-admin-date-time__trigger--invalid"')
        ->toContain('aria-describedby="dates-error"')
        ->toContain('Choose the first day.')
        ->toMatch('/class="[^"]*rg-admin-date-range__no-end"[^>]*x-show="end !== null"[^>]*x-on:click="noEnd\(\)"[^>]*>\s*No end\s*<\/button>/');

    expect((string) $this->blade('<x-admin.ui.date-range-field open-end label="Dates" id="dates" from="" to="" />'))
        ->toMatch('/class="rg-admin-date-time__value rg-admin-date-time__value--empty"[^>]*>Choose the first day<\/span>/');
});

it('binds a date range field\'s two days to Livewire, each as wire:model binds one', function () {
    $html = (string) $this->blade('<x-admin.ui.date-range-field label="Dates" id="dates" from="2026-11-12" to="" from-model="draft.source.fixed_from" to-model="draft.source.fixed_to" />');

    // The field names the properties, and its script entangles with them; the days it was drawn with are the properties'.
    expect($html)
        ->toContain("fromModel: 'draft.source.fixed_from',")
        ->toContain("toModel: 'draft.source.fixed_to',")
        ->toContain('from: null,')
        ->toContain('to: null,')
        ->not->toContain('wire:model')
        ->and((string) file_get_contents(resource_path('js/admin/date-range-field.js')))
        ->toContain('from: config.fromModel ? this.$wire.$entangle(config.fromModel) : config.from,')
        ->toContain('to: config.toModel ? this.$wire.$entangle(config.toModel) : config.to,');

    expect($html)
        // The trigger still reads as the server drew it before the script runs.
        ->toMatch('/x-text="shown"\s*>From 12 Nov 2026<\/span>/');
});

it('draws a date range field in place: the calendar alone, with the longest range it takes', function () {
    $html = (string) $this->blade('<x-admin.ui.date-range-field inline label="Custom range" id="period-calendar" from="2026-10-01" to="2026-10-31" min="2025-10-14" max="2026-11-17" :most="93" timezone="UTC" />');

    expect($html)
        ->toContain('class="rg-admin-date-range rg-admin-date-range--inline"')
        ->toMatch('/role="group" aria-label="Custom range"\s+x-data="rgAdminDateRangeField\(\{/')
        ->toContain('most: 93')
        ->toContain('inline: true')
        ->toMatch('/<div\s+class="rg-admin-date-range__body"\s+wire:ignore\s*>/')
        ->toContain('<span class="rg-admin-date-range__limit">Up to 93 days at a time</span>')
        // Nothing to open, nothing to close: a start without an end is dropped by Escape or a click outside.
        ->toContain('x-on:click.outside="reset()"')
        ->toContain('x-on:keydown.escape="reset()"')
        ->not->toContain('rg-admin-date-time__trigger')
        ->not->toContain('role="dialog"')
        ->not->toContain('rg-admin-label')
        ->and($html)->not->toMatch('/>\s*(Cancel|Apply|Clear|No end)\s*<\/button>/');
});

it('pages a list with links: the range, the pages around the current one with gaps, and arrows disabled at the ends', function () {
    $paginator = (new LengthAwarePaginator([], 1231, 25, 1, ['path' => '/admin/posts']));
    $html = (string) $this->blade('<x-admin.ui.pagination :paginator="$paginator" noun="posts" />', ['paginator' => $paginator]);

    expect($html)
        ->toContain('<nav class="rg-admin-pagination" aria-label="Pagination">')
        ->toContain('1–25 of 1,231 posts')
        ->toMatch('/<a\s+class="rg-admin-pagination__page"\s+href="\/admin\/posts\?page=1"\s+aria-label="Page 1"\s+aria-current="page"\s*>1<\/a>/')
        ->toContain('href="/admin/posts?page=2"')
        ->toContain('href="/admin/posts?page=50"')
        ->toMatch('/<button[^>]*aria-label="Previous page"[^>]*disabled/')
        ->toMatch('/<a[^>]*href="\/admin\/posts\?page=2"[^>]*aria-label="Next page"|<a href="\/admin\/posts\?page=2" aria-label="Next page"/')
        ->and(substr_count($html, 'rg-admin-pagination__gap'))->toBe(1)
        ->and(substr_count($html, 'rg-admin-pagination__page"'))->toBe(3);
});

it('pages a list on the server through a Livewire method, with a note after the range', function () {
    $paginator = new LengthAwarePaginator([], 120, 25, 3);
    $html = (string) $this->blade('<x-admin.ui.pagination :paginator="$paginator" noun="calls" note="newest first" action="goToCallsPage" />', ['paginator' => $paginator]);

    expect($html)
        ->toContain('51–75 of 120 calls')
        ->toContain('· newest first')
        ->toContain('wire:click="goToCallsPage(1)"')
        ->toContain('wire:click="goToCallsPage(2)"')
        ->toContain('wire:click="goToCallsPage(4)"')
        ->toContain('wire:click="goToCallsPage(5)"')
        ->toMatch('/<button\s+type="button"\s+class="rg-admin-pagination__page"\s+wire:click="goToCallsPage\(3\)"\s+aria-label="Page 3"\s+aria-current="page"\s*>3<\/button>/')
        ->not->toContain('href=');
});

it('says a page past the last one holds nothing, rather than claim a range', function () {
    $html = (string) $this->blade('<x-admin.ui.pagination :paginator="$paginator" noun="calls" note="newest first" action="goToCallsPage" />', ['paginator' => new LengthAwarePaginator([], 30, 25, 5)]);

    expect($html)->toContain('<span class="rg-admin-pagination__range">No calls')
        ->not->toContain('30–30')
        ->not->toContain('newest first')
        // The pages that exist stay offered, so the list can be reached again.
        ->toContain('wire:click="goToCallsPage(2)"');
});

it('says a paged list is empty, and refuses a paginator that does not know its total', function () {
    $empty = (string) $this->blade('<x-admin.ui.pagination :paginator="$paginator" noun="calls" note="newest first" />', ['paginator' => new LengthAwarePaginator([], 0, 25, 1)]);

    expect($empty)->toContain('No calls')->not->toContain('newest first')
        ->and(fn () => (string) $this->blade('<x-admin.ui.pagination :paginator="$paginator" />', ['paginator' => new Paginator([], 25)]))
        ->toThrow(ViewException::class, 'Admin pagination needs a length-aware paginator.');
});

it('pages a list the browser holds through the screen\'s own method, drawing the same footer from its figures', function () {
    $html = (string) $this->blade('<x-admin.ui.pagination client="paging" action="goToPage" noun="texts" note="in order" label="Site texts pages" />');

    // The screen's figures and method, read in the browser; nothing of a paginator, nothing for Livewire.
    expect($html)
        ->toMatch('/<nav\s+class="rg-admin-pagination"\s+aria-label="Site texts pages"/')
        ->toContain("x-data=\"rgAdminPagination({ client: () => (paging), noun: 'texts', note: 'in order' })\"")
        ->toContain('<span class="rg-admin-pagination__range" x-text="range"></span>')
        ->toContain('x-on:click="goToPage(link.page)"')
        ->toContain('x-bind:aria-current="link.page === pagination.page ? \'page\' : null"')
        ->toMatch('/aria-label="Previous page"[^>]*x-bind:disabled="pagination.page <= 1"[^>]*x-on:click="goToPage\(pagination.page - 1\)"/s')
        ->toMatch('/aria-label="Next page"[^>]*x-bind:disabled="pagination.page >= pagination.last"[^>]*x-on:click="goToPage\(pagination.page \+ 1\)"/s')
        ->not->toContain('wire:click')
        ->not->toContain('href=')
        // The range is the server's footer's, said in the browser.
        ->and((string) file_get_contents(resource_path('js/admin/pagination.js')))
        ->toContain("return 'No ' + noun;")
        ->toContain("(note !== null ? ' · ' + note : '')");

    expect(fn () => (string) $this->blade('<x-admin.ui.pagination client="paging" />'))
        ->toThrow(ViewException::class, 'Admin pagination drawn in the browser needs the method each page calls.');
});

it('reads a browser-drawn footer\'s figures from any expression, an object written out included', function () {
    $html = (string) $this->blade('<x-admin.ui.pagination client="{ page: 1, last: 2, total: 20, perPage: 10 }" action="goToPage" />');

    // In parentheses, the braces are the figures themselves, not the body of the function that reads them.
    expect($html)->toContain('client: () => ({ page: 1, last: 2, total: 20, perPage: 10 }),');
});

it('says on a toolbar’s menu button what the menu is of', function () {
    $view = (string) $this->blade('<x-admin.ui.row-menu id="templates" text="Start from a template" icon="files">Items</x-admin.ui.row-menu>');
    $button = str($view)->between('<button', '</button>')->toString();

    expect($button)->toContain('rg-admin-button--secondary', 'Start from a template', 'aria-haspopup="menu"')
        ->not->toContain('aria-label', 'title=', 'rg-admin-icon-button');
});

it('draws a row menu as a menu button over a menu fixed to the window', function () {
    $view = (string) $this->blade(<<<'BLADE'
        <x-admin.ui.row-menu id="row-4-actions" label="More actions for Dogs">
            <x-admin.ui.menu-item icon="eye-off" hint="Hide from navigation and uploads" wire:click="deactivate(4)">Deactivate</x-admin.ui.menu-item>
            <x-admin.ui.menu-item icon="languages" href="/admin/translation-center">Translate</x-admin.ui.menu-item>
            <div class="rg-admin-menu__separator" role="separator"></div>
            <x-admin.ui.menu-item icon="trash-2" tone="danger" hint="Unused" wire:click="askToDelete(4)">Delete</x-admin.ui.menu-item>
        </x-admin.ui.row-menu>
        BLADE);

    expect($view)
        ->toMatch('/<button\s+type="button"\s+id="row-4-actions"[^>]*aria-label="More actions for Dogs"[^>]*title="More actions for Dogs"[^>]*aria-haspopup="menu"[^>]*aria-expanded="false"[^>]*aria-controls="row-4-actions-menu"/')
        ->toMatch('/id="row-4-actions-menu"\s+role="menu"\s+aria-labelledby="row-4-actions"/')
        ->toContain('class="rg-admin-menu rg-admin-row-menu__menu"')
        // Opened from the keyboard on the first item, or the last with Up.
        ->toContain('x-on:keydown.arrow-down.prevent="show()"')
        ->toContain('x-on:keydown.arrow-up.prevent="show(true)"')
        ->toContain('x-on:keydown.home.prevent="reach(items()[0])"')
        ->toContain('x-on:keydown.end.prevent="reach(items().at(-1))"')
        ->toContain('x-on:keydown.escape.prevent.stop="close(true)"')
        ->toContain('x-on:keydown.tab="close(false)"')
        ->toContain('x-on:click.outside="close(false)"')
        // Shown, placed and focused at once: hidden until it opens, never on the next frame.
        ->toMatch('/role="menu"[^>]*hidden/')
        // Drawn anew under it, the page leaves an open menu open.
        ->toMatch('/role="menu"[^>]*wire:ignore\.self/')
        ->toContain('x-data="rgAdminRowMenu"')
        ->toMatch('/<button type="button" role="menuitem" tabindex="-1" class="rg-admin-menu__item" wire:click="deactivate\(4\)">/')
        ->toMatch('/<a href="\/admin\/translation-center" role="menuitem" tabindex="-1" class="rg-admin-menu__item">/')
        ->toContain('<span class="rg-admin-menu__hint">Hide from navigation and uploads</span>')
        ->toContain('class="rg-admin-menu__item rg-admin-menu__item--danger"');

    expect((string) file_get_contents(resource_path('js/admin/row-menu.js')))
        ->toContain('this.$refs.menu.hidden = false;')
        // A scroll that moves its button, or a resize, closes it, so it never floats away from its row.
        ->toContain('this.onScroll = () => this.position() !== this.anchor && this.close(false);')
        ->toContain("window.addEventListener('scroll', this.onScroll, true);")
        ->toContain("window.addEventListener('resize', this.onResize);");
});

it('keeps an unavailable menu item in the menu with its reason, doing nothing', function () {
    $view = (string) $this->blade('<x-admin.ui.menu-item icon="merge" hint="Not available yet" wire:click="merge(4)" disabled>Merge into…</x-admin.ui.menu-item>');

    expect($view)
        ->toContain('role="menuitem"')
        ->toContain('aria-disabled="true"')
        ->toContain('rg-admin-menu__item--disabled')
        ->toContain('<span class="rg-admin-menu__hint">Not available yet</span>')
        ->not->toContain('wire:click');
});

it('rejects a menu item tone it does not have', function () {
    $this->blade('<x-admin.ui.menu-item tone="warning">Archive</x-admin.ui.menu-item>');
})->throws(ViewException::class, 'Unknown admin menu item tone [warning]');

it('generates an identifier, then locks it with a way to unlock it', function () {
    $generated = (string) $this->blade('<x-admin.ui.locked-identifier label="Slug" id="slug" value="guinea-pigs" generated="Generated from name" hint="Fixed once saved." wire:model.blur="draftSlug" />');

    expect($generated)
        ->toContain('<label for="slug" class="rg-admin-label">Slug</label>')
        ->toContain('<span class="rg-admin-identifier__chip">Generated from name</span>')
        ->toContain('wire:model.blur="draftSlug"')
        ->toContain('aria-describedby="slug-hint"')
        ->toContain('spellcheck="false"')
        ->not->toContain('readonly')
        ->not->toContain('Locked');

    $locked = (string) $this->blade(<<<'BLADE'
        <x-admin.ui.locked-identifier label="Slug" id="slug" value="dogs" locked hint="Used in feed links.">
            <x-slot:unlock wire:click="unlockSlug">Change slug</x-slot:unlock>
        </x-admin.ui.locked-identifier>
        BLADE);

    expect($locked)
        ->toContain('rg-admin-identifier__frame--locked')
        ->toContain('readonly')
        ->toMatch('/rg-admin-identifier__locked">\s*<svg[^>]*>.*<\/svg>\s*Locked/s')
        ->toContain('<button type="button" class="rg-admin-identifier__unlock" wire:click="unlockSlug">Change slug</button>')
        ->not->toContain('Generated from name');
});

it('says what changing an unlocked identifier breaks, tied to the field', function () {
    $view = (string) $this->blade('<x-admin.ui.locked-identifier label="Slug" id="slug" value="puppies" error="This slug is already used." warning="Feed links filtered by “dogs” stop working once you save." />');

    expect($view)
        ->toContain('aria-invalid="true"')
        ->toContain('aria-describedby="slug-error slug-warning"')
        ->toContain('id="slug-warning"')
        ->toContain('rg-admin-notice--warning')
        ->toContain('Feed links filtered by “dogs” stop working once you save.');
});

it('steps a number with buttons named after the field, within its bounds', function () {
    $view = (string) $this->blade('<x-admin.ui.number-stepper label="Sort order" id="sort" value="3" :min="0" :max="999" hint="Lower numbers appear first." wire:model="draftSortOrder" />');

    expect($view)
        ->toContain('<label for="sort" class="rg-admin-label">Sort order</label>')
        ->toContain('aria-label="Decrease sort order"')
        ->toContain('aria-label="Increase sort order"')
        ->toContain('inputmode="numeric"')
        ->toContain('wire:model="draftSortOrder"')
        ->toContain('aria-describedby="sort-hint"')
        ->toContain('x-data="rgAdminNumberStepper({ min: 0, max: 999 })"')
        // The number is typed straight in: focusing selects it, and the arrows step it.
        ->toContain('title="Type a number, or step it with − and + or the arrow keys"')
        ->toContain('x-on:focus="$el.select(); justFocused = true; committed = $el.value; if (whole($el.value)) kept = $el.value"')
        ->toContain('x-on:keydown.arrow-up.prevent="step(1)"')
        ->toContain('x-on:keydown.arrow-down.prevent="step(-1)"')
        // Anything but a whole number — the field emptied to type another — never reaches wire:model, and left so, the field gets its last number back.
        ->toContain('x-on:input.capture="if (whole($el.value)) { kept = $el.value } else { $event.stopImmediatePropagation() }"')
        ->toContain('x-on:change.capture="if (! whole($el.value)) { $event.stopImmediatePropagation(); restore($el); if ($el.value !== committed) $el.dispatchEvent(new Event(\'change\', { bubbles: true })) } else { committed = $el.value }"')
        ->toContain('x-on:blur="justFocused = false; if (! whole($el.value)) restore($el)"')
        // A step is seen as typing is.
        ->and((string) file_get_contents(resource_path('js/admin/number-stepper.js')))->toContain("input.dispatchEvent(new Event('input', { bubbles: true }));");
});

it('keeps a stepper\'s label for assistive technology alone where a table or a row says it, and lets its unit follow the number', function () {
    $view = (string) $this->blade(<<<'BLADE'
        <x-admin.ui.number-stepper hide-label label="Voted on a post daily limit" id="limit" value="0" :min="0" :max="1000" error="Enter a whole number." aria-describedby="limit-about" wire:model="data.limit">
            <x-slot:unit x-text="Number($wire.$get('data.limit')) === 0 ? 'No limit' : 'a day'">No limit</x-slot:unit>
        </x-admin.ui.number-stepper>
        BLADE);

    expect($view)
        ->toContain('<label for="limit" class="rg-admin-label rg-admin-sr-only">Voted on a post daily limit</label>')
        // The caller's description first, then the field's own error.
        ->toContain('aria-describedby="limit-about limit-error"')
        ->toContain('<span class="rg-admin-stepper-field__unit" x-text="Number($wire.$get(\'data.limit\')) === 0 ? \'No limit\' : \'a day\'">No limit</span>');

    expect((string) $this->blade('<x-admin.ui.text-field hide-label label="Level 2 name" id="level-2" />'))
        ->toContain('<div class="rg-admin-field__head rg-admin-sr-only">');
});

it('draws a switch as a real button with role switch, its state in words and a hint for each state', function () {
    $view = (string) $this->blade('<x-admin.ui.switch label="Active" id="active" :checked="true" on="Shown to visitors" off="Hidden from visitors" on-hint="Listed in navigation." off-hint="Existing posts keep it." wire:model="draftActive" />');

    expect($view)
        ->toContain('<label for="active" class="rg-admin-label">Active</label>')
        ->toMatch('/<button\s+type="button"\s+id="active"\s+role="switch"\s+class="rg-admin-switch"\s+aria-checked="true"/')
        ->toContain('x-modelable="checked"')
        ->toContain('wire:model="draftActive"')
        ->toContain('aria-describedby="active-hint"')
        ->toContain('Shown to visitors')
        ->toContain('Listed in navigation.');

    expect((string) $this->blade('<x-admin.ui.switch label="Active" id="active" disabled />'))
        ->toMatch('/role="switch"[^>]*aria-checked="false"[^>]*disabled/s');
});

it('lays a switch out as a settings row, a note beside its label', function () {
    $view = (string) $this->blade(<<<'BLADE'
        <x-admin.ui.switch layout="row" label="Sign in with Google" id="google" :checked="false" on="Enabled" on-hint="Accounts: 3." off-hint="Accounts: 3." wire:model.live="data.google">
            <x-slot:note><span class="note">Configured</span></x-slot:note>
        </x-admin.ui.switch>
        BLADE);

    expect($view)
        ->toContain('class="rg-admin-switch-row"')
        ->toMatch('/<label for="google" class="rg-admin-switch-row__label">Sign in with Google<\/label>\s*<span class="note">Configured<\/span>/')
        ->toMatch('/<button\s+type="button"\s+id="google"\s+role="switch"\s+class="rg-admin-switch"\s+aria-checked="false"/')
        ->toContain('aria-describedby="google-hint"')
        ->toContain('wire:model.live="data.google"')
        ->toContain('>Off</span>');
});

it('draws a checkbox as a real input under its picture, named by its label', function () {
    $view = (string) $this->blade('<x-admin.ui.checkbox label="Select Luna" hide-label id="luna" value="7" :checked="true" wire:model.live="selected" />');

    expect($view)
        ->toMatch('/<label class="rg-admin-checkbox">\s*<input\s+type="checkbox"\s+id="luna"\s+class="rg-admin-checkbox__input"\s+checked/')
        ->toContain('value="7"')
        ->toContain('wire:model.live="selected"')
        ->toContain('<span class="rg-admin-checkbox__label rg-admin-sr-only">Select Luna</span>')
        ->toContain('class="rg-admin-checkbox__box" aria-hidden="true"');

    expect((string) $this->blade('<x-admin.ui.checkbox label="Select all" :mixed="true" />'))->toContain('x-init="$el.indeterminate = true"')
        ->and((string) $this->blade('<x-admin.ui.checkbox label="Select" disabled />'))->toContain('rg-admin-checkbox--disabled')->toMatch('/<input[^>]*disabled/s');
});

it('draws radio cards as a radio group with one chosen card, reachable by Tab', function () {
    $html = (string) $this->blade('<x-admin.ui.radio-cards label="Trust" :options="$options" value="trusted" wire:model="trust" />', [
        'options' => ['reviewed' => ['label' => 'Not trusted', 'help' => 'Every post waits.'], 'trusted' => ['label' => 'Trusted', 'help' => 'Posts publish at once.']],
    ]);

    expect($html)
        ->toMatch('/role="radiogroup"\s+aria-label="Trust"/')
        ->toContain("x-data=\"rgAdminRadioGroup({ selected: 'trusted', values: JSON.parse('[\\u0022reviewed\\u0022,\\u0022trusted\\u0022]') })\"")
        ->toContain('x-modelable="selected"')
        ->toContain('wire:model="trust"')
        ->toMatch('/role="radio"\s+class="rg-admin-radio-card"\s+aria-checked="false"\s+tabindex="-1"/')
        ->toMatch('/role="radio"\s+class="rg-admin-radio-card"\s+aria-checked="true"\s+tabindex="0"/')
        ->toContain('<span class="rg-admin-radio-card__help">Posts publish at once.</span>');
});

it('holds radio cards to two to four options', function () {
    $this->blade('<x-admin.ui.radio-cards label="Trust" :options="[\'only\' => [\'label\' => \'Only\']]" />');
})->throws(ViewException::class, 'Radio cards offer two to four options.');

it('draws a report chain link: its marker, the line to the next, the title and time, and its details', function () {
    $view = (string) $this->blade('<x-admin.ui.timeline-item icon="flag" title="Reported as spam" time="08:31">Reported by georgi.d</x-admin.ui.timeline-item>');

    expect($view)
        ->toContain('class="rg-admin-timeline-item"')
        ->toContain('<span class="rg-admin-timeline-item__line" aria-hidden="true"></span>')
        ->toContain('<h3 class="rg-admin-timeline-item__title">Reported as spam</h3>')
        ->toContain('<span class="rg-admin-timeline-item__time">08:31</span>')
        ->toContain('<div class="rg-admin-timeline-item__body">Reported by georgi.d</div>');

    expect((string) $this->blade('<x-admin.ui.timeline-item initials="KO" title="Author · kotofey" tone="danger" last />'))
        ->toContain('rg-admin-timeline-item--last rg-admin-timeline-item--danger')
        ->toContain('<span class="rg-admin-avatar rg-admin-avatar--md" aria-hidden="true">KO</span>')
        ->not->toContain('rg-admin-timeline-item__line')
        ->not->toContain('rg-admin-timeline-item__body');
});

it('draws the bulk bar with its count as a status, its actions, the skipped note and Clear selection', function () {
    $view = (string) $this->blade(<<<'BLADE'
        <x-admin.ui.bulk-bar :count="3" note="1 selected post will be skipped" clear="$wire.clearSelection()">
            <button type="button">Approve selected (2)</button>
        </x-admin.ui.bulk-bar>
        BLADE);

    expect($view)
        ->toContain('class="rg-admin-bulk-bar" role="region" aria-label="Selected rows"')
        ->toContain('<span class="rg-admin-bulk-bar__count" role="status">3 selected</span>')
        ->toContain('Approve selected (2)')
        ->toContain('<span class="rg-admin-bulk-bar__note">1 selected post will be skipped</span>')
        ->toContain('x-on:click="$wire.clearSelection()"')
        ->toContain('Clear selection');
});

it('offers a textarea\'s presets as chips that fill it, the chosen one pressed', function () {
    $view = (string) $this->blade('<x-admin.ui.textarea label="Moderation reason" id="reason" value="Spam" :presets="[\'Spam\', \'Fake\']" />');

    expect($view)
        ->toContain('role="group" aria-label="Suggested moderation reasons"')
        ->toMatch('/class="rg-admin-preset"\s+aria-pressed="true"[^>]*>Spam</s')
        ->toMatch('/class="rg-admin-preset"\s+aria-pressed="false"[^>]*>Fake</s')
        ->toContain("x-on:click=\"choose('Spam')\"")
        ->toContain("x-data=\"rgAdminTextarea({ length: 4, limit: 0, current: 'Spam' })\"")
        ->toContain('current = $event.target.value');
});

it('refuses a switch layout it does not have', function () {
    $this->blade('<x-admin.ui.switch layout="inline" label="Active" id="active" />');
})->throws(ViewException::class, 'Unknown admin switch layout [inline].');

it('shows a note of its own beside a text field\'s label', function () {
    expect((string) $this->blade('<x-admin.ui.text-field label="Name" tag="English · reference" :required="true" />'))
        ->toContain('<span class="rg-admin-field__tag">English · reference</span>')
        ->not->toContain('>Required<');
});

it('draws a group\'s active options against its range as one named picture', function () {
    $view = (string) $this->blade('<x-admin.ui.range-slots :active="5" :min="2" :max="4" :count="6" />');

    expect($view)
        ->toContain('role="img"')
        ->toContain('aria-label="5 active, 2 to 4 allowed"')
        ->and(substr_count($view, 'rg-admin-range-slots__slot--active'))->toBe(4)
        ->and(substr_count($view, 'rg-admin-range-slots__slot--over'))->toBe(1)
        ->and(substr_count($view, 'rg-admin-range-slots__slot--outside'))->toBe(1)
        ->and($view)->toContain('title="5 · active, above the maximum"');

    $missing = (string) $this->blade('<x-admin.ui.range-slots :active="1" :min="3" :max="4" :count="5" />');

    expect(substr_count($missing, 'rg-admin-range-slots__slot--required'))->toBe(2)
        ->and(substr_count($missing, 'rg-admin-range-slots__slot--allowed'))->toBe(1);
});

it('numbers the editor\'s slots, dimming those outside the range', function () {
    $view = (string) $this->blade('<x-admin.ui.range-slots size="editor" :active="3" :min="2" :max="4" />');

    expect(substr_count($view, 'rg-admin-range-slots__cell'))->toBe(RatingGroup::MOST_OPTIONS)
        ->and(substr_count($view, 'rg-admin-range-slots__number--outside'))->toBe(RatingGroup::MOST_OPTIONS - 3)
        ->and($view)->toContain('rg-admin-range-slots--editor');
});

it('rejects a range slots size it does not have', function () {
    $this->blade('<x-admin.ui.range-slots size="huge" :active="1" :min="2" :max="4" />');
})->throws(ViewException::class, 'Unknown admin range slots size [huge]');

it('names a key that never changes as fixed, with nothing to unlock it', function () {
    expect((string) $this->blade('<x-admin.ui.locked-identifier label="Key" id="key" value="vibe" locked locked-note="Fixed after creation" />'))
        ->toMatch('/rg-admin-identifier__locked">\s*<svg[^>]*>.*<\/svg>\s*Fixed after creation/s')
        ->not->toContain('rg-admin-identifier__unlock');
});
