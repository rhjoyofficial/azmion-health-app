<?php

declare(strict_types=1);

namespace App\Modules\Education\Http\Controllers\Patient;

use App\Modules\Education\Actions\Reports\ReportVideo;
use App\Modules\Education\Http\Requests\Watch\ReportRequest;
use Illuminate\Http\Response;

/** POST /app/videos/{video}/reports */
final class VideoReportController
{
    public function __invoke(ReportRequest $request, string $video, ReportVideo $report): Response
    {
        $report->handle($request->actor(), $video, (string) $request->validated('reason'), $request->text('note'));

        return new Response(status: 204);
    }
}
