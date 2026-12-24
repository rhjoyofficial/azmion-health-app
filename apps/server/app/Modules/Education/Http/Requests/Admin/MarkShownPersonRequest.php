<?php

declare(strict_types=1);

namespace App\Modules\Education\Http\Requests\Admin;

use App\Modules\Education\Http\Requests\VideoRequest;

final class MarkShownPersonRequest extends VideoRequest
{
    protected const ?string ABILITY = 'moderate';

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['reason' => ['required', 'string', 'min:5', 'max:500']];
    }
}
