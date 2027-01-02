<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Http\Requests;

use App\Core\Http\ProblemValidation;
use App\Core\Settings\SettingsService;
use Illuminate\Foundation\Http\FormRequest;

/** A written reason, asked wherever something ends or changes (plan-WP-17, routes). */
final class ReasonRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['reason' => self::rule()];
    }

    /** @return list<string> */
    public static function rule(): array
    {
        return ['required', 'string', 'min:'.self::minimum(), 'max:500'];
    }

    /** Letters, for the page that asks. */
    public static function minimum(): int
    {
        return app(SettingsService::class)->int('rx.amend_reason_min_chars');
    }

    public function reason(): string
    {
        return trim($this->string('reason')->toString());
    }
}
