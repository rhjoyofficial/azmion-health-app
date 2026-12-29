<?php

declare(strict_types=1);

namespace App\Modules\Vault\Http\Requests;

use App\Core\Http\ProblemValidation;
use App\Core\Ui\Words;
use App\Modules\Vault\Actions\Shares\ShareEnd;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Contracts\Validation\Validator as ValidatorContract;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator;

/**
 * The end of a share in a form, `hours` or `ends_at` and never both, and how a refused form goes back: with 303 like every other
 * refusal of these pages, and with nothing of what was sent, for the session is no place for ids of papers.
 */
trait ShareEndRules
{
    use ProblemValidation {
        failedValidation as private failedValidationAsProblem;
    }

    protected function failedValidation(ValidatorContract $validator): void
    {
        if ($this->header('X-Inertia') !== null && ! $this->is('api/*')) {
            throw new ValidationException($validator, back(303)->withErrors($validator->errors(), $this->errorBag));
        }
        $this->failedValidationAsProblem($validator);
    }

    public function end(): ShareEnd
    {
        return $this->filled('hours') ? ShareEnd::inHours($this->integer('hours')) : ShareEnd::at(CarbonImmutable::parse($this->string('ends_at')->toString()));
    }

    /** @return array<string, mixed> */
    private static function endRules(): array
    {
        return [
            'hours' => ['nullable', 'integer', 'min:1', 'max:8760'],
            'ends_at' => ['nullable', 'bail', 'string', function (string $field, mixed $value, Closure $fail): void {
                if (! self::isMoment((string) $value)) {
                    $fail(Words::get('vault_shares.choose_end'));
                }
            }],
        ];
    }

    /** @return array<string, string> */
    private static function endMessages(): array
    {
        return ['hours.*' => Words::get('vault_shares.choose_end'), 'ends_at.*' => Words::get('vault_shares.choose_end')];
    }

    /** One of the two, not both and not none. */
    private function oneEnd(): Closure
    {
        return function (Validator $validator): void {
            if ($this->filled('hours') === $this->filled('ends_at')) {
                $validator->errors()->add('ends_at', Words::get('vault_shares.choose_end'));
            }
        };
    }

    /** A real moment with its time zone (RFC 3339): without one nobody knows whether Dhaka or UTC was meant. */
    private static function isMoment(string $value): bool
    {
        return preg_match('/^(\d{4})-(\d{2})-(\d{2})T([01]\d|2[0-3]):[0-5]\d:[0-5]\d(\.\d{1,6})?(Z|[+-]([01]\d|2[0-3]):[0-5]\d)$/D', $value, $part) === 1
            && checkdate((int) $part[2], (int) $part[3], (int) $part[1]);
    }
}
