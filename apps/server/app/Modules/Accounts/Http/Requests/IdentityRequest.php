<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Requests;

use App\Core\Http\ProblemValidation;
use App\Core\Ui\Words;
use App\Modules\Accounts\Support\NidNumber;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The NID (10, 13 or 17 digits, Latin or Bangla) and the address, 0 to 300 (plan-WP-08 decision 7). An empty NID means
 * "leave it": the page shows only its last 4 digits, so an empty box is not a wish to delete it. An empty address clears it.
 */
final class IdentityRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'nid' => ['sometimes', 'nullable', 'string', 'max:40', function (string $attribute, mixed $value, Closure $fail): void {
                if (! is_string($value) || NidNumber::tryParse($value) === null) {
                    $fail(Words::get('accounts_errors.nid_digits'));
                }
            }],
            'address' => ['sometimes', 'nullable', 'string', 'max:300'],
        ];
    }

    /** @return array{nid?: string, address?: string|null} */
    public function identity(): array
    {
        $data = [];
        $nid = $this->input('nid');
        $digits = is_string($nid) ? NidNumber::tryParse($nid) : null;
        if ($digits !== null) {
            $data['nid'] = $digits;
        }
        if ($this->has('address')) {
            $address = trim((string) $this->input('address'));
            $data['address'] = $address === '' ? null : $address;
        }

        return $data;
    }
}
