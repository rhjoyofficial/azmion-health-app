<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Requests;

use App\Core\Http\ProblemValidation;
use Illuminate\Foundation\Http\FormRequest;

/** PUT /console/earnings/account. */
final class PayoutAccountRequest extends FormRequest
{
    use AccountInput;
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return $this->accountRules();
    }
}
