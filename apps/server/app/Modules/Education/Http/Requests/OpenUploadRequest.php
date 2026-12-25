<?php

declare(strict_types=1);

namespace App\Modules\Education\Http\Requests;

/** The name of the file is not asked: it can name a person or an illness, and nobody needs it. */
final class OpenUploadRequest extends FilmUploadRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'size_bytes' => ['required', 'integer', 'min:1'],
            'extension' => ['required', 'string', 'max:10'],
            // A company film only; the Action says which ones are missing.
            'promises' => ['sometimes', 'array'],
            'wording_version' => ['sometimes', 'string', 'max:20'],
        ];
    }
}
