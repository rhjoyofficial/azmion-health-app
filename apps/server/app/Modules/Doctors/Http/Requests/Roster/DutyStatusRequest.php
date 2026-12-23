<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Http\Requests\Roster;

use App\Core\Http\ProblemValidation;
use App\Modules\Doctors\Enums\DutyAvailability;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** The three words of the doctor's switch. `busy` is no word here: the system sets it. */
final class DutyStatusRequest extends FormRequest
{
    use ProblemValidation;

    private const array WORDS = ['available' => DutyAvailability::Available, 'break' => DutyAvailability::Away, 'off' => DutyAvailability::Off];

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['status' => ['required', 'string', Rule::in(array_keys(self::WORDS))]];
    }

    public function status(): DutyAvailability
    {
        return self::WORDS[(string) $this->validated('status')];
    }
}
