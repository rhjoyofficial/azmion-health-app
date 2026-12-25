<?php

declare(strict_types=1);

namespace App\Modules\Education\Http\Requests\Own;

use App\Modules\Education\Http\Requests\TextRules;
use App\Modules\Education\Http\Requests\VideoRequest;

/** { reason }, also while suspended. Whether a person is shown is said by staff alone: such a field is not read here. */
final class WithdrawVideoRequest extends VideoRequest
{
    protected const ?string ABILITY = 'viewOwn';

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['reason' => ['required', ...TextRules::lines(5, 500)]];
    }
}
