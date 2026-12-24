<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Requests;

use App\Core\Http\ProblemValidation;
use App\Core\Phone\BdPhone;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Core\Ui\Words;
use App\Modules\Accounts\Support\TypedIdentity;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;

/**
 * The lost-number form of a guest (plan-WP-08 decision 37): web POST /app/lost-number, API POST
 * /api/v1/phone-change-requests, multipart. The birth date is DD/MM/YYYY on the web and YYYY-MM-DD on the API, as on every
 * form with one. The photo is only capped here (`uploads.max_original_mb`, before a byte of it is read); what it is, is
 * read by the re-encoder. The ticket is judged by the Action, so a missing one and a made-up one get one answer.
 */
final class NumberMoveRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(SettingsService $settings, Clock $clock): array
    {
        $format = $this->dateFormat();

        return [
            'ticket' => ['sometimes', 'nullable', 'string', 'max:64'],
            'old_phone' => ['required', 'string', 'max:32', function (string $attribute, mixed $value, Closure $fail): void {
                if (! is_string($value) || BdPhone::tryParse($value) === null) {
                    $fail(Words::get('auth_errors.phone_invalid'));
                }
            }],
            'name' => ['required', 'string', 'max:100'],
            'birth_date' => ['bail', 'required', 'string', 'date_format:'.$format, 'before_or_equal:'.DhakaTime::date($clock->now())],
            'evidence_kind' => ['required', 'string', 'in:nid_photo,birth_certificate'],
            'evidence' => ['required', 'file', 'max:'.($settings->int('uploads.max_original_mb') * 1024)],
        ];
    }

    /** The old number as E.164. */
    public function oldPhone(): string
    {
        return (string) BdPhone::tryParse((string) $this->validated('old_phone'));
    }

    public function typed(): TypedIdentity
    {
        $typed = (string) $this->validated('birth_date');
        $birth = $this->is('api/*') ? $typed : (\DateTimeImmutable::createFromFormat('!d/m/Y', $typed) ?: null)?->format('Y-m-d');

        return new TypedIdentity((string) $this->validated('name'), (string) $birth);
    }

    public function photo(): string
    {
        $file = $this->validated('evidence');

        return $file instanceof UploadedFile ? $file->getContent() : '';
    }

    private function dateFormat(): string
    {
        return $this->is('api/*') ? 'Y-m-d' : 'd/m/Y';
    }
}
