<?php

declare(strict_types=1);

namespace App\Modules\Education\Http\Requests\Watch;

use App\Modules\Education\Actions\Reports\ReportVideo;
use App\Modules\Education\Actions\Watch\ReadVideos;
use App\Modules\Education\Http\Requests\TextRules;
use App\Modules\Education\Http\Requests\VideoRequest;
use App\Modules\Education\Support\VideoRows;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class ReportRequest extends VideoRequest
{
    /** A video that is not shown to this person is not there, whatever the form holds. */
    public function authorize(VideoRows $rows): bool
    {
        return app(ReadVideos::class)->isShown((string) $this->route('video')) ? parent::authorize($rows) : throw new NotFoundHttpException;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['reason' => ['required', 'string', Rule::in(ReportVideo::REASONS)], 'note' => ['nullable', ...TextRules::lines(1, 500)]];
    }
}
