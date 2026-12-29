<?php

declare(strict_types=1);

namespace App\Modules\Booking\Http\Requests;

use App\Core\Http\ETag;
use App\Core\Http\ProblemValidation;
use App\Models\User;
use App\Modules\Booking\Support\CancelBy;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** The cancel of the patient's side: the share the page showed (null for an unpaid booking), and where the money goes when that was asked. */
final class CancelBookingRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'share_bp' => ['bail', 'present', 'nullable', 'integer', 'min:0', 'max:10000'],
            'refund_to' => ['bail', 'sometimes', 'nullable', 'string', Rule::in(['original_method', 'wallet'])],
        ];
    }

    /**
     * The page of the steps holds no version: nothing was paid there, so nothing can be shown that is no longer true. It says so by
     * sending no share. A payment that came meanwhile is found under the lock, before the version is compared, and answers `share_changed`,
     * with the words that it was paid already.
     */
    public function knowsNoVersion(): bool
    {
        return $this->input('share_bp') === null && ETag::sent($this) === null;
    }

    /** @param  string|null  $version  read by the caller, only when the page knows none */
    public function by(User $user, ?string $version = null): CancelBy
    {
        $to = $this->input('refund_to');

        return CancelBy::side($user, $this->input('share_bp') === null ? null : $this->integer('share_bp'), is_string($to) ? $to : null, $version ?? ETag::sent($this) ?? '');
    }
}
