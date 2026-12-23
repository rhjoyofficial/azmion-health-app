<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Requests;

use App\Core\Http\ProblemValidation;
use App\Core\Ui\UiPreferences;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** The four display choices (plan-WP-08 decision 10); each may be sent alone. A language must be switched on. */
final class PreferencesRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'locale' => ['sometimes', 'required', 'string', Rule::in(UiPreferences::for($this)->locales())],
            'digits' => ['sometimes', 'required', 'string', 'in:latin,bangla'],
            'large_text' => ['sometimes', 'required', 'boolean'],
            'low_data_mode' => ['sometimes', 'required', 'boolean'],
        ];
    }

    /** @return array{locale?: string, digits?: string, low_data_mode?: bool, large_text?: bool} */
    public function choices(): array
    {
        $choices = [];
        if ($this->has('locale')) {
            $choices['locale'] = (string) $this->input('locale');
        }
        if ($this->has('digits')) {
            $choices['digits'] = (string) $this->input('digits');
        }
        if ($this->has('low_data_mode')) {
            $choices['low_data_mode'] = $this->boolean('low_data_mode');
        }
        if ($this->has('large_text')) {
            $choices['large_text'] = $this->boolean('large_text');
        }

        return $choices;
    }
}
