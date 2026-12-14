<?php

namespace App\Http\Requests\Push;

use App\Http\Middleware\ReceiveAppHandover;
use App\Support\Push\AppHandoverCode;
use Illuminate\Foundation\Http\FormRequest;

/**
 * A hand-over code the Home Screen app's first start hands in, from the page
 * its start address drew (docs/architecture/push.md, "Installing the app").
 * Anything that doesn't look like a code is dropped, never refused: the app
 * goes on to its start address all the same.
 */
final class TakeAppHandoverRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $code = $this->input('code');

        $this->replace(is_string($code) && AppHandoverCode::looksValid($code) ? ['code' => $code] : []);
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return ['code' => ['sometimes', 'string', 'size:22']];
    }

    /**
     * The code, when it may be taken here: handed in by the site's own page —
     * `Sec-Fetch-Site` same-origin, or not sent — in a browser with no
     * visitor token of its own.
     */
    public function code(): ?string
    {
        $code = $this->validated('code');
        $fetchSite = $this->headers->get('Sec-Fetch-Site');

        return is_string($code) && ReceiveAppHandover::fresh($this) && ($fetchSite === null || $fetchSite === 'same-origin') ? $code : null;
    }
}
