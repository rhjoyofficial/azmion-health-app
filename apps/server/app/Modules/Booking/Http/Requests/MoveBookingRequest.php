<?php

declare(strict_types=1);

namespace App\Modules\Booking\Http\Requests;

use App\Core\Http\ETag;
use App\Core\Http\ProblemValidation;
use Illuminate\Foundation\Http\FormRequest;

/** The new time of a booking. The version comes with the form, or as If-Match from the app. */
final class MoveBookingRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['slot_id' => ['bail', 'required', 'string', 'uuid']];
    }

    public function slotId(): string
    {
        return strtolower($this->string('slot_id')->toString());
    }

    public function version(): string
    {
        return ETag::sent($this) ?? '';
    }
}
