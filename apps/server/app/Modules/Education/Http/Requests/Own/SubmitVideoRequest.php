<?php

declare(strict_types=1);

namespace App\Modules\Education\Http\Requests\Own;

use App\Modules\Education\Http\Requests\ChangeVideoRequest;

/** { promises: { rights, people, general }, wording_version, public_allowed, version }. Which promise is missing says VideoPromises. */
final class SubmitVideoRequest extends ChangeVideoRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'promises' => ['present', 'array'],
            'wording_version' => ['required', 'string', 'max:20'],
            'public_allowed' => ['required', 'boolean'],
        ];
    }

    /** @return array<array-key, mixed> */
    public function promises(): array
    {
        return (array) $this->validated('promises');
    }
}
