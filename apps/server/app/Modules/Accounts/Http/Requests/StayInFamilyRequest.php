<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Requests;

use App\Core\Http\ProblemValidation;
use Illuminate\Foundation\Http\FormRequest;

/** The tick and the version of the family text with which a young person stays in the family (plan-WP-08 decision 38). */
final class StayInFamilyRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return ['ticks' => ['sometimes', 'nullable', 'array'], 'versions' => ['sometimes', 'nullable', 'array'], ShownLocale::FIELD => ShownLocale::withVersions()];
    }

    /** @return array<array-key, bool> */
    public function ticks(): array
    {
        return array_map(fn (mixed $tick): bool => filter_var($tick, FILTER_VALIDATE_BOOLEAN), $this->array('ticks'));
    }

    /** @return array<array-key, mixed> */
    public function versions(): array
    {
        return $this->array('versions');
    }
}
