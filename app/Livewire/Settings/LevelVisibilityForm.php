<?php

namespace App\Livewire\Settings;

use App\Actions\Users\UpdateLevelVisibilityAction;
use App\Models\User;
use App\Support\Engagement\EngagementOnSite;
use Illuminate\Contracts\View\View;
use Livewire\Component;

/**
 * Show my level (docs/architecture/engagement.md, "On the site"): on the
 * profile's settings while Engagement is on the site.
 */
class LevelVisibilityForm extends Component
{
    public mixed $show_level = true;

    /** Whether the last save was written, for the form to say so until the next change. */
    public bool $saved = false;

    public function mount(): void
    {
        /** @var User $user */
        $user = auth()->user();
        $this->show_level = (bool) $user->show_level;
    }

    public function updated(): void
    {
        $this->saved = false;
    }

    public function save(): void
    {
        $this->saved = false;

        /** @var User $member */
        $member = auth()->user();
        abort_unless(app(EngagementOnSite::class)->isForMember($member), 403);

        $this->validate(['show_level' => ['required', 'boolean']]);

        /** @var User $user */
        $user = auth()->user();
        $this->saved = app(UpdateLevelVisibilityAction::class)->handle($user, (bool) $this->show_level);
    }

    public function render(): View
    {
        return view('livewire.settings.level-visibility-form');
    }
}
