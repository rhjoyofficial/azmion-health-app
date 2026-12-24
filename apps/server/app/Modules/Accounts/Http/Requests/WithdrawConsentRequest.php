<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Requests;

use App\Core\Http\ProblemValidation;
use App\Modules\Accounts\Actions\Consent\WithdrawConsent;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** The withdrawal of a sign-up tick on the website: the key in the path is one of the two sign-up texts (decision 24). */
final class WithdrawConsentRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['key' => ['required', 'string', Rule::in(WithdrawConsent::KEYS)]];
    }

    /** @return array<string, mixed> only the key of the path is read */
    public function validationData(): array
    {
        return ['key' => $this->route('key')];
    }

    public function key(): string
    {
        return (string) $this->route('key');
    }
}
