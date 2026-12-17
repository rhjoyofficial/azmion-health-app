<?php

declare(strict_types=1);

namespace App\Http\Dev;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The gallery's live validation demo (plan-WP-06 decisions 16, 29): one field per group F
 * component, so POST /dev/ui-kit/validate shows real server messages in Bangla and English.
 * Field names come from attributes() through translation keys; the few messages that must say
 * how to fix a format come from the same keys the browser fields use, so the client hint and the
 * server rule read the same. Dev only: authorize() repeats the three dev-route locks.
 */
final class UiKitValidateRequest extends FormRequest
{
    /** Bangladesh mobile in E.164, as PhoneInput sends it. */
    public const string PHONE_PATTERN = '/\A\+8801[3-9]\d{8}\z/';

    public function authorize(): bool
    {
        return DevRoutes::enabled();
    }

    /** Outside a developer PC the gallery does not exist: 404, like every dev route (R10). */
    protected function failedAuthorization(): never
    {
        abort(404);
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:100'],
            'phone' => ['required', 'string', 'regex:'.self::PHONE_PATTERN],
            'amount' => ['required', 'integer', 'min:1', 'max:1000000'],
            'date_of_birth' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'appointment_time' => ['nullable', 'date_format:H:i'],
            'visit_type' => ['required', 'in:video,audio,chat'],
            'notes' => ['nullable', 'string', 'max:500'],
            'consent' => ['accepted'],
            'report' => ['nullable', 'file', 'mimes:pdf,jpg,png', 'max:10240'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        $names = ['name', 'phone', 'amount', 'date_of_birth', 'appointment_time', 'visit_type', 'notes', 'consent', 'report'];

        return array_combine($names, array_map(fn (string $field): string => __("forms.attribute.{$field}"), $names));
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'phone.regex' => __('forms.phone.invalid'),
            'amount.integer' => __('forms.money.not_whole'),
            'date_of_birth.date_format' => __('forms.date.format'),
            'date_of_birth.before_or_equal' => __('forms.date.not_future'),
            'appointment_time.date_format' => __('forms.time.invalid'),
        ];
    }
}
