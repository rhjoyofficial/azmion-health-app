<?php

declare(strict_types=1);

namespace App\Modules\DoctorPortal\Http\Requests;

use App\Modules\DoctorPortal\Support\EmergencyPlace;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Where the doctor stands, and why. How long the reason must be is asked by OpenEmergencyAccess, which every way in passes. */
final class EmergencyAccessRequest extends FormRequest
{
    /** The route asks for the key, and the Action for the shift and the patient of it. */
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['place' => ['required', 'string', Rule::enum(EmergencyPlace::class)], 'place_id' => ['required', 'uuid'], 'reason' => ['nullable', 'string', 'max:2000']];
    }

    public function place(): EmergencyPlace
    {
        return EmergencyPlace::from((string) $this->validated('place'));
    }

    public function placeId(): string
    {
        return strtolower((string) $this->validated('place_id'));
    }
}
