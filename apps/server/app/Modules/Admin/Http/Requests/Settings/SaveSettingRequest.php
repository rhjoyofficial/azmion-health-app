<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Requests\Settings;

/**
 * PUT /admin/settings/{key} (AD-33 confirm): as the preview, plus the reason (1 to 500 characters) and the
 * confirmation of the warnings the dialog showed (decision 8: a warning never blocks a save).
 */
final class SaveSettingRequest extends SettingValueRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'reason' => ['required', 'string', 'max:500'],
            'confirmWarnings' => ['sometimes', 'boolean'],
        ];
    }

    public function reason(): string
    {
        return trim((string) $this->validated('reason'));
    }
}
