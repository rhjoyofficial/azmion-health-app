<?php

declare(strict_types=1);

namespace App\Modules\Vault\Http\Requests;

use App\Core\Http\ProblemValidation;
use App\Modules\Vault\Actions\Reports\WithdrawLabReport;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Why a report is taken back: one of the fixed words. */
final class WithdrawReportRequest extends FormRequest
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
