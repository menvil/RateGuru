<?php

namespace App\Enums;

use App\Support\Analytics\Funnels\FunnelAudience;
use App\Support\Analytics\Funnels\FunnelDefinition;
use App\Support\Analytics\Funnels\FunnelStep;
use Illuminate\Support\Str;

/**
 * What of the other tabs of Analytics a new funnel can be started from: a
 * card's own steps, put in order, or the way from a campaign to an account —
 * of the people the tab was narrowed to, each open to change before it is
 * saved.
 */
enum FunnelStart: string
{
    case Acquisition = 'acquisition';
    case Registration = 'registration';
    case Campaign = 'campaign';

    /** How much of a campaign's name is kept, so a funnel can have it with what follows. */
    private const int CAMPAIGN_CHARACTERS = 100;

    /** @param  string|null  $campaign  what the campaign is called */
    public function name(?string $campaign): string
    {
        return match ($this) {
            self::Acquisition => 'Acquisition',
            self::Registration => 'Registration',
            // As long as a network made it: cut, what it is the start of is still said.
            self::Campaign => Str::limit($campaign ?? 'Campaign', self::CAMPAIGN_CHARACTERS - 1, '…').' → sign-up',
        };
    }

    /** Where it came from, and how it may differ from what it was started from. */
    public function origin(FunnelAudience $who): string
    {
        return match ($this) {
            self::Acquisition => 'From the Acquisition funnel: its steps but the game’s goal and the sign-up form, since a funnel has six at most, here one after another within a week',
            // The card's other pages are a game's too.
            self::Registration => 'From the Registration funnel: the steps everyone takes, by email or with Google or Facebook, here one after another within a week'.($who->landing === 'other' ? ', and without a game’s pages, which are a landing of their own' : ''),
            self::Campaign => 'From Campaigns: what the people of this campaign do within a day',
        };
    }

    public function definition(FunnelAudience $who): FunnelDefinition
    {
        $steps = fn (FunnelStepType ...$types): array => array_values(array_map(FunnelStep::of(...), $types));

        return match ($this) {
            self::Acquisition => new FunnelDefinition($steps(FunnelStepType::Landed, FunnelStepType::GameStarted, FunnelStepType::GameFinished, FunnelStepType::SignedUp, FunnelStepType::Confirmed, FunnelStepType::Activated), audience: $who),
            // Not the form: whoever goes on with Google or Facebook from the sign-in form never sees it.
            self::Registration => new FunnelDefinition($steps(FunnelStepType::Landed, FunnelStepType::AuthOpened, FunnelStepType::SignedUp, FunnelStepType::Confirmed, FunnelStepType::Activated), audience: $who),
            self::Campaign => new FunnelDefinition($steps(FunnelStepType::Landed, FunnelStepType::PostOpened, FunnelStepType::Voted, FunnelStepType::SignedUp), window: FunnelWindow::Day, audience: $who),
        };
    }
}
