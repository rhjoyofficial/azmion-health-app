<?php

declare(strict_types=1);

namespace App\Modules\Services\Http\Requests;

use App\Core\Http\ProblemValidation;
use App\Modules\Services\Actions\Office\StopOrder;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Why the office stops an order: one of the fixed words. */
final class StopOrderRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['reason' => ['bail', 'required', 'string', Rule::in(StopOrder::REASONS)]];
    }

    /** @return value-of<StopOrder::REASONS> */
    public function reason(): string
    {
        return StopOrder::REASONS[(int) array_search($this->input('reason'), StopOrder::REASONS, true)];
    }
}
