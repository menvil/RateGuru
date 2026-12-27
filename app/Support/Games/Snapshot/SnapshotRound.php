<?php

namespace App\Support\Games\Snapshot;

use App\Enums\GameRoundMode;

/**
 * A round as published. `answer` is the option that earns the point — the
 * crowd's pick as the votes stood at publication, or the correct option —
 * and null for a round that plays without points.
 */
final readonly class SnapshotRound
{
    /** @param  list<SnapshotOption>  $options */
    public function __construct(
        public string $key,
        public LocalizedText $question,
        public LocalizedText $description,
        public LocalizedText $reveal,
        public GameRoundMode $mode,
        public bool $scored,
        public bool $showCrowd,
        public ?int $answer,
        public array $options,
    ) {}

    /**
     * Whether an option of the round is one of these posts.
     *
     * @param  list<int>  $postIds
     */
    public function shows(array $postIds): bool
    {
        foreach ($this->options as $option) {
            if ($option->postId !== null && in_array($option->postId, $postIds, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The rounds a player's matches are counted out of: a game's, or a
     * Duel's set's.
     *
     * @param  list<self>  $rounds
     */
    public static function scoredCount(array $rounds): int
    {
        return count(array_filter($rounds, fn (self $round): bool => $round->scored));
    }

    /**
     * Whether every round that scores is decided by the crowd, so a result is
     * told as matching the crowd rather than as being right.
     *
     * @param  list<self>  $rounds
     */
    public static function scoreByCrowdOnly(array $rounds): bool
    {
        foreach ($rounds as $round) {
            if ($round->scored && $round->mode !== GameRoundMode::Crowd) {
                return false;
            }
        }

        return true;
    }

    /** @param  array<string, mixed>  $data */
    public static function fromArray(array $data): self
    {
        return new self(
            key: (string) $data['key'],
            question: LocalizedText::of($data['question'] ?? []),
            description: LocalizedText::of($data['description'] ?? []),
            reveal: LocalizedText::of($data['reveal'] ?? []),
            mode: GameRoundMode::from((string) $data['mode']),
            scored: (bool) $data['scored'],
            showCrowd: (bool) ($data['show_crowd'] ?? true),
            answer: isset($data['answer']) ? (int) $data['answer'] : null,
            options: array_values(array_map(fn (array $option): SnapshotOption => SnapshotOption::fromArray($option), (array) $data['options'])),
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'key' => $this->key,
            'question' => $this->question->toArray(),
            'description' => $this->description->toArray(),
            'reveal' => $this->reveal->toArray(),
            'mode' => $this->mode->value,
            'scored' => $this->scored,
            'show_crowd' => $this->showCrowd,
            'answer' => $this->answer,
            'options' => array_map(fn (SnapshotOption $option): array => $option->toArray(), $this->options),
        ];
    }

    public function option(int $position): ?SnapshotOption
    {
        foreach ($this->options as $option) {
            if ($option->position === $position) {
                return $option;
            }
        }

        return null;
    }
}
