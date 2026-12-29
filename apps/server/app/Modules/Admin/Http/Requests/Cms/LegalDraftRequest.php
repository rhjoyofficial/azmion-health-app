<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Requests\Cms;

use App\Core\Http\ProblemValidation;
use Illuminate\Foundation\Http\FormRequest;

/**
 * POST /admin/cms/entries/{entry}/legal-draft (plan-WP-09 decision 43): { set: true|false, reason, version }. Who
 * may clear the flag (ADM with a fresh step-up) is checked by SetLegalDraft, and so is the row version the page showed: a
 * clear without it is answered stale_write.
 */
final class LegalDraftRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'set' => ['required', 'boolean'],
            'reason' => ['required', 'string', 'max:500', 'not_regex:/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/'],
            'version' => ['nullable', 'string', 'max:200'],
        ];
    }

    public function set(): bool
    {
        return $this->boolean('set');
    }

    public function reason(): string
    {
        return trim((string) $this->validated('reason'));
    }

    public function version(): ?string
    {
        $version = $this->validated('version');

        return is_string($version) && $version !== '' ? $version : null;
    }
}
