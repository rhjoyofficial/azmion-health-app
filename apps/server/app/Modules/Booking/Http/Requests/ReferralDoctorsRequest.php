<?php

declare(strict_types=1);

namespace App\Modules\Booking\Http\Requests;

use App\Core\Directory\PublicDoctorDirectory;
use App\Core\Http\ProblemValidation;
use Illuminate\Foundation\Http\FormRequest;

/** The doctor looks for a colleague by name, page by page. */
final class ReferralDoctorsRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'q' => ['bail', 'sometimes', 'nullable', 'string', 'regex:/\A\P{Cc}{2,60}\z/u'],
            'cursor' => ['bail', 'sometimes', 'nullable', 'string', 'max:'.PublicDoctorDirectory::MAX_CURSOR, 'regex:/\A[A-Za-z0-9_-]+\z/'],
        ];
    }

    public function name(): ?string
    {
        return $this->filled('q') ? trim($this->string('q')->toString()) : null;
    }

    public function cursor(): ?string
    {
        return $this->filled('cursor') ? $this->string('cursor')->toString() : null;
    }
}
