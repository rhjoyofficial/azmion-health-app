<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Requests\Audit;

use App\Core\Http\ProblemValidation;
use App\Core\Ui\Words;
use App\Models\User;
use App\Modules\Admin\Support\Audit\AuditReaders;
use App\Modules\Admin\Support\Audit\AuditSearches;
use App\Modules\Admin\Support\Audit\AuditThings;
use Closure;
use DateTimeImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * A search of the audit log: a time of at most a month, always; who, the kind of action, and a thing with its id when wanted (plan-WP-24
 * decision 18). There is no field for a person.
 *
 * @phpstan-import-type AuditAsked from AuditSearches
 */
final class AuditSearchRequest extends FormRequest
{
    use ProblemValidation;

    /** Both days counted. Searching over all time stays shut. */
    public const int MOST_DAYS = 31;

    public const int SHORTEST_REASON = 10;

    /** @return array<string, mixed> */
    public function rules(AuditReaders $readers): array
    {
        $reader = $this->user();
        $isLimited = ! $reader instanceof User || $readers->isLimited($reader);

        return [
            'from' => ['bail', 'required', 'date_format:Y-m-d'],
            'to' => ['bail', 'required', 'date_format:Y-m-d', 'after_or_equal:from', function (string $attribute, mixed $value, Closure $fail): void {
                $from = $this->input('from');
                // A first day that is none has an error of its own.
                $first = is_string($from) ? DateTimeImmutable::createFromFormat('!Y-m-d', $from) : false;
                $last = DateTimeImmutable::createFromFormat('!Y-m-d', (string) $value);
                if ($first !== false && $last !== false && (int) $first->diff($last)->days >= self::MOST_DAYS) {
                    $fail(Words::get('admin_audit.too_long', ['days' => (string) self::MOST_DAYS]));
                }
            }],
            'actor' => ['bail', 'nullable', 'string', 'uuid'],
            'action' => ['bail', 'nullable', 'string', 'max:100', 'regex:/\A[a-z0-9_]+(?:\.[a-z0-9_]+){1,3}\z/'],
            'kind' => ['bail', 'nullable', 'required_with:id', 'string', Rule::in(AuditThings::kinds($isLimited))],
            'id' => ['bail', 'nullable', 'required_with:kind', 'string', 'uuid'],
            'reason' => ['bail', $isLimited ? 'required' : 'nullable', 'string', 'min:'.self::SHORTEST_REASON, 'max:500'],
        ];
    }

    /** @return AuditAsked */
    public function asked(): array
    {
        return [
            'from' => (string) $this->validated('from'), 'to' => (string) $this->validated('to'),
            'actor' => $this->given('actor'), 'action' => $this->given('action'), 'kind' => $this->given('kind'), 'id' => $this->given('id'),
        ];
    }

    public function reason(): ?string
    {
        $reason = $this->validated('reason');

        return is_string($reason) ? $reason : null;
    }

    private function given(string $field): ?string
    {
        $value = $this->validated($field);

        return is_string($value) ? strtolower($value) : null;
    }
}
