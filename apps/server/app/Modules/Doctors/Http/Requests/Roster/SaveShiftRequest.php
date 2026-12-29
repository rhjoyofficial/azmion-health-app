<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Http\Requests\Roster;

use App\Core\Http\ProblemValidation;
use App\Core\Time\DhakaTime;
use App\Modules\Doctors\Enums\ShiftKind;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** A new shift or other times. `starts_at` and `ends_at` are Dhaka wall-clock times, "2027-01-17 20:00", as a person types them. */
final class SaveShiftRequest extends FormRequest
{
    use ProblemValidation, ReadsReason;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'kind' => ['required', Rule::enum(ShiftKind::class)],
            'speciality_id' => ['nullable', 'uuid'],
            'starts_at' => ['required', 'date_format:Y-m-d H:i'],
            'ends_at' => ['required', 'date_format:Y-m-d H:i'],
            ...self::REASON,
        ];
    }

    public function kind(): ShiftKind
    {
        return ShiftKind::from((string) $this->validated('kind'));
    }

    public function specialityId(): ?string
    {
        $id = $this->validated('speciality_id');

        return is_string($id) ? strtolower($id) : null;
    }

    public function startsAt(): CarbonImmutable
    {
        return DhakaTime::fromDhaka((string) $this->validated('starts_at'));
    }

    public function endsAt(): CarbonImmutable
    {
        return DhakaTime::fromDhaka((string) $this->validated('ends_at'));
    }
}
