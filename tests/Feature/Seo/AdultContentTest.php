<?php

use App\Enums\ContentRating;
use App\Models\MediaAsset;
use App\Models\Post;
use App\Models\User;
use App\Support\Games\Play\GamePlayView;
use App\Support\Seo\AdultContent;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Route;

/*
 * The adult label (docs/architecture/seo.md, "Adult content"): a page that
 * shows a picture not known to be safe for work — NSFW, or not rated yet —
 * carries the RTA label in a `rating` meta tag and a `Rating` header, so
 * search engines keep it out of SafeSearch and parental filters block it. A
 * page that shows only safe pictures, or none, carries neither: the SFW
 * feed, the static pages, a post without a picture.
 */

it('labels a feed that shows a picture not known to be safe, in its head and its headers', function (ContentRating $rating) {
    Post::factory()->published()->withImage()->create(['content_rating' => $rating]);

    $response = $this->get('/?mode=all')->assertOk();

    expect(adultLabelled($response->getContent()))->toBeTrue()
        ->and(substr_count($response->getContent(), 'name="rating"'))->toBe(1)
        ->and(strpos($response->getContent(), AdultContent::metaTag()))->toBeLessThan(strpos($response->getContent(), '</head>'))
        ->and($response->headers->get(AdultContent::HEADER))->toBe(AdultContent::LABEL);
})->with([
    'nudity' => [ContentRating::Nsfw],
    'not rated yet' => [ContentRating::Unknown],
]);

it('labels no feed that shows only safe pictures, or none', function () {
    Post::factory()->published()->withImage()->create(['content_rating' => ContentRating::Sfw]);

    foreach (['/?mode=all', '/?mode=sfw', '/?mode=nsfw'] as $feed) {
        $response = $this->get($feed)->assertOk();

        expect(adultLabelled($response->getContent()))->toBeFalse($feed)
            ->and($response->headers->has(AdultContent::HEADER))->toBeFalse($feed);
    }
});

it('labels no static page, whatever the feed shows', function () {
    Post::factory()->published()->withImage()->create(['content_rating' => ContentRating::Nsfw]);

    $response = $this->get(route('pages.about'))->assertOk();

    expect(adultLabelled($response->getContent()))->toBeFalse()
        ->and($response->headers->has(AdultContent::HEADER))->toBeFalse();
});

it('labels a post\'s page and a profile by the pictures they show', function () {
    $owner = User::factory()->create();
    $bare = Post::factory()->published()->for($owner)->withImage()->create(['content_rating' => ContentRating::Nsfw]);
    $safe = Post::factory()->published()->withImage()->create(['content_rating' => ContentRating::Sfw]);

    expect($this->get(route('posts.show', $bare))->headers->get(AdultContent::HEADER))->toBe(AdultContent::LABEL)
        ->and($this->get(route('posts.show', $safe))->headers->has(AdultContent::HEADER))->toBeFalse()
        ->and(adultLabelled($this->get(route('profile.show', $owner->username).'?mode=all')->getContent()))->toBeTrue()
        ->and(adultLabelled($this->get(route('profile.show', $safe->user->username).'?mode=all')->getContent()))->toBeFalse();
});

it('labels no page for a post it shows without a picture, whatever its rating', function (ContentRating $rating) {
    $post = Post::factory()->published()->create(['content_rating' => $rating]);

    foreach (['/?mode=all', route('posts.show', $post), route('profile.show', $post->user->username).'?mode=all'] as $page) {
        $response = $this->get($page)->assertOk()->assertSee($post->title);

        expect(adultLabelled($response->getContent()))->toBeFalse($page)
            ->and($response->headers->has(AdultContent::HEADER))->toBeFalse($page);
    }
})->with([
    'nudity' => [ContentRating::Nsfw],
    'not rated yet' => [ContentRating::Unknown],
]);

it('labels a game\'s page by the picture it draws: its cover on the way in, and not one only prepared', function () {
    $draft = publishableGameDraft(2);
    storeGamePostPictures();
    MediaAsset::query()->update(['content_rating' => ContentRating::Sfw]);
    $cover = MediaAsset::factory()->create(['content_rating' => ContentRating::Nsfw]);
    $draft['game']->forceFill(['cover_asset_id' => $cover->id])->save();
    $version = liveGame($draft);
    $labelled = fn (): bool => $this->get('/games/'.$draft['game']->slug)->assertOk()->headers->has(AdultContent::HEADER);

    expect($labelled())->toBeTrue();

    $cover->forceFill(['content_rating' => ContentRating::Sfw])->save();

    expect($labelled())->toBeFalse();

    // Prepared for the screens that may draw it, drawn by none here: the page keeps no label.
    GamePlayView::image($cover->forceFill(['content_rating' => ContentRating::Nsfw]), '100vw');

    expect(AdultContent::shown(request()))->toBeFalse()
        ->and($version->number)->toBe(1);
});

it('labels the page where a game\'s picture is drawn, by the picture\'s own rating', function (ContentRating $rating, bool $labelled) {
    $image = GamePlayView::image(MediaAsset::factory()->create(['content_rating' => $rating]), '100vw');

    expect(AdultContent::shown(request()))->toBeFalse();

    $html = Blade::render('<x-games.picture class="rg-game__image" :image="$image" alt="A" />', ['image' => $image]);

    expect($html)->toContain('class="rg-game__image"', 'src="'.e($image->src).'"', 'alt="A"')
        ->and(AdultContent::shown(request()))->toBe($labelled);
})->with([
    'safe' => [ContentRating::Sfw, false],
    'nudity' => [ContentRating::Nsfw, true],
    'not rated yet' => [ContentRating::Unknown, true],
]);

it('labels a page by what it drew wherever on the page, in its head, and leaves what is no page alone', function () {
    Route::get('/drawn-late', function () {
        $html = '<html><head><title>t</title></head><body>'.e('…').'</body></html>';
        AdultContent::drawn(request(), Post::factory()->create(['content_rating' => ContentRating::Nsfw]));

        return response($html);
    })->middleware('web');
    Route::get('/drawn-json', function () {
        AdultContent::drawn(request(), Post::factory()->create(['content_rating' => ContentRating::Nsfw]));

        return response()->json(['ok' => true]);
    });

    $page = $this->get('/drawn-late');
    $json = $this->get('/drawn-json');

    expect(adultLabelled($page->getContent()))->toBeTrue()
        ->and(strpos($page->getContent(), AdultContent::metaTag()))->toBeLessThan(strpos($page->getContent(), '</head>'))
        ->and($page->headers->get(AdultContent::HEADER))->toBe(AdultContent::LABEL)
        ->and($json->getContent())->toBe('{"ok":true}')
        ->and($json->headers->get(AdultContent::HEADER))->toBe(AdultContent::LABEL);
});
