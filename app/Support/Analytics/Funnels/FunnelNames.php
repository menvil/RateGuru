<?php

namespace App\Support\Analytics\Funnels;

use App\Support\Analytics\AnalyticsSource;
use App\Support\Analytics\CampaignKey;

/**
 * What the posts, games, versions, medals, sources, campaigns and flow steps
 * funnels are narrowed to are called now, by their id or key
 * (FunnelNamesQuery). One no longer there is called by its number, so a
 * funnel saved before still says what it counts.
 */
final readonly class FunnelNames
{
    /**
     * @param  array<int, string>  $posts  by id, a post without a title left out
     * @param  array<int, string>  $games  by id
     * @param  array<int, string>  $versions  by id
     * @param  array<int, array{name: string, levels: array<int, string>}>  $medals  by id, the levels by number
     * @param  array<int, string>  $sources  paid sources, by id
     * @param  array<int, string>  $campaigns  paid campaigns, by id
     * @param  array<string, string>  $flowSteps  by their key
     */
    public function __construct(
        private array $posts = [],
        private array $games = [],
        private array $versions = [],
        private array $medals = [],
        private array $sources = [],
        private array $campaigns = [],
        private array $flowSteps = [],
    ) {}

    public function post(int $id): string
    {
        return isset($this->posts[$id]) ? '#'.$id.' '.$this->posts[$id] : 'post #'.$id;
    }

    public function game(int $id): string
    {
        return $this->games[$id] ?? 'game #'.$id;
    }

    public function version(int $id): string
    {
        return $this->versions[$id] ?? 'version #'.$id;
    }

    /** A medal, with the level it has to have reached. */
    public function medal(int $id, ?int $level = null): string
    {
        $name = $this->medals[$id]['name'] ?? 'medal #'.$id;

        return $level === null ? $name : $name.' · '.($this->medals[$id]['levels'][$level] ?? 'level '.$level).' or higher';
    }

    public function source(string $key): string
    {
        return AnalyticsSource::label($key, $this->sources);
    }

    public function campaign(string $key): string
    {
        return CampaignKey::label($key, $this->campaigns);
    }

    /** A step of a flow: by its key, or — recorded before steps had one — by its type. */
    public function flowStep(string $key): string
    {
        return $this->flowSteps[$key] ?? 'step '.$key;
    }
}
