<?php

declare(strict_types=1);

namespace App\Modules\Calls\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** The office says whether the patient got enough, and why (plan-WP-16, "Every end" row 19). */
final class OfficeEnoughRequest extends FormRequest
{
    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return ['is_enough' => ['bail', 'required', 'boolean'], 'reason' => ['bail', 'required', 'string', 'min:10', 'max:500']];
    }

    public function reason(): string
    {
        return $this->string('reason')->trim()->toString();
    }
}
