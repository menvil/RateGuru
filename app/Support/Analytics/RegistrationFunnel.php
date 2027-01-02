<?php

namespace App\Support\Analytics;

/**
 * A registration funnel as read (RegistrationFunnelQuery): the people of each
 * step — each among the people of the steps before it, but for Google or
 * Facebook, counted whether or not the registration form was seen — the
 * people of each step who viewed a post, who voted and who signed up having
 * voted, everyone who signed up by any way,
 * what opened the dialog (by AuthTrigger, a person under each of their
 * openers) and why sign-ups were refused (by SignupRefusal, a person under
 * each reason they met). Pure.
 */
final readonly class RegistrationFunnel
{
    /** @var list<string> the steps, in order */
    public const array STEPS = ['landed', 'opened', 'register_form', 'started', 'sent_email', 'started_social', 'signed_up', 'confirmed', 'activated'];

    /** @var list<string> the steps a person goes through one after another, the ways to start signing up left out */
    public const array MAIN_STEPS = ['landed', 'opened', 'register_form', 'started', 'signed_up', 'confirmed', 'activated'];

    /** @var array<string, bool> the visits whose browsers a funnel counts, each flag of Analytics' row of a visit as it must be: the page ran, the browser new, no crawler's */
    public const array LANDED = ['opened' => true, 'known' => false, 'crawler' => false];

    /**
     * What a person did that the steps are made of, on any visit of the period
     * no crawler made: a column of Analytics' row of a visit compared with a
     * constant, by name — read from the rows by RegistrationFunnelQuery, kept
     * a set each in the cells by AnalyticsCellsQuery.
     *
     * @var array<string, array{0: literal-string, 1: '='|'>', 2: bool|int}>
     */
    public const array DID = [
        'auth_opened' => ['auth_opened', '=', true],
        'register_form' => ['register_form', '=', true],
        'signup_submitted' => ['signup_submitted', '=', true],
        'social_started' => ['social_started', '=', true],
        'signed_up' => ['signed_up', '=', true],
        'account' => ['account', '=', true],
        'activated' => ['activated', '=', true],
        'post_viewed' => ['post_viewed', '=', true],
        // A vote on any visit: a guest's waiting for an account counts as a member's does (docs/architecture/guest-votes.md).
        'voted' => ['votes', '>', 0],
    ];

    /**
     * @param  array<string, int>  $people  by step (STEPS)
     * @param  array<string, int>  $viewedPost  by main step (MAIN_STEPS)
     * @param  array<string, int>  $triggers  people by what opened the dialog, by key
     * @param  array<string, int>  $refusals  people by reason refused, by key
     * @param  int  $voted  the people who voted on a post, a guest's vote waiting for an account among them
     * @param  int  $signedUpVoted  the people who signed up and had voted
     */
    public function __construct(
        private array $people,
        private array $viewedPost,
        public int $signedUpAnyWay,
        public array $triggers,
        public array $refusals,
        public int $voted = 0,
        public int $signedUpVoted = 0,
    ) {}

    /** @return array<string, int> */
    public function people(): array
    {
        return array_merge(array_fill_keys(self::STEPS, 0), array_intersect_key($this->people, array_flip(self::STEPS)));
    }

    /** @return array<string, int> */
    public function viewedPost(): array
    {
        return array_merge(array_fill_keys(self::MAIN_STEPS, 0), array_intersect_key($this->viewedPost, array_flip(self::MAIN_STEPS)));
    }
}
