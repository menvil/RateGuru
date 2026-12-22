<?php

namespace App\Support\Games;

use App\Enums\GameAudience;

/**
 * What a live game loses with posts that leave the site: the versions in
 * traffic that show one, which stop being given out as a whole, and whom that
 * leaves with no version at all — the visitors of one audience, or everyone.
 */
final readonly class GameLosingPosts
{
    /**
     * @param  non-empty-list<LostGameVersion>  $versions
     * @param  list<GameAudience>  $audiences  the audiences that had a version and are left without one
     * @param  bool  $stops  no audience is left with one: the game itself stops
     */
    public function __construct(
        public int $gameId,
        public string $title,
        public array $versions,
        public array $audiences,
        public bool $stops,
    ) {}

    /** Where the posts are: "pair 5", or "pair 2 (V1) and pair 5 (V2)" where the versions differ. */
    public function place(): string
    {
        $places = array_values(array_unique(array_map(fn (LostGameVersion $version): string => $version->place(), $this->versions)));

        return count($places) === 1
            ? $places[0]
            : LostGameVersion::listed(array_map(fn (LostGameVersion $version): string => "{$version->place()} ({$version->label})", $this->versions));
    }

    /** The versions, as "V1" or "V1 and V2". */
    public function versionNames(): string
    {
        return LostGameVersion::listed(array_map(fn (LostGameVersion $version): string => $version->label, $this->versions));
    }

    /** Whom it stops for, as "players" or "logged-in players"; null when everyone is left with another version. */
    public function whom(): ?string
    {
        return match (true) {
            $this->stops => 'players',
            $this->audiences === [] => null,
            default => LostGameVersion::listed(array_map(fn (GameAudience $audience): string => mb_strtolower($audience->label()), $this->audiences)),
        };
    }

    /** The content set to open to replace the post. */
    public function setId(): int
    {
        return $this->versions[0]->setId();
    }
}
