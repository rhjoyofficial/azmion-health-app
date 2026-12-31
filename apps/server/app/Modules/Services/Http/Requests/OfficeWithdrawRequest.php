<?php

declare(strict_types=1);

namespace App\Modules\Services\Http\Requests;

use App\Core\Http\ProblemValidation;
use App\Modules\Vault\Actions\Reports\WithdrawLabReport;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Why the office takes back a report of a lab: one of the words of the record. */
final class OfficeWithdrawRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['reason' => ['bail', 'required', 'string', Rule::in(WithdrawLabReport::REASONS)]];
    }

    /** @return value-of<WithdrawLabReport::REASONS> */
    public function reason(): string
    {
        return WithdrawLabReport::REASONS[(int) array_search($this->input('reason'), WithdrawLabReport::REASONS, true)];
    }
}
