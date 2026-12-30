<?php

declare(strict_types=1);

namespace App\Modules\Education\Http\Requests\Watch;

use App\Modules\Education\Actions\Reports\ReportVideo;
use App\Modules\Education\Http\Requests\TextRules;
use App\Modules\Education\Http\Requests\VideoRequest;
use Illuminate\Validation\Rule;

final class ReportRequest extends VideoRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['reason' => ['required', 'string', Rule::in(ReportVideo::REASONS)], 'note' => ['nullable', ...TextRules::lines(1, 500)]];
    }
}
