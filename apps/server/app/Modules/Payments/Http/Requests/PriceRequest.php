<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Requests;

use App\Core\Http\ProblemValidation;
use App\Modules\Payments\Http\Support\WishInput;
use Illuminate\Foundation\Http\FormRequest;

/** What would it cost with this code, and with my tokens? */
final class PriceRequest extends FormRequest
{
    use ProblemValidation, WishInput;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return self::wishRules();
    }
}
