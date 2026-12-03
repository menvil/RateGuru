<?php

namespace App\Support\Games\Flow;

/**
 * What the flow rules need to know of the site beyond the flow itself: the
 * posts its steps link to (their title and whether they are published), the
 * rating groups, categories and tags that are active, whether each page
 * address its steps name is a page of this site, and — for a Duel — the
 * content sets and Personas its ladder names. Read once by
 * GameFlowFactsQuery; the rules stay free of the database.
 */
final readonly class FlowFacts
{
    /**
     * @param  array<int, array{title: string, published: bool}>  $posts
     * @param  list<string>  $ratingGroups
     * @param  list<string>  $categories
     * @param  list<string>  $tags
     * @param  array<string, bool>  $paths
     * @param  array<int, array{name: string, archived: bool, rounds: int, scored: int, answered: list<int>}>  $sets  the game's content sets a Duel names: each with the Personas who chose in every round
     * @param  array<int, array{name: string, persona: bool}>  $personas  the accounts a Duel names, and whether each is still a Persona
     */
    public function __construct(
        public array $posts = [],
        public array $ratingGroups = [],
        public array $categories = [],
        public array $tags = [],
        public array $paths = [],
        public array $sets = [],
        public array $personas = [],
    ) {}
}
