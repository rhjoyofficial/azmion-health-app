<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Http\Requests\Roster;

use App\Core\Http\ProblemValidation;
use Illuminate\Foundation\Http\FormRequest;

/** A write of the roster with nothing but its reason and the version: delete a draft, cancel, take a doctor off. */
final class RosterReasonRequest extends FormRequest
{
    use ProblemValidation, ReadsReason;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return self::REASON;
    }
}
