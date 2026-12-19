<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Http\Requests\Admin;

use App\Core\Phone\BdPhone;
use App\Core\Ui\Words;
use Illuminate\Validation\Validator;

/**
 * The phone number typed twice (plan-WP-09 decisions 36 and 54): the two must be the same number, however each was
 * written (spaces, dashes, +880 or 0). A number that is not a mobile number at all is the Action's phone_invalid.
 */
trait PhoneTypedTwice
{
    /** @return list<callable(Validator): void> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $phone = $this->input('phone');
            $again = $this->input('phoneAgain');
            if (! is_string($phone) || ! is_string($again) || $validator->errors()->hasAny(['phone', 'phoneAgain'])) {
                return;
            }
            $normal = fn (string $typed): string => BdPhone::tryParse($typed) ?? (string) preg_replace('/[\s-]/', '', $typed);
            if ($normal($phone) !== $normal($again)) {
                $validator->errors()->add('phoneAgain', Words::get('admin_access.problem.phone_mismatch'));
            }
        }];
    }
}
