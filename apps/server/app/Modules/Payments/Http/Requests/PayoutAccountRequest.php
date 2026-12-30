<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Requests;

use App\Core\Http\ProblemValidation;
use App\Modules\Payments\Contracts\PayoutAccount;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** PUT /console/earnings/account. A bank account with its bank and branch, or a bKash or Nagad number. */
final class PayoutAccountRequest extends FormRequest
{
    use ProblemValidation;

    public const array WALLETS = ['bkash', 'nagad'];

    /** People write numbers with spaces and dashes, and in Bangla digits. */
    protected function prepareForValidation(): void
    {
        $number = $this->input('number');
        if (is_string($number)) {
            $this->merge(['number' => strtr(preg_replace('/[\s\-]+/u', '', $number) ?? '', array_combine(['০', '১', '২', '৩', '৪', '৫', '৬', '৭', '৮', '৯'], range('0', '9')))]);
        }
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $isBank = $this->input('method') !== PayoutAccount::MFS;

        return [
            'method' => ['required', Rule::in([PayoutAccount::BANK, PayoutAccount::MFS])],
            'holder' => ['bail', 'required', 'string', 'max:120'],
            'provider' => $isBank ? ['bail', 'required', 'string', 'max:120'] : ['bail', 'required', Rule::in(self::WALLETS)],
            'branch' => $isBank ? ['bail', 'required', 'string', 'max:120'] : ['prohibited'],
            'number' => ['bail', 'required', 'string', $isBank ? 'regex:/^[0-9]{6,20}$/' : 'regex:/^01[3-9][0-9]{8}$/'],
        ];
    }

    public function account(): PayoutAccount
    {
        $text = fn (string $key): string => $this->string($key)->squish()->value();

        return new PayoutAccount($text('method'), $text('holder'), $text('provider'), $this->filled('branch') ? $text('branch') : null, $text('number'));
    }
}
