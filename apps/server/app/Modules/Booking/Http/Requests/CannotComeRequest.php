<?php

declare(strict_types=1);

namespace App\Modules\Booking\Http\Requests;

use App\Core\Http\ProblemValidation;
use App\Modules\Booking\Support\DoctorOutOrder;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** "I cannot come": what is to happen, and why (plan-WP-19 decisions 12 and 14). The reason is asked of everybody. */
final class CannotComeRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'action' => ['bail', 'required', 'string', Rule::in([DoctorOutOrder::CANCEL, DoctorOutOrder::PASS, DoctorOutOrder::RESCHEDULE])],
            'slot_id' => ['bail', 'exclude_if:action,cancel', 'required', 'string', 'uuid'],
            'fee_taka' => ['bail', 'exclude_unless:action,pass', 'required', 'integer', 'min:0', 'max:10000000'],
            'reason' => ['bail', 'required', 'string', 'min:5', 'max:500'],
            'once_key' => ['bail', 'required', 'string', 'uuid'],
            'version' => ['bail', 'required', 'string', 'max:100'],
        ];
    }

    public function order(): DoctorOutOrder
    {
        [$reason, $key, $version] = [$this->string('reason')->trim()->toString(), $this->string('once_key')->lower()->toString(), $this->string('version')->toString()];
        $slotId = $this->string('slot_id')->toString();

        return match ($this->validated('action')) {
            DoctorOutOrder::PASS => DoctorOutOrder::pass($slotId, $this->integer('fee_taka'), $reason, $key, $version),
            DoctorOutOrder::RESCHEDULE => DoctorOutOrder::reschedule($slotId, $reason, $key, $version),
            default => DoctorOutOrder::cancel($reason, $key, $version),
        };
    }
}
