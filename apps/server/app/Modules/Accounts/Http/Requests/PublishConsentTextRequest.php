<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Requests;

use App\Core\Http\ProblemValidation;
use Illuminate\Foundation\Http\FormRequest;

/** POST /admin/consent-texts/{key}/{version}/publish (plan-WP-08 decision 25): { reason, version }: `version` is the draftVersion the page showed (ETag::sent); the version number is in the address. */
final class PublishConsentTextRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['reason' => ['required', 'string', 'max:300', 'not_regex:/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/']];
    }

    public function reason(): string
    {
        return trim((string) $this->validated('reason'));
    }
}
