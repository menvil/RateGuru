<?php

namespace App\Livewire\Profile;

use App\Actions\Profile\UpdateUserProfileAction;
use App\Exceptions\Profile\CannotUpdateProfileException;
use App\Models\User;
use App\Services\Media\Exceptions\ErasedImageException;
use App\Services\Media\Exceptions\ImageIngestException;
use App\Support\Media\UploadRefusals;
use App\Support\Profile\ProfileValidationRules;
use App\View\Components\AccountRestrictionNotice;
use Illuminate\Contracts\View\View;
use Illuminate\Validation\Rules\File;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

class EditProfileForm extends Component
{
    use WithFileUploads;

    public mixed $display_name = null;

    public mixed $bio = null;

    public mixed $profile_website_url = null;

    public string $rating_activity_visibility = 'private';

    /** @var TemporaryUploadedFile|null */
    public $avatar = null;

    public ?string $submitError = null;

    /** Whether the last save was written, for the form to say so until the next change. */
    public bool $saved = false;

    public function mount(): void
    {
        /** @var User $user */
        $user = auth()->user();
        $this->display_name = $user->display_name;
        $this->bio = $user->bio;
        $this->profile_website_url = $user->profile_website_url;
        $this->rating_activity_visibility = $user->rating_activity_visibility->value;
    }

    public function updated(): void
    {
        $this->saved = false;
    }

    public function save(UpdateUserProfileAction $action): void
    {
        $this->submitError = null;
        $this->saved = false;

        /** @var User $user */
        $user = auth()->user();

        $rules = array_merge(
            app(ProfileValidationRules::class)->rules($user->display_name),
            ['avatar' => $this->avatarRules()],
        );

        $validated = $this->validate($rules, UploadRefusals::ofImage('avatar'));
        $validated['rating_activity_visibility'] ??= $this->rating_activity_visibility;

        try {
            $action->execute($user, $validated, $this->avatar);
            // Saved once: the next save of this page is a profile edit, not
            // another new avatar made from the same upload, whose original
            // goes now rather than with Livewire's daily clean-up.
            $this->avatar?->delete();
            $this->reset('avatar');
            $this->saved = true;
        } catch (ErasedImageException) {
            $this->submitError = __('ui.upload.error_erased');
        } catch (ImageIngestException $e) {
            report($e);
            $this->submitError = __('ui.upload.error_invalid_image');
        } catch (CannotUpdateProfileException) {
            $this->submitError = __(AccountRestrictionNotice::messageKeyFor($user->status) ?? 'ui.account_restriction.shadowbanned');
        }
    }

    /** @return list<mixed> */
    private function avatarRules(): array
    {
        $maxKb = (int) config('uploads.images.max_kilobytes', 5120);

        // The formats the avatar ingest takes, so anything else is refused
        // here by the field rather than after the rest of the profile.
        return [
            'nullable',
            File::image()->types(config('uploads.images.mimes', ['jpg', 'jpeg', 'png', 'webp']))->max($maxKb),
        ];
    }

    public function render(): View
    {
        return view('livewire.profile.edit-profile-form', [
            // The picker offers only what the save takes.
            'avatarAccept' => collect((array) config('uploads.images.mimes', ['jpg', 'jpeg', 'png', 'webp']))
                ->map(fn (string $extension): string => '.'.$extension)
                ->implode(','),
        ]);
    }
}
