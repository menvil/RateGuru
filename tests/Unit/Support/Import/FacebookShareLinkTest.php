<?php

use App\Support\Import\FacebookShareLink;

/*
 * Facebook's share links, and the page a server can read in their place: a
 * post — which Facebook sends a server not signed in to its login page from —
 * as the reel of the same id, which is public.
 */

it('knows a share link of any kind, and nothing else, on Facebook alone, over https', function (string $url, bool $share) {
    expect(FacebookShareLink::is($url))->toBe($share);
})->with([
    'a reel share' => ['https://www.facebook.com/share/r/1cNu51Ui5A/?mibextid=wwXIfr', true],
    'a video share' => ['https://www.facebook.com/share/v/1L1NvkkCyQ/', true],
    'a post share, on m.' => ['https://m.facebook.com/share/p/19q53r4WuR', true],
    'a reel itself' => ['https://www.facebook.com/reel/2177190282902266', false],
    'another site' => ['https://www.example.com/share/r/1cNu51Ui5A/', false],
    'plain http' => ['http://www.facebook.com/share/r/1cNu51Ui5A/', false],
]);

it('reads a post as the reel of its id, and a reel, a page\'s video or a watch page as themselves', function (?string $target, ?string $readable) {
    expect(FacebookShareLink::readable($target))->toBe($readable);
})->with([
    'a post' => ['https://www.facebook.com/story.php?story_fbid=1085683734522640&id=100043959461337&rdid=Vv&share_url=x', 'https://www.facebook.com/reel/1085683734522640'],
    'a reel' => ['https://www.facebook.com/reel/2177190282902266/?fs=e&rdid=Lr', 'https://www.facebook.com/reel/2177190282902266'],
    'a page\'s video' => ['https://www.facebook.com/kafe.finik.9/videos/1085683734522640/?x=1', 'https://www.facebook.com/kafe.finik.9/videos/1085683734522640/'],
    'a watch page' => ['https://www.facebook.com/watch/?v=1085683734522640&ref=share', 'https://www.facebook.com/watch/?v=1085683734522640'],
    'a watch page with no slash' => ['https://www.facebook.com/watch?v=1085683734522640', 'https://www.facebook.com/watch/?v=1085683734522640'],
    'a permalink' => ['https://www.facebook.com/permalink.php?story_fbid=1085683734522640&id=1', 'https://www.facebook.com/reel/1085683734522640'],
    'a page\'s video under its title' => ['https://www.facebook.com/kafe.finik.9/videos/a-title/1085683734522640/', 'https://www.facebook.com/kafe.finik.9/videos/a-title/1085683734522640/'],
    'a post known only by its pfbid' => ['https://www.facebook.com/story.php?story_fbid=pfbid02abcDEF&id=1', null],
    // A server not signed in is sent to log in first: the page it was asked for is read.
    'the login page in front of a post' => ['https://www.facebook.com/login/?next=https%3A%2F%2Fwww.facebook.com%2Fstory.php%3Fstory_fbid%3D3264543367240991%26id%3D1', 'https://www.facebook.com/reel/3264543367240991'],
    'the login page in front of the login page' => ['https://www.facebook.com/login/?next=https%3A%2F%2Fwww.facebook.com%2Flogin%2F', null],
    'a post with no id' => ['https://www.facebook.com/story.php?id=100043959461337', null],
    'a photo' => ['https://www.facebook.com/photo/?fbid=1085683734522640', null],
    'another site' => ['https://www.example.com/reel/2177190282902266', null],
    'nowhere' => [null, null],
]);
