<?php

use App\Livewire\Posts\PostShow;
use App\Models\Category;
use App\Models\Post;
use App\Models\ProjectSettings;
use App\Models\Tag;
use App\Models\User;
use Dom\Element;
use Dom\HTMLDocument;
use Livewire\Livewire;

/*
 * The main kinds of page, as the server draws them: one <main> and one <h1>
 * each, no control inside an element that is a button itself, no id twice,
 * and nothing the HTML5 parser has to repair. Livewire comes in the site's
 * bundle, so no page carries Livewire's own script beside its settings.
 */
beforeEach(function () {
    ProjectSettings::factory()->create();

    $author = User::factory()->create(['username' => 'page_author']);
    $category = Category::factory()->create();
    $tag = Tag::factory()->create();

    // Several cards, each with the links and buttons a card holds.
    Post::factory()->published()->count(3)->create(['user_id' => $author->id, 'category_id' => $category->id])
        ->each(fn (Post $post) => $post->tags()->attach($tag));

    $this->gameSlug = liveGame(publishableGameDraft(2))->game->slug;
});

it('draws a page with one main landmark, one top heading and valid nesting', function (Closure $address, bool $member) {
    if ($member) {
        $this->actingAs(User::factory()->create());
    }

    $html = $this->get($address->call($this))->assertOk()->getContent();

    libxml_use_internal_errors(true);
    libxml_clear_errors();
    $document = HTMLDocument::createFromString($html);
    $parseErrors = array_map(fn (LibXMLError $error): string => trim($error->message), libxml_get_errors());
    libxml_clear_errors();

    $ids = array_map(fn (Element $element): string => $element->getAttribute('id'), iterator_to_array($document->querySelectorAll('[id]')));
    // Going down, a heading is at most one level below the one before it: a screen reader's outline has no gaps.
    $levels = array_map(fn (Element $heading): int => (int) substr($heading->localName, 1), iterator_to_array($document->querySelectorAll('h1, h2, h3, h4, h5, h6')));
    $skips = [];
    foreach ($levels as $index => $level) {
        if ($index > 0 && $level > $levels[$index - 1] + 1) {
            $skips[] = 'h'.$levels[$index - 1].' → h'.$level;
        }
    }
    $buttonsHoldingControls = array_filter(
        iterator_to_array($document->querySelectorAll('[role="button"]')),
        fn (Element $button): bool => $button->querySelector('a[href], button, input, select, textarea, [role="button"]') !== null,
    );

    expect($parseErrors)->toBe([])
        ->and($document->querySelectorAll('main')->length)->toBe(1)
        ->and($document->querySelectorAll('h1')->length)->toBe(1)
        ->and($skips)->toBe([])
        ->and($buttonsHoldingControls)->toBe([])
        ->and(array_keys(array_filter(array_count_values($ids), fn (int $count): bool => $count > 1)))->toBe([])
        // Livewire's settings for the bundle, and no script of Livewire's own beside it.
        ->and($document->querySelectorAll('script[src*="livewire"]')->length)->toBe(0)
        ->and(substr_count($html, 'window.livewireScriptConfig = '))->toBe(1);
})->with([
    'the feed' => [fn () => '/', false],
    'the feed, signed in' => [fn () => '/', true],
    'a post' => [fn () => route('posts.show', Post::query()->first()), false],
    'a profile' => [fn () => route('profile.show', 'page_author'), false],
    'the about page' => [fn () => route('pages.about'), false],
    'the contact page' => [fn () => route('pages.contact'), false],
    'a game' => [fn () => '/games/'.$this->gameSlug, false],
]);

it('opens a post from its card by the link in the card’s title, the card itself being no button', function () {
    $html = $this->get('/')->assertOk()->getContent();
    $document = HTMLDocument::createFromString($html);
    $cards = iterator_to_array($document->querySelectorAll('[data-testid="post-card"]'));

    expect($cards)->not->toBe([]);

    foreach ($cards as $card) {
        $open = $card->querySelector('[data-testid="post-card-title"] > a[data-testid="post-card-link"][data-post-card-open]');

        expect($card->hasAttribute('role'))->toBeFalse()
            ->and($card->hasAttribute('tabindex'))->toBeFalse()
            ->and($open)->not->toBeNull()
            ->and($open->getAttribute('href'))->toBe(route('posts.show', (int) $card->getAttribute('data-post-id')))
            ->and(trim($open->textContent))->toBe(trim($card->querySelector('[data-testid="post-card-title"]')->textContent));
    }
});

it('names each dialog by an id that stays the same from one render to the next', function () {
    $ids = fn (string $html): array => array_map(
        fn (Element $dialog): string => $dialog->getAttribute('aria-labelledby'),
        iterator_to_array(HTMLDocument::createFromString('<!DOCTYPE html>'.$html)->querySelectorAll('[role="dialog"][aria-labelledby^="ui-modal-title-"]')),
    );

    $page = Livewire::test(PostShow::class, ['post' => Post::query()->first()]);
    $drawn = $ids($page->html());

    // A redraw leaves the dialogs' attributes as they were, for Livewire's morph to leave alone.
    expect($drawn)->not->toBe([])
        ->and(array_unique($drawn))->toBe($drawn)
        ->and($ids($page->call('$refresh')->html()))->toBe($drawn);
});
