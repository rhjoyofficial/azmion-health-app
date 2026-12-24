<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Http\Requests\SignUp;

use App\Modules\Doctors\Http\Requests\Own\ApplicationProfileRequest;
use App\Modules\Doctors\Http\Requests\Own\OwnFormRequest;
use App\Modules\Doctors\Http\Support\OwnLimits;
use Illuminate\Validation\Rule;

/** POST /console/sign-up/account { name, sex, languages, bmdc_number, pin, pin_confirmation }. The rules of the PIN are PinPolicy's, in SetPin. */
final class SignUpAccountRequest extends OwnFormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'min:2', 'max:120', self::ONE_LINE],
            'sex' => ['required', Rule::in(OwnLimits::SEXES)],
            ...ApplicationProfileRequest::languageRules(),
            'bmdc_number' => ['required', 'string', 'max:40'],
            'pin' => ['required', 'string', 'max:12'],
            'pin_confirmation' => ['required', 'string', 'max:12'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return self::words('languages_wrong', 'languages', 'languages.*');
    }

    /** @return array{full_name: string, sex: string, languages: list<string>, bmdc_number: string, pin: string, pin_confirmation: string} */
    public function values(): array
    {
        return [
            'full_name' => (string) $this->text('name'),
            'sex' => (string) $this->text('sex'),
            'languages' => ApplicationProfileRequest::languagesOf($this->validated('languages')),
            'bmdc_number' => (string) $this->text('bmdc_number'),
            'pin' => (string) $this->text('pin'),
            'pin_confirmation' => (string) $this->text('pin_confirmation'),
        ];
    }
}
