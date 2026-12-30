<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Requests;

use App\Modules\Payments\Contracts\PayoutAccount;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * A payout account as a person types it: a bank account with its bank and branch, or a bKash or Nagad number.
 *
 * @phpstan-require-extends FormRequest
 */
trait AccountInput
{
    /** People write numbers with spaces and dashes, and in Bangla digits. */
    protected function prepareForValidation(): void
    {
        $number = $this->input('number');
        if (is_string($number)) {
            $this->merge(['number' => strtr(preg_replace('/[\s\-]+/u', '', $number) ?? '', array_combine(['০', '১', '২', '৩', '৪', '৫', '৬', '৭', '৮', '৯'], range('0', '9')))]);
        }
    }

    public function account(): PayoutAccount
    {
        $text = fn (string $key): string => $this->string($key)->squish()->value();

        return new PayoutAccount($text('method'), $text('holder'), $text('provider'), $this->filled('branch') ? $text('branch') : null, $text('number'));
    }

    /** @return array<string, mixed> */
    private function accountRules(): array
    {
        $isBank = $this->input('method') !== PayoutAccount::MFS;

        return [
            'method' => ['required', Rule::in([PayoutAccount::BANK, PayoutAccount::MFS])],
            'holder' => ['bail', 'required', 'string', 'max:120'],
            'provider' => $isBank ? ['bail', 'required', 'string', 'max:120'] : ['bail', 'required', Rule::in(PayoutAccount::WALLETS)],
            'branch' => $isBank ? ['bail', 'required', 'string', 'max:120'] : ['prohibited'],
            'number' => ['bail', 'required', 'string', $isBank ? 'regex:/^[0-9]{6,20}$/' : 'regex:/^01[3-9][0-9]{8}$/'],
        ];
    }
}
