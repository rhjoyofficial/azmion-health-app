<?php

declare(strict_types=1);

namespace App\Modules\Education\Http\Requests;

/** A press on a button that sends no field. The Action asks who may. */
final class VideoPress extends VideoRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [];
    }
}
