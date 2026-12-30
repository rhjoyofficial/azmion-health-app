<?php

declare(strict_types=1);

namespace App\Modules\Calls\Http\Requests;

use App\Core\Time\DigitStyle;
use App\Core\Ui\Words;
use Illuminate\Foundation\Http\FormRequest;

/** The code of the SMS, Latin or Bangla digits, and the ticked terms with the version and the language that were shown. */
final class JoinByCodeRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        $code = $this->input('code');
        if (is_string($code)) {
            $this->merge(['code' => str_replace([' ', '-'], '', DigitStyle::Latin->apply($code))]);
        }
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return ['code' => ['bail', 'required', 'string', 'digits:6'], 'agreed' => ['accepted'], 'version' => ['required', 'integer'], 'locale' => ['required', 'in:bn,en']];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['code.*' => Words::get('call_errors.code_wrong'), 'agreed.*' => Words::get('call_errors.terms_missing')];
    }

    public function code(): string
    {
        return $this->string('code')->toString();
    }
}
