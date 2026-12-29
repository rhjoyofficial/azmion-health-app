<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Requests;

use App\Core\Http\ProblemValidation;
use App\Modules\Payments\Support\PayoutAccount;
use Illuminate\Foundation\Http\FormRequest;

/** Money out of the wallet: how much, and an account for what no card can take. Whether one is needed is asked by the Action. */
final class WalletPayoutRequest extends FormRequest
{
    use ProblemValidation;

    private const int MOST_TAKA = 10_000_000;

    /** Never kept for the next page, also not when something else is wrong. */
    protected $dontFlash = ['account'];

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'taka' => ['bail', 'required', 'integer', 'min:1', 'max:'.self::MOST_TAKA],
            'account' => ['bail', 'present', 'nullable', 'array:name,bank,branch,number'],
            'account.name' => ['bail', 'required_with:account', 'string', 'min:3', 'max:100'],
            'account.bank' => ['bail', 'required_with:account', 'string', 'min:2', 'max:100'],
            'account.branch' => ['bail', 'required_with:account', 'string', 'min:2', 'max:100'],
            'account.number' => ['bail', 'required_with:account', 'string', 'regex:/^\d{8,20}$/'],
        ];
    }

    protected function prepareForValidation(): void
    {
        $account = $this->input('account');
        if (is_array($account) && is_string($account['number'] ?? null)) {
            // Somebody types it as it stands on the cheque book, in groups or in Bangla digits.
            $number = strtr($account['number'], array_combine(['০', '১', '২', '৩', '৪', '৫', '৬', '৭', '৮', '৯'], array_map(strval(...), range(0, 9))));
            $this->merge(['account' => [...$account, 'number' => (string) preg_replace('/[\s-]+/', '', $number)]]);
        }
    }

    public function taka(): int
    {
        return $this->integer('taka');
    }

    public function account(): ?PayoutAccount
    {
        $account = $this->validated('account');

        return is_array($account) ? new PayoutAccount(trim((string) $account['name']), trim((string) $account['bank']), trim((string) $account['branch']), (string) $account['number']) : null;
    }
}
