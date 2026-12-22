<?php

use App\Enums\ContentRating;
use App\Models\Post;
use App\Models\User;

/*
 * What a post's page and a profile say they are, as schema.org JSON-LD
 * (docs/architecture/seo.md, "What a page is"): a post is a
 * SocialMediaPosting with its author, date, picture and counts, family
 * friendly only when it is known to be safe; a profile worth a search result
 * is a ProfilePage about its member, and one below the bar says nothing.
 */

it('says what a post is: who posted it, when, with what picture, and how it was received', function () {
    $author = User::factory()->create(['username' => 'mia', 'display_name' => 'Mia R']);
    $post = Post::factory()->published()->for($author)->create([
        'title' => 'Sunset at the pier',
        'content_rating' => ContentRating::Sfw,
        'upvotes_count' => 12,
        'comments_count' => 3,
    ]);

    [$data] = structuredDataOf($this->get(route('posts.show', $post))->assertOk()->getContent());

    expect($data['@type'])->toBe('SocialMediaPosting')
        ->and($data['url'])->toBe(canonical_post_url($post))
        ->and($data['headline'])->toContain('Sunset at the pier')
        ->and($data['datePublished'])->toBe($post->published_at->toIso8601String())
        ->and($data['isFamilyFriendly'])->toBeTrue()
        ->and($data['author'])->toBe(['@type' => 'Person', 'name' => 'Mia R', 'alternateName' => '@mia', 'url' => route('profile.show', 'mia')])
        ->and($data['interactionStatistic'])->toBe([
            ['@type' => 'InteractionCounter', 'interactionType' => 'https://schema.org/LikeAction', 'userInteractionCount' => 12],
            ['@type' => 'InteractionCounter', 'interactionType' => 'https://schema.org/CommentAction', 'userInteractionCount' => 3],
        ]);
});

it('names a deleted author as the post\'s page does: no handle, no profile', function () {
    $post = Post::factory()->published()->for(User::factory()->tombstoned())->create();

    [$data] = structuredDataOf($this->get(route('posts.show', $post))->assertOk()->getContent());

    expect($data['author'])->toBe(['@type' => 'Person', 'name' => __('ui.user.deleted')]);
});

it('calls a post family friendly only when it is known to be safe', function (ContentRating $rating, bool $friendly) {
    $post = Post::factory()->published()->create(['content_rating' => $rating]);

    [$data] = structuredDataOf($this->get(route('posts.show', $post))->getContent());

    expect($data['isFamilyFriendly'])->toBe($friendly);
})->with([
    'safe' => [ContentRating::Sfw, true],
    'nudity' => [ContentRating::Nsfw, false],
    'not rated yet' => [ContentRating::Unknown, false],
]);

it('cannot be closed by a post\'s title: its JSON-LD keeps a script\'s end inside its strings', function () {
    $post = Post::factory()->published()->create(['title' => '</script><script>alert(1)</script>']);

    $html = $this->get(route('posts.show', $post))->getContent();

    expect($html)->not->toContain('</script><script>alert(1)')
        ->and(structuredDataOf($html)[0]['headline'])->toContain('</script><script>alert(1)</script>');
});

it('says who a profile worth a search result is about, and nothing of one below the bar', function () {
    $member = User::factory()->create(['username' => 'leo', 'display_name' => 'Leo', 'created_at' => now()->subDays(30), 'trust_level' => 10, 'bio' => 'Sunsets & piers']);
    Post::factory()->published()->for($member)->count(2)->create();
    $newcomer = User::factory()->create(['created_at' => now()->subDay()]);
    Post::factory()->published()->for($newcomer)->create();

    [$data] = structuredDataOf($this->get(route('profile.show', 'leo'))->assertOk()->getContent());

    expect($data['@type'])->toBe('ProfilePage')
        ->and($data['url'])->toBe(route('profile.show', 'leo'))
        ->and($data['mainEntity'])->toMatchArray([
            '@type' => 'Person',
            'name' => 'Leo',
            'alternateName' => '@leo',
            'description' => 'Sunsets & piers',
        ])
        // The page says nowhere when the account was opened, so neither does this.
        ->and($data)->not->toHaveKey('dateCreated')
        ->and($data['mainEntity']['interactionStatistic'][0])->toBe(['@type' => 'InteractionCounter', 'interactionType' => 'https://schema.org/WriteAction', 'userInteractionCount' => 2])
        ->and(structuredDataOf($this->get(route('profile.show', $newcomer->username))->getContent()))->toBe([]);
});

it('says who a profile is about on its first page alone, a later one being more of their posts', function () {
    $member = User::factory()->create(['username' => 'leo', 'created_at' => now()->subDays(30), 'trust_level' => 10]);
    Post::factory()->published()->for($member)->count(13)->create();

    expect(structuredDataOf($this->get('/u/leo')->assertOk()->getContent()))->toHaveCount(1)
        ->and(structuredDataOf($this->get('/u/leo?page=2')->assertOk()->getContent()))->toBe([]);
});
