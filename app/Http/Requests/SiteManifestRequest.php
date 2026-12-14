<?php

namespace App\Http\Requests;

use App\Support\Push\AppHandoverCode;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The web manifest's one input: a hand-over code the page asks for it with
 * while Safari shows how to add the site (docs/architecture/push.md,
 * "Installing the app"). Anything that doesn't look like one is dropped,
 * never refused: the manifest is always served.
 */
final class SiteManifestRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $code = $this->query('handover');

        $this->replace(is_string($code) && AppHandoverCode::looksValid($code) ? ['handover' => $code] : []);
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return ['handover' => ['sometimes', 'string', 'size:22']];
    }
}
