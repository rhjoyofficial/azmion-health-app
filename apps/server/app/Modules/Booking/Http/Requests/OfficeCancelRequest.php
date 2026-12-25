<?php

declare(strict_types=1);

namespace App\Modules\Booking\Http\Requests;

use App\Core\Http\ProblemValidation;
use App\Models\User;
use App\Modules\Booking\Support\CancelBy;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** The office cancels for a patient: what comes back, the share the page showed, and why (plan-WP-12 decision 29). */
final class OfficeCancelRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'gives' => ['bail', 'required', 'string', Rule::in(['rule', 'all'])],
            'share_bp' => ['bail', 'present', 'nullable', 'integer', 'min:0', 'max:10000'],
            'reason' => ['bail', 'required', 'string', 'min:10', 'max:500'],
            'version' => ['bail', 'required', 'string', 'max:100'],
        ];
    }

    public function by(User $staff): CancelBy
    {
        return CancelBy::office($staff, $this->validated('gives') === 'all', $this->validated('share_bp') === null ? null : $this->integer('share_bp'),
            $this->string('reason')->trim()->toString(), $this->string('version')->toString());
    }
}
