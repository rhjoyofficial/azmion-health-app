<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Requests\Settings;

use App\Core\Http\ProblemValidation;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;
use InvalidArgumentException;

/**
 * DELETE /admin/settings/{key}/overrides/{scope}/{id} (remove an override, decision 3: { expectedVersion, reason,
 * effectiveFrom? }) and POST /admin/settings/{key}/scheduled/{change}/cancel (decision 5a: { expectedVersion,
 * reason }): the page's version, a reason of 1 to 500 characters, and a Dhaka time that is not in the past.
 */
final class SettingReasonRequest extends FormRequest
{
    use ProblemValidation;

    private ?CarbonImmutable $from = null;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'expectedVersion' => ['required', 'integer', 'min:0'],
            'reason' => ['required', 'string', 'max:500'],
            'effectiveFrom' => ['nullable', 'string', 'max:19'],
        ];
    }

    /** @return list<callable(Validator): void> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $typed = $this->input('effectiveFrom');
            if (! is_string($typed) || $typed === '' || $validator->errors()->has('effectiveFrom')) {
                return;
            }
            try {
                $this->from = DhakaTime::fromDhaka($typed);
            } catch (InvalidArgumentException) {
                $validator->errors()->add('effectiveFrom', (string) __('validation.date_format', ['attribute' => 'effectiveFrom', 'format' => 'YYYY-MM-DD HH:MM']));

                return;
            }
            if ($this->from->lessThan(app(Clock::class)->now())) {
                $validator->errors()->add('effectiveFrom', (string) __('validation.after_or_equal', ['attribute' => 'effectiveFrom', 'date' => 'now']));
            }
        }];
    }

    public function reason(): string
    {
        return trim((string) $this->validated('reason'));
    }

    public function expectedVersion(): int
    {
        return (int) $this->validated('expectedVersion');
    }

    public function effectiveFrom(): ?CarbonImmutable
    {
        return $this->from;
    }
}
