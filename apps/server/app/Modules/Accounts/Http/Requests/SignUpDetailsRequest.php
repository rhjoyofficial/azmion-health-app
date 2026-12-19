<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Requests;

use App\Core\Http\ProblemValidation;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Sign-up details (decision 36): name 1 to 100, birth date (web: DD/MM/YYYY as typed; API: YYYY-MM-DD), sex, an
 * upazila that exists (level upazila; outside coverage is allowed, RL-15), language, the PIN twice (its rules are
 * PinPolicy's, in SetPin). The API also carries the ticks and versions.
 */
final class SignUpDetailsRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $api = $this->is('api/*');

        return [
            'name' => ['required', 'string', 'min:1', 'max:100'],
            'birth_date' => ['required', 'string', $api ? 'date_format:Y-m-d' : 'date_format:d/m/Y'],
            'sex' => ['required', 'string', 'in:female,male,other'],
            'district_id' => ['sometimes', 'nullable', 'uuid'],
            'upazila_id' => ['required', 'uuid', Rule::exists('areas', 'id')->where('level', 'upazila')],
            'language' => ['required', 'string', 'in:bn,en'],
            'pin' => ['required', 'string', 'max:12'],
            'pin_confirmation' => ['required', 'string', 'max:12'],
            'ticket' => [$api ? 'required' : 'sometimes', 'nullable', 'string', 'max:64'],
            'ticks' => [$api ? 'required' : 'prohibited', 'array:signup_required,signup_optional'],
            'ticks.*' => ['boolean'],
            'versions' => [$api ? 'required' : 'prohibited', 'array:signup_required,signup_optional'],
            'versions.*' => ['integer', 'min:1'],
        ];
    }

    /** @return array{name: string, birth_date: string, sex: string, upazila_id: string|null, language: string, pin: string, pin_confirmation: string} */
    public function details(): array
    {
        $typed = (string) $this->input('birth_date');
        $birth = $this->is('api/*') ? $typed : (\DateTimeImmutable::createFromFormat('!d/m/Y', $typed) ?: null)?->format('Y-m-d');

        return [
            'name' => trim((string) $this->input('name')),
            'birth_date' => (string) $birth,
            'sex' => (string) $this->input('sex'),
            'upazila_id' => is_string($this->input('upazila_id')) ? $this->input('upazila_id') : null,
            'language' => (string) $this->input('language'),
            'pin' => (string) $this->input('pin'),
            'pin_confirmation' => (string) $this->input('pin_confirmation'),
        ];
    }
}
