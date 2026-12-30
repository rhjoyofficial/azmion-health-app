<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Http\Controllers\Web;

use App\Core\Http\ListQuery;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Modules\Accounts\Support\PersonReads;
use App\Modules\Calls\Support\ConsultStates;
use App\Modules\DoctorPortal\Support\ReportChats;
use App\Modules\Foundation\Http\AuthPages;
use App\Modules\Prescriptions\Actions\Patient\SendReport;
use App\Modules\Prescriptions\Http\Requests\ReportRequest;
use App\Modules\Prescriptions\Http\Support\PatientPage;
use App\Modules\Prescriptions\Http\Support\ReportPage;
use App\Modules\Prescriptions\Http\Support\SignedInUser;
use App\Modules\Prescriptions\Support\ReportAccess;
use App\Modules\Vault\Support\ReportPapers;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Response;

/** A report after a consult for the patient's side (plan-WP-17 decision 39): choose papers, send, read the answer. */
final readonly class ReportController
{
    public function __construct(private ReportAccess $access, private ReportChats $chats, private PatientPage $pages, private PersonReads $reads, private ReportPapers $papers, private ConsultStates $consults) {}

    public function create(Request $request, string $consult, SettingsService $settings, Clock $clock): Response|RedirectResponse
    {
        $viewer = SignedInUser::of($request);
        [$state, $basis] = $this->access->consult($viewer, $consult);
        $chat = $this->chats->ofConsult($state->id);
        if ($chat?->answeredAt !== null) {
            return redirect()->to(self::url($chat->id));
        }
        $name = $this->pages->nameOf($state->personId);
        $this->reads->wasRead($state->personId, $basis);

        $hours = $settings->int('followup.report_answer_hours');
        $papersUntil = ReportAccess::papersUntil($state, $chat === null ? $clock->now()->addHours($hours) : $chat->dueAt);

        return AuthPages::render('patient/prescriptions/report-new', [
            'barName' => PatientPage::barName($basis, $name),
            'person' => ['name' => $name],
            'until' => $this->access->isOpen($state) ? $state->followupUntil?->toIso8601ZuluString() : null,
            // Null: the hours begin with the sending, so nobody knows the minute yet.
            'sharedUntil' => $chat === null && $state->followupUntil?->equalTo($papersUntil) !== true ? null : $papersUntil->toIso8601ZuluString(),
            'papers' => $this->papers->toChoose($viewer, $state->personId, ListQuery::from($request)->defaultLimit(20)),
            'maxPapers' => $settings->int('vault.share_max_items'),
            'noteMax' => ReportRequest::NOTE_MAX,
            'answerHours' => $hours,
            'sentUrl' => $chat === null ? null : self::url($chat->id),
            'sendUrl' => self::newUrl($state->id),
            'uploadUrl' => "/app/people/{$state->personId}/vault",
            'bookUrl' => PatientPage::bookUrl($state->personId, $state->doctorId),
        ]);
    }

    public function store(ReportRequest $request, string $consult, SendReport $send): JsonResponse
    {
        return new JsonResponse(['url' => self::url($send->handle(SignedInUser::of($request), $consult, $request->papers(), $request->note())->id)], 201);
    }

    public function show(Request $request, string $chat, ReportPage $page): Response
    {
        $viewer = SignedInUser::of($request);
        [$report, $basis] = $this->access->forSide($viewer, $chat);
        $name = $this->pages->nameOf($report->personId);
        $this->reads->wasRead($report->personId, $basis);

        return AuthPages::render('patient/prescriptions/report', [
            'barName' => PatientPage::barName($basis, $name),
            'person' => ['name' => $name],
            'report' => $page->of($report, fn (array $files): array => $this->papers->forSide($viewer, $report->personId, $files)),
            'moreUrl' => $report->answeredAt === null && $this->access->isOpen($this->consults->get($report->consultId)) ? self::newUrl($report->consultId) : null,
            'bookUrl' => PatientPage::bookUrl($report->personId, $report->doctorId),
            'listUrl' => PatientPage::listUrl($report->personId),
        ]);
    }

    private static function newUrl(string $consultId): string
    {
        return "/app/consults/{$consultId}/report";
    }

    private static function url(string $chatId): string
    {
        return "/app/reports/{$chatId}";
    }
}
