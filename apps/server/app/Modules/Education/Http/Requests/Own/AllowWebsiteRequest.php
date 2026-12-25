<?php

declare(strict_types=1);

namespace App\Modules\Education\Http\Requests\Own;

use App\Modules\Education\Http\Requests\VideoRequest;

/** { allowed }, also while suspended: then only a no. */
final class AllowWebsiteRequest extends VideoRequest
{
    protected const ?string ABILITY = 'viewOwn';

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['allowed' => ['required', 'boolean']];
    }
}
