<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Http\Requests\Schedule;

use App\Core\Http\ProblemValidation;
use App\Core\Ui\Words;
use Illuminate\Foundation\Http\FormRequest;

/** DELETE of an exception: { reason } from staff, nothing from the doctor (plan-WP-11 decision 39). */
final class RemoveExceptionRequest extends FormRequest
{
    use ProblemValidation, StaffReason;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return $this->reasonRules();
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return ['reason' => Words::get('schedule.field.reason')];
    }
}
