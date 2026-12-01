<?php

it('renders the language switcher with a 40px tap target on its trigger', function () {
    $response = $this->get(route('feed'));

    $response->assertSee('data-testid="language-switcher"', false);
    $response->assertSee('data-testid="locale-switcher-trigger"', false);

    $html = $response->content();
    $triggerPos = strpos($html, 'locale-switcher-trigger');
    expect($triggerPos)->not->toBeFalse('locale-switcher-trigger not found');

    // Check that h-10 (40px) appears within the trigger element's markup
    $snippet = substr($html, max(0, $triggerPos - 300), 500);
    expect($snippet)->toContain('h-10');
});

it('draws the side panel’s settings — content mode, language, theme — the height of its close button, still 40px to the finger', function () {
    $dom = livewireDom($this->get(route('feed'))->assertOk()->getContent());

    foreach (['content-mode-toggle' => 'h-8', 'locale-switcher-trigger' => 'h-8', 'theme-toggle' => 'size-8'] as $control => $height) {
        $trigger = $dom->query("//*[@data-testid='mobile-nav-settings']//*[@data-testid='{$control}']")->item(0);

        expect($trigger)->not->toBeNull($control)
            ->and($trigger->getAttribute('class'))->toContain($height)
            ->toContain('before:-inset-1')
            ->not->toContain('h-10')
            ->not->toContain('size-10');
    }

    expect($dom->query("//*[@data-testid='mobile-nav-close']")->item(0)->getAttribute('class'))->toContain('size-8');
});
