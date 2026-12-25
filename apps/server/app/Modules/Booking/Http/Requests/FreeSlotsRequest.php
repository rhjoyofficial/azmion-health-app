<?php

declare(strict_types=1);

namespace App\Modules\Booking\Http\Requests;

use App\Core\Http\ProblemValidation;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** GET /doctors/{id}/slots: days in Bangladesh, both ends included, at most 31; seven days when no end is named. */
final class FreeSlotsRequest extends FormRequest
{
    use ProblemValidation;

    private const int MOST_DAYS = 31;

    private const int DAYS = 7;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'from' => ['bail', 'sometimes', 'string', 'date_format:Y-m-d'],
            'to' => ['bail', 'sometimes', 'string', 'date_format:Y-m-d'],
            'mode' => ['bail', 'sometimes', 'string', Rule::in(['video', 'audio'])],
        ];
    }

    /** @return list<callable> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }
            // `to` is the start of the day after the last one.
            $days = (int) $this->from()->diffInDays($this->to());
            if ($days < 1 || $days > self::MOST_DAYS) {
                $validator->errors()->add('to', __('validation.date', ['attribute' => 'to']));
            }
        }];
    }

    public function from(): CarbonImmutable
    {
        return DhakaTime::dayStart($this->day('from') ?? DhakaTime::date(app(Clock::class)->now()));
    }

    /** The moment the last day ends. */
    public function to(): CarbonImmutable
    {
        $last = $this->day('to');

        return $last === null ? $this->from()->addDays(self::DAYS) : DhakaTime::dayEnd($last);
    }

    /** @return 'video'|'audio'|null */
    public function mode(): ?string
    {
        return match ($this->query('mode')) {
            'video' => 'video',
            'audio' => 'audio',
            default => null,
        };
    }

    private function day(string $name): ?string
    {
        $day = $this->query($name);

        return is_string($day) ? $day : null;
    }
}
