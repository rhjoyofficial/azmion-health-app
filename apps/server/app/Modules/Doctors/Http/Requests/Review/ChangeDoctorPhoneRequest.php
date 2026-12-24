<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Http\Requests\Review;

use App\Core\Phone\BdPhone;
use App\Core\Ui\Words;
use Illuminate\Validation\Validator;

/** The number typed twice: the same number, however each was written. What is no mobile number at all the Action refuses. */
final class ChangeDoctorPhoneRequest extends ReviewRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'phone' => ['required', 'string', 'max:40'],
            'phone_confirmation' => ['required', 'string', 'max:40'],
            'reason' => self::REASON,
        ];
    }

    /** @return list<callable(Validator): void> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $phone = $this->input('phone');
            $again = $this->input('phone_confirmation');
            if (! is_string($phone) || ! is_string($again) || $validator->errors()->hasAny(['phone', 'phone_confirmation'])) {
                return;
            }
            if ((BdPhone::tryParse($phone) ?? $phone) !== (BdPhone::tryParse($again) ?? $again)) {
                $validator->errors()->add('phone_confirmation', Words::get('doctors_admin.problem.phone_mismatch'));
            }
        }];
    }
}
