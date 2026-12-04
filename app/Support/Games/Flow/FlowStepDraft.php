<?php

namespace App\Support\Games\Flow;

use App\Enums\GameFlowStepType;
use App\Enums\GameOnward;
use App\Enums\GamePageDestination;
use App\Enums\GamePostTarget;
use App\Enums\GameSignupMode;
use App\Enums\GameStepAudience;

/**
 * A flow step as an editor or a snapshot holds it: its type, audience,
 * settings and English texts by column. Its key is stable across saves, so a
 * player standing on it keeps standing on it.
 */
final readonly class FlowStepDraft
{
    /**
     * @param  array<string, bool|int|float|string|null>  $settings
     * @param  array<string, string|null>  $texts
     */
    public function __construct(
        public string $key,
        public GameFlowStepType $type,
        public GameStepAudience $audience = GameStepAudience::All,
        public array $settings = [],
        public array $texts = [],
    ) {}

    public function setting(string $key): bool|int|float|string|null
    {
        return $this->settings[$key] ?? $this->type->defaultSettings()[$key] ?? null;
    }

    public function text(string $column): string
    {
        return trim((string) ($this->texts[$column] ?? ''));
    }

    public function signup(): GameSignupMode
    {
        return GameSignupMode::tryFrom((string) $this->setting('signup')) ?? GameSignupMode::Inline;
    }

    /** Where Full Result sends the visitor on; every other step goes on to the next. */
    public function onward(): GameOnward
    {
        return $this->type === GameFlowStepType::FullResult ? (GameOnward::tryFrom((string) $this->setting('onward')) ?? GameOnward::Next) : GameOnward::Next;
    }

    public function postTarget(): GamePostTarget
    {
        return GamePostTarget::tryFrom((string) $this->setting('post_target')) ?? GamePostTarget::LastPick;
    }

    public function destination(): GamePageDestination
    {
        return GamePageDestination::tryFrom((string) $this->setting('destination')) ?? GamePageDestination::Category;
    }

    /** @return list<string> the rating groups the post the step sends the visitor to asks */
    public function askGroups(): array
    {
        $groups = trim((string) $this->setting('ask_groups'));

        return $groups === '' ? [] : explode(',', $groups);
    }

    /**
     * Whether the step asks an anonymous visitor for an account: Registration,
     * Full Result with its sign-up set into it while it sends nobody on, or
     * Result Preview asking before the result.
     */
    public function asksForAccount(): bool
    {
        return match ($this->type) {
            GameFlowStepType::Registration => true,
            GameFlowStepType::FullResult => $this->onward() === GameOnward::Next
                && (GameSignupMode::tryFrom((string) $this->setting('signup')) ?? GameSignupMode::Inline) === GameSignupMode::Inline,
            GameFlowStepType::ResultPreview => (bool) $this->setting('ask_signup'),
            default => false,
        };
    }

    /** Whether the step lets an anonymous visitor on only with an account: Result Preview asking, without its Not now link. */
    public function needsAccount(): bool
    {
        return $this->type === GameFlowStepType::ResultPreview && $this->asksForAccount() && ! (bool) $this->setting('not_now');
    }

    /** Whether the step sends the visitor to a post: Go to Post, or Full Result going on to one. */
    public function sendsToPost(): bool
    {
        return $this->type === GameFlowStepType::GoToPost || $this->onward() === GameOnward::Post;
    }

    /** Whether the step sends the visitor to the feed: Go to Feed, or Full Result going on to it. */
    public function sendsToFeed(): bool
    {
        return $this->type === GameFlowStepType::Feed || $this->onward() === GameOnward::Feed;
    }

    /** Whether the step sends the visitor to a page — a category, a tag, a page or another site: Go to Page, or Full Result going on to one. */
    public function sendsToPage(): bool
    {
        return $this->type === GameFlowStepType::GoToPage || $this->onward() === GameOnward::Page;
    }

    /**
     * The columns of the English texts the step needs. Some are needed only
     * by how the step is set: a skip link only while the email is optional,
     * a consent label only while the checkbox is shown, a teaser only while
     * it stands in for the player's numbers, a Continue button only while
     * no sign-up stands in its place.
     *
     * @return list<string>
     */
    public function requiredTexts(): array
    {
        $required = [];

        foreach ($this->type->texts() as $column => $text) {
            if ($text['required']
                || ($this->type === GameFlowStepType::EmailCapture && $column === 'secondary_label' && ! $this->setting('required'))
                || ($this->type === GameFlowStepType::EmailCapture && $column === 'consent_label' && (bool) $this->setting('consent_enabled'))
                || ($this->type === GameFlowStepType::ResultPreview && $column === 'body' && ! $this->setting('show_partial'))
                || ($this->type === GameFlowStepType::ResultPreview && $column === 'button_label' && ! $this->asksForAccount())) {
                $required[] = $column;
            }
        }

        return $required;
    }

    /**
     * The labels of the English texts the step needs and lacks.
     *
     * @return list<string>
     */
    public function missingTexts(): array
    {
        $texts = $this->type->texts();
        $missing = array_filter($this->requiredTexts(), fn (string $column): bool => $this->text($column) === '');

        return array_values(array_map(fn (string $column): string => $texts[$column]['label'], $missing));
    }
}
