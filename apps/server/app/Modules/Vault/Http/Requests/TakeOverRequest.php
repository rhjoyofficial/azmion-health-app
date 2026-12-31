<?php

declare(strict_types=1);

namespace App\Modules\Vault\Http\Requests;

use App\Core\Http\ProblemValidation;
use Illuminate\Foundation\Http\FormRequest;

/** The doctor the page named as the one who has the alert, so nobody takes it from somebody they have not seen (plan-WP-18 decision 33). */
final class TakeOverRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['seen_doctor_id' => ['bail', 'required', 'uuid']];
    }

    public function seen(): string
    {
        return strtolower($this->string('seen_doctor_id')->toString());
    }
}
