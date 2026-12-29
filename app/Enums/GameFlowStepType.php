<?php

namespace App\Enums;

/**
 * The screens a flow is made of. Each type has a fixed place relative to the
 * game (stage), a fixed meaning for each of its texts, and the settings
 * GameFlowStepSettings checks. There is no other kind of step.
 *
 * A text is one of the step's text columns, or — for a type with more texts
 * than columns, such as Duel — a key of its own (GameFlowStep::text()).
 */
enum GameFlowStepType: string
{
    case Landing = 'landing';
    case Intro = 'intro';
    case Instructions = 'instructions';
    case Game = 'game';
    case ResultPreview = 'result_preview';
    case EmailCapture = 'email_capture';
    case FullResult = 'full_result';
    case Duel = 'duel';
    case Registration = 'registration';
    case Share = 'share';
    case NextGame = 'next_game';
    case Feed = 'feed';
    case GoToPost = 'go_to_post';
    case GoToPage = 'go_to_page';

    /** The text columns a step has, in the order an editor shows them. */
    public const TEXT_COLUMNS = ['title', 'body', 'button_label', 'secondary_label', 'field_label', 'notice', 'consent_label'];

    public function label(): string
    {
        return match ($this) {
            self::Landing => 'Landing',
            self::Intro => 'Intro',
            self::Instructions => 'Instructions',
            self::Game => 'Game',
            self::ResultPreview => 'Result Preview',
            self::EmailCapture => 'Email Capture',
            self::FullResult => 'Full Result',
            self::Duel => 'Duel',
            self::Registration => 'Registration CTA',
            self::Share => 'Share',
            self::NextGame => 'Next Game',
            self::Feed => 'Go to Feed',
            self::GoToPost => 'Go to Post',
            self::GoToPage => 'Go to Page',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::Landing => 'Hero, cover and start button',
            self::Intro => 'Short welcome before playing',
            self::Instructions => 'How to play, in a few lines',
            self::Game => 'The rounds of the version',
            self::ResultPreview => 'Teaser before the full result',
            self::EmailCapture => 'Ask for an email address',
            self::FullResult => 'Score and result profile',
            self::Duel => 'Beat Personas one after another, each on a set of its own',
            self::Registration => 'Invite to create an account',
            self::Share => 'Share the result',
            self::NextGame => 'Suggest another game',
            self::Feed => 'Send the visitor to the feed',
            self::GoToPost => 'Open a post: one you link to, their last pick or a fresh one',
            self::GoToPage => 'Send the visitor to a category, a tag, a page or another site',
        };
    }

    public function icon(): string
    {
        return match ($this) {
            self::Landing => 'flag',
            self::Intro => 'message-square',
            self::Instructions => 'list',
            self::Game => 'gamepad-2',
            self::ResultPreview => 'eye',
            self::EmailCapture => 'mail',
            self::FullResult => 'award',
            self::Duel => 'swords',
            self::Registration => 'user-plus',
            self::Share => 'share-2',
            self::NextGame => 'arrow-right',
            self::Feed => 'home',
            self::GoToPost => 'thumbs-up',
            self::GoToPage => 'arrow-up-right',
        };
    }

    public function stage(): GameFlowStage
    {
        return match ($this) {
            self::Landing, self::Intro, self::Instructions => GameFlowStage::BeforeGame,
            self::Game => GameFlowStage::Game,
            self::ResultPreview, self::EmailCapture, self::FullResult, self::Duel, self::Registration, self::Share => GameFlowStage::AfterGame,
            self::NextGame, self::Feed, self::GoToPost, self::GoToPage => GameFlowStage::Exit,
        };
    }

    /**
     * The audience a step of this type always has, or null when an
     * administrator chooses it. An email or an account is asked of anonymous
     * visitors only: a signed-in player has both.
     */
    public function fixedAudience(): ?GameStepAudience
    {
        return match ($this) {
            self::EmailCapture, self::Registration => GameStepAudience::Anonymous,
            self::Share, self::NextGame, self::Feed, self::GoToPost, self::GoToPage => null,
            default => GameStepAudience::All,
        };
    }

    /**
     * What each text means for this type, by column or key: its label in the
     * editor and whether English text is always required. Columns a type does
     * not use are left out and stay empty. A Duel's texts are optional: left
     * empty, players read the site's own words.
     *
     * @return array<string, array{label: string, required: bool}>
     */
    public function texts(): array
    {
        return match ($this) {
            self::Landing => [
                'title' => ['label' => 'Hero title', 'required' => true],
                'body' => ['label' => 'Subtitle', 'required' => false],
                'button_label' => ['label' => 'Button text', 'required' => true],
            ],
            self::Intro, self::Instructions => [
                'title' => ['label' => 'Title', 'required' => true],
                'body' => ['label' => 'Text', 'required' => false],
                'button_label' => ['label' => 'Button text', 'required' => true],
            ],
            self::Game => [],
            self::ResultPreview => [
                'title' => ['label' => 'Headline', 'required' => true],
                'body' => ['label' => 'Teaser message', 'required' => false],
                // Needed only while the button opens the result, not while sign-up stands in its place.
                'button_label' => ['label' => 'Continue button', 'required' => false],
                'notice' => ['label' => 'Sign-up prompt', 'required' => false],
                'secondary_label' => ['label' => 'Not now link', 'required' => false],
            ],
            self::EmailCapture => [
                'title' => ['label' => 'Title', 'required' => true],
                'body' => ['label' => 'Supporting text', 'required' => false],
                'field_label' => ['label' => 'Email field label', 'required' => true],
                'button_label' => ['label' => 'Submit button', 'required' => true],
                'secondary_label' => ['label' => 'Skip link label', 'required' => false],
                'notice' => ['label' => 'Privacy notice', 'required' => true],
                'consent_label' => ['label' => 'Consent label', 'required' => false],
            ],
            self::FullResult => [
                'title' => ['label' => 'Sign-up title', 'required' => false],
                'body' => ['label' => 'Sign-up text', 'required' => false],
                'secondary_label' => ['label' => 'Way-on title', 'required' => false],
                'notice' => ['label' => 'Way-on text', 'required' => false],
                'button_label' => ['label' => 'Way-on button', 'required' => false],
                // While the result waits for a guest's account (guest_result hidden): its own words, by key.
                'locked_title' => ['label' => 'Headline', 'required' => false],
                'locked_prompt' => ['label' => 'Sign-up prompt', 'required' => false],
                'locked_more' => ['label' => '“Not now?” heading', 'required' => false],
            ],
            self::Duel => [
                'challenge_title' => ['label' => 'Challenge title', 'required' => false],
                'challenge_text' => ['label' => 'Challenge text', 'required' => false],
                'challenge_button' => ['label' => 'Challenge button', 'required' => false],
                'ladder_title' => ['label' => 'Ladder title', 'required' => false],
                'win_title' => ['label' => 'Win title', 'required' => false],
                'next_button' => ['label' => 'Next rival button', 'required' => false],
                'lose_title' => ['label' => 'Loss title', 'required' => false],
                'rematch_button' => ['label' => 'Rematch button', 'required' => false],
                'save_title' => ['label' => 'Save reminder title', 'required' => false],
                'save_text' => ['label' => 'Save reminder text', 'required' => false],
                'gate_title' => ['label' => 'Gate title', 'required' => false],
                'gate_text' => ['label' => 'Gate text', 'required' => false],
                'gate_skip' => ['label' => 'Gate “Not now”', 'required' => false],
                'champion_title' => ['label' => 'Champion title', 'required' => false],
                'champion_text' => ['label' => 'Champion text', 'required' => false],
            ],
            self::Registration => [
                'title' => ['label' => 'Title', 'required' => true],
                'body' => ['label' => 'Description', 'required' => false],
                'button_label' => ['label' => 'Create account button', 'required' => true],
                'secondary_label' => ['label' => 'Log-in link', 'required' => false],
            ],
            self::Share => [
                'title' => ['label' => 'Title', 'required' => false],
                'body' => ['label' => 'Share text', 'required' => true],
            ],
            self::NextGame => [
                'title' => ['label' => 'Title', 'required' => false],
                'button_label' => ['label' => 'Button label', 'required' => true],
            ],
            self::Feed => [
                'title' => ['label' => 'Title', 'required' => false],
                'body' => ['label' => 'Text', 'required' => false],
                'button_label' => ['label' => 'Button label', 'required' => true],
            ],
            self::GoToPost => [
                'title' => ['label' => 'Title', 'required' => true],
                'body' => ['label' => 'Text', 'required' => false],
                'button_label' => ['label' => 'Button label', 'required' => true],
            ],
            self::GoToPage => [
                'title' => ['label' => 'Title', 'required' => true],
                'button_label' => ['label' => 'Button label', 'required' => true],
            ],
        };
    }

    /**
     * The English a new step of this type starts with. None of it promises
     * anything the site does not do: an email is kept, never sent.
     *
     * @return array<string, string>
     */
    public function defaultTexts(): array
    {
        return match ($this) {
            self::Landing => [
                'title' => 'Which one would you pick?',
                'body' => 'Pick the photo you like more in each pair and see how your taste compares with the crowd.',
                'button_label' => 'Start playing',
            ],
            self::Intro => [
                'title' => 'Welcome',
                'body' => 'A few quick pairs. Go with your gut.',
                'button_label' => 'Continue',
            ],
            self::Instructions => [
                'title' => 'How it works',
                'body' => "Look at two photos.\nPick the one you like more.\nSee how the crowd voted.",
                'button_label' => 'Continue',
            ],
            self::Game => [],
            self::ResultPreview => [
                'title' => 'You matched {matches} of {total}',
                'body' => 'Your result profile is ready.',
                'button_label' => 'See my profile',
                'notice' => '',
                'secondary_label' => '',
            ],
            self::EmailCapture => [
                'title' => 'Before your result',
                'body' => 'Leave your email with your result.',
                'field_label' => 'Email address',
                'button_label' => 'Continue',
                'secondary_label' => 'Skip for now',
                'notice' => 'We keep your email with your result and never share it. We only send you news if you tick the box below.',
                'consent_label' => 'Tell me about new games and news',
            ],
            self::FullResult => [
                'title' => 'Keep playing',
                'body' => 'Create a free account to vote, comment and play more games.',
                'secondary_label' => '',
                'notice' => '',
                'button_label' => '',
            ],
            // The site's own words (games.duel.*) as an administrator writes them: its other languages come from there too (DuelDefaultTexts).
            self::Duel => [
                'challenge_title' => 'Beat {rival}',
                'challenge_text' => 'A new set of pairs. Match the crowd {target} times or more: a tie counts for you.',
                'challenge_button' => 'Accept the challenge',
                'ladder_title' => 'Beat {count} rivals in a row',
                'win_title' => 'You won',
                'next_button' => 'Next: {rival}',
                'lose_title' => 'Almost!',
                'rematch_button' => 'Rematch with new pairs',
                'save_title' => 'Save your progress',
                'save_text' => 'Without an account, your wins are lost when you leave.',
                'gate_title' => 'Save your progress before you face {rival}',
                'gate_text' => 'Without an account, your wins won’t be saved.',
                'gate_skip' => 'Not now',
                'champion_title' => 'You beat the boss!',
                'champion_text' => 'You beat all {count} rivals in a row.',
            ],
            self::Registration => [
                'title' => 'Create your free account',
                'body' => 'Join to vote, comment and play more games.',
                'button_label' => 'Create free account',
                'secondary_label' => 'Already have an account? Log in',
            ],
            self::Share => [
                'title' => 'Share your result',
                'body' => 'I got {profile} in {game}. What is your taste?',
            ],
            self::NextGame => [
                'title' => 'Up next',
                'button_label' => 'Play next',
            ],
            self::Feed => [
                'title' => 'Keep rating',
                'body' => 'Vote on a few more posts while you’re here.',
                'button_label' => 'Go to the feed',
            ],
            self::GoToPost => [
                'title' => 'One more: rate this post',
                'body' => 'See how everyone voted, and add your vote.',
                'button_label' => 'Rate it',
            ],
            self::GoToPage => [
                'title' => 'More like this',
                'button_label' => 'Take a look',
            ],
        };
    }

    /**
     * The settings a new step of this type starts with.
     *
     * @return array<string, bool|int|float|string|null>
     */
    public function defaultSettings(): array
    {
        return match ($this) {
            self::Landing => ['show_branding' => true],
            self::Game => ['advance' => GameAdvanceMode::Auto->value, 'advance_seconds' => 2.5],
            self::ResultPreview => ['show_partial' => true, 'ask_signup' => false, 'not_now' => true],
            self::EmailCapture => ['required' => false, 'skip_known' => true, 'consent_enabled' => true],
            self::FullResult => [
                'show_score' => true,
                'show_profile' => true,
                'share_enabled' => true,
                'signup' => GameSignupMode::Inline->value,
                // A guest's result: shown, or hidden until they sign up — and what else is offered them then, in this order.
                'guest_result' => GameGuestResult::Shown->value,
                'offer_duel' => true,
                'offer_post' => false,
                'offer_feed' => false,
                'offer_replay' => false,
                'offer_result' => true,
                'offer_order' => implode(',', GameResultOffer::values()),
                // While the result waits for a guest's account: Google's sign-in card offered by itself, as the lock shows (GoogleSignInButton).
                'google_card' => false,
                // What the lock shows of the result before the guest signs up: the score, and the profile's name. The card
                // shows both, always, once the result is theirs. A step saved before these were asked keeps its lock as it
                // was: its show_score for the score (GameFlowStepSettings, FlowStepDraft::lockShowsScore()), no profile.
                'lock_shows_score' => true,
                'lock_shows_profile' => false,
                'onward' => GameOnward::Next->value,
                'post_target' => GamePostTarget::LastPick->value,
                'post_id' => null,
                'ask_vote' => true,
                'ask_groups' => '',
                'auto_open' => false,
                'post_author' => true,
                'post_votes' => true,
                'post_likes' => true,
                'post_comments' => true,
                'feed_sort' => '',
                'destination' => GamePageDestination::Category->value,
                'category' => '',
                'tag' => '',
                'path' => '',
                'url' => '',
                'new_tab' => false,
            ],
            self::Duel => [
                'mode' => 'ladder',
                'rungs' => '',
                'rematches' => 1,
                'rematch_sets' => '',
                'gate' => GameDuelGate::BeforeBoss->value,
                'gate_mode' => GameDuelGateMode::PlayUnsaved->value,
                'save_screens' => 'result,ladder,win,lose',
                'share_buttons' => 'share,link,x,facebook,whatsapp,telegram,email',
            ],
            self::NextGame => ['next_game_id' => null],
            self::Feed => ['feed_sort' => ''],
            self::GoToPost => [
                'post_target' => GamePostTarget::LastPick->value,
                'post_id' => null,
                'ask_vote' => true,
                'ask_groups' => '',
                'auto_open' => false,
                'post_author' => true,
                'post_votes' => true,
                'post_likes' => true,
                'post_comments' => true,
            ],
            self::GoToPage => [
                'destination' => GamePageDestination::Category->value,
                'category' => '',
                'tag' => '',
                'path' => '',
                'url' => '',
                'new_tab' => false,
            ],
            default => [],
        };
    }

    /**
     * The texts of this type's own keys, as a step keeps them: trimmed, and
     * only those written — an empty one leaves players the site's words.
     *
     * @param  array<string, mixed>  $texts  by column or key
     * @return array<string, string>|null
     */
    public function keyedTexts(array $texts): ?array
    {
        $keyed = [];

        foreach (array_keys($this->texts()) as $key) {
            $value = trim((string) ($texts[$key] ?? ''));

            if (! self::isColumn($key) && $value !== '') {
                $keyed[$key] = $value;
            }
        }

        return $keyed === [] ? null : $keyed;
    }

    /** Whether a text of this type is one of the step's columns, rather than a key of its own. */
    public static function isColumn(string $text): bool
    {
        return in_array($text, self::TEXT_COLUMNS, true);
    }

    public function isExit(): bool
    {
        return $this->stage() === GameFlowStage::Exit;
    }
}
