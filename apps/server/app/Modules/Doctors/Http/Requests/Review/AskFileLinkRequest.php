<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Http\Requests\Review;

/** POST /admin/doctors/credential-files/{file}/link: why a decided document is opened again (R9, H3). */
final class AskFileLinkRequest extends ReviewRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'reason' => self::REASON,
        ];
    }
}
