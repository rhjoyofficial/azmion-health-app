<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Http\Controllers\Console;

use App\Core\Http\ListQuery;
use App\Modules\Calls\Support\ConsultStates;
use App\Modules\Doctors\Support\ApprovedDoctor;
use App\Modules\Prescriptions\Actions\AnswerReport;
use App\Modules\Prescriptions\Http\Requests\ReportAnswerRequest;
use App\Modules\Prescriptions\Http\Support\ReportPage;
use App\Modules\Prescriptions\Http\Support\SignedInUser;
use App\Modules\Prescriptions\Reads\WaitingReports;
use App\Modules\Prescriptions\Support\Patient;
use App\Modules\Prescriptions\Support\ReportAccess;
use App\Modules\Vault\Support\ReportPapers;
use Illuminate\Http\Request;
use Illuminate\Http\Response as PlainResponse;
use Inertia\Inertia;
use Inertia\Response;

/** Reports after a consult for the doctor they were sent to (plan-WP-17 decision 39): what waits, one of them, the answer. */
final readonly class ReportController
{
    public function index(Request $request, WaitingReports $reports): Response
    {
        $doctorId = ApprovedDoctor::idOf(SignedInUser::of($request)) ?? abort(404);

        return Inertia::render('console/reports/index', ['reports' => $reports->for($doctorId, ListQuery::from($request)->defaultLimit(20))]);
    }

    public function show(Request $request, string $chat, ReportAccess $access, ReportPage $page, ReportPapers $papers, ConsultStates $consults): Response
    {
        $doctor = SignedInUser::of($request);
        $report = $access->forDoctor($doctor, $chat);
        $consults->wasRead($report->consultId);

        return Inertia::render('console/reports/show', [
            'patient' => ['name' => Patient::get($report->personId)->name],
            'report' => $page->of($report, static fn (array $files): array => $papers->forDoctor($doctor, $report->personId, $files)),
            'textMax' => ReportAnswerRequest::TEXT_MAX,
            'answerUrl' => $report->answeredAt === null ? "/console/reports/{$report->id}/answer" : null,
            'consultUrl' => "/console/consults/{$report->consultId}/prescription",
            'listUrl' => '/console/reports',
        ]);
    }

    public function answer(ReportAnswerRequest $request, string $chat, AnswerReport $answer): PlainResponse
    {
        $answer->handle(SignedInUser::of($request), $chat, $request->text(), $request->boolean('offersVisit'));

        return response()->noContent();
    }
}
