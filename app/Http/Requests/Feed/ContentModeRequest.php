<?php

namespace App\Http\Requests\Feed;

use App\Enums\FeedContentMode;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Which posts the feed shows, as a switcher sends it: `all`, `sfw` or `nsfw`. */
final class ContentModeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return ['mode' => ['required', 'string', Rule::enum(FeedContentMode::class)]];
    }

    public function mode(): FeedContentMode
    {
        return FeedContentMode::from((string) $this->safe()->string('mode'));
    }
}
