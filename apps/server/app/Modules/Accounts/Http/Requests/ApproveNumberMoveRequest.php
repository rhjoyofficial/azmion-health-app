<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Requests;

use App\Core\Http\ProblemValidation;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;

/**
 * POST /admin/phone-moves/{move}/approve (plan-WP-08 decision 37): the written reason, and the time of the check the page
 * showed, so an approval counts for that check only (review RW8D2, L-7).
 */
final class ApproveNumberMoveRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'max:500'],
            'checked_at' => ['required', 'string', 'max:40', 'date'],
        ];
    }

    public function checkedAt(): CarbonImmutable
    {
        return CarbonImmutable::parse((string) $this->validated('checked_at'));
    }
}
