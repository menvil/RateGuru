<?php

namespace App\Http\Requests\Privacy;

use Illuminate\Foundation\Http\FormRequest;

/** The Cookies page's measurement switch: on or off, for this browser. */
final class MeasurementChoiceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'measuring' => ['required', 'boolean'],
        ];
    }
}
