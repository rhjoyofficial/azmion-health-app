<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Requests;

use App\Core\Http\ProblemValidation;
use App\Core\Phone\BdPhone;
use App\Core\Ui\Words;
use App\Models\User;
use App\Modules\Accounts\Support\ConsentLogReader;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The AD-57 search (plan-WP-08 decision 28): one exact Bangladesh mobile number OR one person id, and a written reason of
 * 10 to 300 characters, which operations must give and an admin may. In the body only. Whoever may not read the log at
 * all is refused before anything typed is judged.
 */
final class ConsentLogSearchRequest extends FormRequest
{
    use ProblemValidation;

    private bool $needsReason = true;

    public function authorize(ConsentLogReader $reader): bool
    {
        $user = $this->user();
        $this->needsReason = ! $user instanceof User || $reader->needsReason($user);

        return $user instanceof User;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'phone' => ['bail', 'required_without:person_id', 'prohibits:person_id', 'string', 'max:40', function (string $attribute, mixed $value, Closure $fail): void {
                if (! is_string($value) || BdPhone::tryParse($value) === null) {
                    $fail(Words::get('auth_errors.phone_invalid'));
                }
            }],
            'person_id' => ['bail', 'required_without:phone', 'string', 'uuid'],
            'reason' => [Rule::requiredIf($this->needsReason), 'nullable', 'string', 'min:10', 'max:300'],
        ];
    }

    /** E.164, or null when the search is by person id. */
    public function phone(): ?string
    {
        $phone = $this->validated('phone');

        return is_string($phone) ? BdPhone::parse($phone) : null;
    }

    public function personId(): string
    {
        return strtolower((string) $this->validated('person_id'));
    }

    public function reason(): ?string
    {
        $reason = trim((string) $this->validated('reason'));

        return $reason === '' ? null : $reason;
    }
}
