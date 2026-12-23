<?php

namespace App\Support\Engagement;

use App\Enums\UserRole;
use App\Models\User;
use App\Support\Settings\ProjectSettingsManager;

/**
 * Whether members see Engagement on the site (docs/architecture/engagement.md,
 * "On the site"): the project's `allow_engagement` flag, off until an
 * administrator switches it on — and, for one member's level, whether they
 * show it.
 */
final readonly class EngagementOnSite
{
    public const string FLAG = 'allow_engagement';

    public function __construct(private ProjectSettingsManager $settings) {}

    public function isOn(): bool
    {
        return $this->settings->featureEnabled(self::FLAG);
    }

    /**
     * What drawing a member's level by their name reads of them (`x-user.level`): nothing while members do not see
     * Engagement.
     *
     * @return list<string> relations of User
     */
    public function levelRelations(): array
    {
        return $this->isOn() ? ['engagementProfile', 'shownTitle'] : [];
    }

    /** Whether a member's level is shown by their name: Engagement on, a member, and one who shows it. */
    public function showsLevelOf(?User $user): bool
    {
        return $user !== null && $user->show_level && $this->isForMember($user);
    }

    /**
     * Whether Engagement is there for this account: on, and a member's — staff and a Persona have no level, no journey
     * and nothing to hide.
     */
    public function isForMember(?User $user): bool
    {
        return $user !== null && $user->role === UserRole::User && $user->anonymized_at === null && $this->isOn();
    }
}
