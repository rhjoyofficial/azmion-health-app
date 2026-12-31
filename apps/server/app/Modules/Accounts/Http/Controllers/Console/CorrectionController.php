<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Controllers\Console;

use App\Core\Audit\AccessBasis;
use App\Core\Audit\AccessLogger;
use App\Core\Http\ListQuery;
use App\Core\Http\PublicUrl;
use App\Core\Ui\Words;
use App\Models\User;
use App\Modules\Accounts\Actions\DataRights\AnswerCorrection;
use App\Modules\Accounts\Models\DataRightsRequest;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\PeopleLists;
use App\Modules\Accounts\Support\SignedPapers;
use App\Modules\Accounts\Support\SwitchedOff;
use App\Modules\Doctors\Support\ApprovedDoctor;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** "Please correct my record" for the doctor who signed it (plan-WP-19 decision 27). What the patient wrote is read here, so each row leaves a line. */
final class CorrectionController
{
    private const string LIST = '/console/corrections';

    public function index(Request $request, AccessLogger $log): Response
    {
        $doctor = self::doctor($request);
        $page = ListQuery::from($request)->defaultSort('due_at')->cursor(DataRightsRequest::query()
            ->where('type', 'correction')->where('assigned_to', $doctor->id)->where('status', 'in_progress'));
        $people = array_values(array_unique(array_map(static fn (DataRightsRequest $row): string => $row->person_id, $page->data)));
        $names = Person::query()->whereKey($people)->whereNull('erased_at')->pluck('display_name', 'id');
        $papers = SignedPapers::byDoctor($doctor->id, $people);
        $off = array_fill_keys(array_keys(SwitchedOff::requestsOf($people)), true);
        foreach ($page->data as $row) {
            $log->log($row->person_id, $row, AccessBasis::StaffPermission);
        }

        return Inertia::render('console/corrections/index', [
            'requests' => $page->through(static fn (DataRightsRequest $row): array => [
                'requestId' => $row->id,
                'patient' => (string) ($names[$row->person_id] ?? ''),
                'details' => (string) $row->details_enc,
                'askedAt' => PeopleLists::iso($row->created_at),
                'dueAt' => PeopleLists::iso($row->due_at),
                'papers' => array_map(static fn (array $paper): array => ['at' => PeopleLists::iso($paper['at']), 'url' => "/console/consults/{$paper['consultId']}/work"], $papers[$row->person_id] ?? []),
                'answerUrl' => isset($off[$row->person_id]) ? null : PublicUrl::to(self::LIST."/{$row->id}"),
            ])->toArray(),
        ]);
    }

    public function answer(Request $request, string $req, AnswerCorrection $answer): RedirectResponse
    {
        $asked = $request->validate([
            'answer' => ['bail', 'required', 'string', 'in:corrected,refused'],
            'words' => ['bail', 'required', 'string', 'min:10', 'max:1000'],
        ]);
        $answer->handle(self::doctor($request), strtolower($req), $asked['answer'] === 'corrected', trim($asked['words']));
        Inertia::flash('toast', ['type' => 'success', 'message' => Words::get('corrections.saved')]);

        return new RedirectResponse(PublicUrl::to(self::LIST), 303);
    }

    /** Approved at this moment; anybody else has no such queue. */
    private static function doctor(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User && ApprovedDoctor::idOf($user) !== null, 404);

        return $user;
    }
}
