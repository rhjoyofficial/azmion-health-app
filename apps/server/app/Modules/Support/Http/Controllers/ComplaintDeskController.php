<?php

declare(strict_types=1);

namespace App\Modules\Support\Http\Controllers;

use App\Core\Http\PublicUrl;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Core\Ui\Words;
use App\Models\User;
use App\Modules\AI\Contracts\AidsOfCase;
use App\Modules\Booking\Support\VisitsToName;
use App\Modules\Calls\Contracts\RecordingOfComplaint;
use App\Modules\Calls\Enums\CaseKind;
use App\Modules\Foundation\Http\AuthPages;
use App\Modules\Support\Actions\Alarm\SeeAlarm;
use App\Modules\Support\Actions\Complaints\AskDoctor;
use App\Modules\Support\Actions\Complaints\DeskCase;
use App\Modules\Support\Actions\Complaints\ListComplaints;
use App\Modules\Support\Actions\Complaints\MoveComplaint;
use App\Modules\Support\Actions\Complaints\ReplyToComplaint;
use App\Modules\Support\Actions\Complaints\ShowComplaint;
use App\Modules\Support\Contracts\IncidentChoices;
use App\Modules\Support\Http\Requests\DeskAnswerRequest;
use App\Modules\Support\Http\Requests\DeskStepRequest;
use App\Modules\Support\Http\Requests\FileComplaintRequest;
use App\Modules\Support\Http\Requests\SeenRequest;
use App\Modules\Support\Support\ComplaintReaders;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use SplFileObject;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The desk of the complaints (AD-19, plan-WP-15 decisions 27 to 31), in the admin panel and, for a supervisor, who has a doctor login, in
 * the console. Which case somebody reads is asked by the Actions (ComplaintReaders), the same for both.
 */
final class ComplaintDeskController
{
    public function index(Request $request, #[CurrentUser] User $staff, ListComplaints $complaints): Response
    {
        $base = self::base($request);
        $found = $complaints->handle($staff, $request, $base);

        return AuthPages::render(self::page($request, 'list'), [
            'list' => $found['list']->toArray(),
            'urgent' => $found['urgent'],
            'fileUrl' => $request->segment(1) === 'admin' ? "{$base}/list" : null,
        ]);
    }

    public function show(Request $request, string $complaint, #[CurrentUser] User $staff, ShowComplaint $show, VisitsToName $visits, DeskCase $cases, RecordingOfComplaint $recordings, AidsOfCase $aids, IncidentChoices $choices): Response
    {
        $id = strtolower($complaint);
        $case = $show->handle($staff, $id);
        $row = $cases->find($staff, $id);
        $url = self::base($request)."/{$id}";
        $number = $request->query('visit');
        $isLooking = $case['may']['addVisit'] && is_string($number) && $number !== '';

        return AuthPages::render(self::page($request, 'one'), [
            'complaint' => $case,
            'topics' => FileComplaintRequest::TOPICS,
            // The visit is shown before it is added for good. False: there is none with this number for this person.
            'visitFound' => $isLooking ? ($visits->byNumber($number, $row->person_id) ?? false) : null,
            'askDays' => AskDoctor::DAYS,
            'incident' => ['kinds' => $choices->kinds(), 'severities' => $choices->severities(), 'wordsMin' => $choices->wordsMin()],
            'recording' => $recordings->doorFor($staff, $id, $row->consult_id, $row->booking_id),
            'aidsUrl' => $aids->linkFor($staff, CaseKind::Complaint, $id, $row->consult_id, $row->booking_id),
            'urls' => array_map(fn (string $step): string => "{$url}/{$step}", [
                'self' => '', 'take' => 'take', 'seen' => 'seen', 'note' => 'notes', 'topic' => 'topic', 'visit' => 'visit', 'reply' => 'reply', 'clinical' => 'clinical',
                'ask' => 'ask-doctor', 'resolve' => 'resolve', 'escalate' => 'escalate', 'number' => 'number',
            ]),
            'listUrl' => self::base($request),
        ]);
    }

    public function take(Request $request, string $complaint, #[CurrentUser] User $staff, MoveComplaint $move): RedirectResponse
    {
        $move->take($staff, strtolower($complaint));

        return self::back($request, $complaint, 'taken');
    }

    public function seen(SeenRequest $request, string $complaint, #[CurrentUser] User $staff, SeeAlarm $see, DeskCase $cases): RedirectResponse
    {
        $see->handle($staff, $cases->find($staff, strtolower($complaint)), $request->shown());

        return self::back($request, $complaint, 'seen');
    }

    public function note(DeskStepRequest $request, string $complaint, #[CurrentUser] User $staff, MoveComplaint $move): RedirectResponse
    {
        $move->note($staff, strtolower($complaint), $request->text('note'));

        return self::back($request, $complaint, 'noted');
    }

    public function topic(DeskStepRequest $request, string $complaint, #[CurrentUser] User $staff, MoveComplaint $move): RedirectResponse
    {
        $move->topic($staff, strtolower($complaint), $request->text('topic'), $request->id('about'));

        return self::back($request, $complaint, 'changed');
    }

    public function clinical(DeskStepRequest $request, string $complaint, #[CurrentUser] User $staff, MoveComplaint $move): RedirectResponse
    {
        $move->clinical($staff, strtolower($complaint), $request->boolean('clinical'));

        return self::back($request, $complaint, 'changed');
    }

    public function visit(DeskStepRequest $request, string $complaint, #[CurrentUser] User $staff, MoveComplaint $move): RedirectResponse
    {
        $move->addVisit($staff, strtolower($complaint), (string) $request->id('visit'));

        return self::back($request, $complaint, 'changed');
    }

    public function escalate(DeskStepRequest $request, string $complaint, #[CurrentUser] User $staff, MoveComplaint $move): RedirectResponse
    {
        $move->escalate($staff, strtolower($complaint), $request->text('note'), $request->text('kind'), $request->text('severity'));

        return self::back($request, $complaint, 'escalated');
    }

    public function ask(DeskStepRequest $request, string $complaint, #[CurrentUser] User $staff, AskDoctor $ask): RedirectResponse
    {
        $ask->handle($staff, strtolower($complaint), $request->text('question'), $request->boolean('names_visit'));

        return self::back($request, $complaint, 'asked');
    }

    public function reply(DeskAnswerRequest $request, string $complaint, #[CurrentUser] User $staff, ReplyToComplaint $reply): RedirectResponse
    {
        $reply->reply($staff, strtolower($complaint), $request->body(), $request->shown());

        return self::back($request, $complaint, 'answered');
    }

    public function resolve(DeskAnswerRequest $request, string $complaint, #[CurrentUser] User $staff, ReplyToComplaint $reply): RedirectResponse
    {
        $reply->resolve($staff, strtolower($complaint), $request->body(), $request->shown(), $request->withoutDoctor());

        return self::back($request, $complaint, 'resolved');
    }

    public function number(string $complaint, #[CurrentUser] User $staff, ShowComplaint $show): JsonResponse
    {
        return new JsonResponse(['phone' => $show->number($staff, strtolower($complaint))]);
    }

    /** The year without names, as a file for the regulator (decision 31). Every value is a code, a date or a count: no formula can be in it. */
    public function withoutNames(Request $request, #[CurrentUser] User $staff, ListComplaints $complaints, Clock $clock): StreamedResponse
    {
        $asked = $request->query('year');
        $year = is_string($asked) && preg_match('/\A20\d\d\z/', $asked) === 1 ? (int) $asked : (int) DhakaTime::toDhaka($clock->now())->format('Y');

        return response()->streamDownload(function () use ($complaints, $staff, $year): void {
            $file = new SplFileObject('php://output', 'w');
            foreach ($complaints->withoutNames($staff, $year) as $row) {
                $file->fputcsv($row, escape: '');
            }
        }, "complaints-{$year}.csv", ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'no-store, private']);
    }

    /** Whoever has just lost the case (another topic, another mark) goes to the list: its page is a 404 for them now. */
    private static function back(Request $request, string $complaint, string $toast): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => Words::get("complaints_desk.toast.{$toast}")]);
        $id = strtolower($complaint);
        $staff = $request->user();
        $reads = $staff instanceof User && resolve(ComplaintReaders::class)->readable($staff)->whereKey($id)->exists();

        return redirect()->to(PublicUrl::to(self::base($request).($reads ? "/{$id}" : '')), 303);
    }

    private static function base(Request $request): string
    {
        return $request->segment(1) === 'console' ? '/console/shift-complaints' : '/admin/complaints';
    }

    /** @param  'list'|'one'  $page */
    private static function page(Request $request, string $page): string
    {
        return $request->segment(1) === 'console' ? "console/shift-complaints/{$page}" : "admin/complaints/{$page}";
    }
}
