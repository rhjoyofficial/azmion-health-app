<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Requests;

use App\Core\Http\ProblemValidation;
use App\Core\Phone\BdPhone;
use App\Core\Ui\Words;
use App\Modules\Accounts\Support\Relationship;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Inviting a family adult (plan-WP-08 decision 14): a Bangladesh mobile number, confirmed after it was shown in full. */
final class InviteAdultRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return self::phoneRules() + [
            'relationship' => ['required', 'string', Rule::enum(Relationship::class)],
            'agreed' => ['sometimes', 'nullable', 'boolean'],
            ...ProfileRequest::shownPeople('dependants'),
        ];
    }

    /** @return array<string, list<mixed>> the number and its confirmation, as every invitation form asks them */
    public static function phoneRules(): array
    {
        return [
            'phone' => ['required', 'string', 'max:40', function (string $attribute, mixed $value, Closure $fail): void {
                if (! is_string($value) || BdPhone::tryParse($value) === null) {
                    $fail(Words::get('auth_errors.phone_invalid'));
                }
            }],
            'confirmed' => ['required', 'accepted'],
        ];
    }

    /** @return list<string> the grown-up dependants whose names the form showed */
    public function dependants(): array
    {
        return array_values($this->array('dependants'));
    }

    /** E.164. */
    public function phone(): string
    {
        return BdPhone::parse((string) $this->input('phone'));
    }

    public function relationship(): Relationship
    {
        return Relationship::from((string) $this->input('relationship'));
    }
}
