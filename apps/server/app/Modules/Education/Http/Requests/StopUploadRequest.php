<?php

declare(strict_types=1);

namespace App\Modules\Education\Http\Requests;

/** "Cancel", with what the page believes has arrived: 0 when the person was asked nothing. */
final class StopUploadRequest extends FilmUploadRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['arrived_bytes' => ['required', 'integer', 'min:0']];
    }
}
