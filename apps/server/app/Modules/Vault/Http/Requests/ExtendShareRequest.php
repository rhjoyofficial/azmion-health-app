<?php

declare(strict_types=1);

namespace App\Modules\Vault\Http\Requests;

use Closure;
use Illuminate\Foundation\Http\FormRequest;

/** A later end of a share: { hours } or { ends_at } (plan-WP-18 decision 41). */
final class ExtendShareRequest extends FormRequest
{
    use ShareEndRules;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return self::endRules();
    }

    /** @return list<Closure> */
    public function after(): array
    {
        return [$this->oneEnd()];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return self::endMessages();
    }
}
