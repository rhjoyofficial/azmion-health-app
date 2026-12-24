<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Http\Requests\Own;

use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Core\Time\DigitStyle;
use App\Modules\Doctors\Support\CredentialUpload;
use Illuminate\Http\UploadedFile;

/**
 * POST /console/application/credentials and POST /console/credentials, multipart { type, number?, issued_on?, files,
 * credential_id?, replaces_id? }. The page sends the pictures of one document one by one; `credential_id` names the document
 * the next picture belongs to. `replaces_id` is read on the second route only. What a file is, is for UploadCredential.
 */
final class CredentialRequest extends OwnFormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'type' => ['required', 'string', 'max:80'],
            'number' => ['nullable', 'string', 'max:60', 'regex:~\A[\p{L}\p{N} ./-]+\z~u'],
            'issued_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:1950-01-01', 'before_or_equal:'.DhakaTime::date(app(Clock::class)->now())],
            'credential_id' => ['nullable', 'uuid'],
            'replaces_id' => ['nullable', 'uuid'],
            'files' => ['required', 'array', 'list', 'max:10'],
            'files.*' => ['file', PhotoRequest::sizeRule()],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            ...self::words('document_type_inactive', 'type.required'),
            ...self::words('number_not_valid', 'number.regex', 'number.max'),
            ...self::words('issued_on_wrong', 'issued_on.date_format', 'issued_on.after_or_equal', 'issued_on.before_or_equal'),
            ...self::words('file_missing', 'files.required'),
            ...PhotoRequest::fileWords('files.*'),
        ];
    }

    public function upload(bool $isRenewal): CredentialUpload
    {
        /** @var mixed $files */
        $files = $this->file('files');
        $number = $this->text('number');

        return new CredentialUpload(
            type: (string) $this->text('type'),
            files: array_values(array_filter(is_array($files) ? $files : [], fn (mixed $file): bool => $file instanceof UploadedFile)),
            number: $number === null ? null : DigitStyle::Latin->apply($number),
            issuedOn: $this->text('issued_on'),
            addTo: $this->text('credential_id'),
            replacesId: $isRenewal ? $this->text('replaces_id') : null,
        );
    }
}
