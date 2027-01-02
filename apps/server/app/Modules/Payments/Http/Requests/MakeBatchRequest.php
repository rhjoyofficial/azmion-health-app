<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Requests;

use App\Core\Http\ProblemValidation;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use Illuminate\Foundation\Http\FormRequest;

/** The requests that go to the bank together, and the day of the transfer in Dhaka. */
final class MakeBatchRequest extends FormRequest
{
    use ProblemValidation;

    /** One person checks a batch line by line before it is approved. */
    public const int MOST = 200;

    /** @return array<string, mixed> */
    public function rules(Clock $clock): array
    {
        return [
            'request_ids' => ['bail', 'required', 'array', 'list', 'max:'.self::MOST],
            'request_ids.*' => ['uuid'],
            'scheduled_for' => ['bail', 'required', 'date_format:Y-m-d', 'after_or_equal:'.DhakaTime::date($clock->now())],
        ];
    }

    /** @return list<string> */
    public function ids(): array
    {
        return array_values(array_map(static fn (mixed $id): string => is_string($id) ? strtolower($id) : '', $this->array('request_ids')));
    }

    public function day(): string
    {
        return $this->string('scheduled_for')->value();
    }
}
