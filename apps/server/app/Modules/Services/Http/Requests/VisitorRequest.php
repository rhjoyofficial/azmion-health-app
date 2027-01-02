<?php

declare(strict_types=1);

namespace App\Modules\Services\Http\Requests;

use App\Core\Http\ProblemValidation;
use App\Core\Phone\BdPhone;
use App\Core\Ui\Words;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

/** Who comes to the house: a name for the patient at the door, and a phone if the partner gives one. */
final class VisitorRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'name' => ['bail', 'required', 'string', 'min:2', 'max:80'],
            'phone' => ['bail', 'nullable', 'string', 'max:20', function (string $attribute, mixed $value, Closure $fail): void {
                if (BdPhone::tryParse((string) $value) === null) {
                    $fail(Words::get('service_errors.phone_invalid'));
                }
            }],
        ];
    }

    public function visitor(): string
    {
        return $this->string('name')->trim()->toString();
    }

    public function phone(): ?string
    {
        return $this->filled('phone') ? BdPhone::parse($this->string('phone')->toString()) : null;
    }
}
