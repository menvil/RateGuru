<?php

namespace App\Http\Requests\Push;

use App\Enums\InstallPlatform;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The kind of device the site's script runs on, as it tells it
 * (docs/architecture/push.md, "Installing the app"): the server can't, an
 * iPad reading as a Mac.
 */
final class AppPlatformRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return ['platform' => ['required', Rule::enum(InstallPlatform::class)]];
    }

    public function platform(): InstallPlatform
    {
        return InstallPlatform::from((string) $this->validated('platform'));
    }
}
