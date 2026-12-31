<?php

declare(strict_types=1);

namespace App\Modules\Education\Http\Requests\Admin;

use App\Modules\Education\Http\Requests\VideoRequest;

final class SwitchWebsiteRequest extends VideoRequest
{
    protected const ?string ABILITY = 'readContent';

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['is_public' => ['required', 'boolean']];
    }
}
