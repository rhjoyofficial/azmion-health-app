<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Controllers\Admin;

use App\Core\Audit\AccessBasis;
use App\Core\Audit\AccessLogger;
use App\Core\Audit\AuditTrailReader;
use App\Core\Auth\Contracts\AccountDisplayName;
use App\Core\Http\ETag;
use App\Core\Http\ListQuery;
use App\Core\Http\PublicUrl;
use App\Core\Phone\BdPhone;
use App\Core\Time\Clock;
use App\Core\Ui\Contracts\AuditActorLabels;
use App\Core\Ui\RecordHistoryPage;
use App\Core\Ui\Words;
use App\Models\User;
use App\Modules\Accounts\Actions\DataRights\AcceptDeletion;
use App\Modules\Accounts\Actions\DataRights\MakeDataRequest;
use App\Modules\Accounts\Actions\DataRights\SendLastNoticeAgain;
use App\Modules\Accounts\Actions\DataRights\TransitionDataRequest;
use App\Modules\Accounts\Actions\DataRights\UndoDeletionAccept;
use App\Modules\Accounts\Http\Requests\Admin\AcceptDeletionRequest;
use App\Modules\Accounts\Http\Requests\Admin\OpenDataRequestRequest;
use App\Modules\Accounts\Http\Requests\Admin\UndoAcceptRequest;
use App\Modules\Accounts\Http\Requests\Admin\WorkDataRequestRequest;
use App\Modules\Accounts\Models\DataRightsRequest;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Policies\DataRightsRequestPolicy;
use App\Modules\Accounts\Support\AskerRight;
use App\Modules\Accounts\Support\DataRequests;
use App\Modules\Accounts\Support\ExportJobs;
use App\Modules\Accounts\Support\PeopleLists;
use App\Modules\Accounts\Support\StopReasons;
use App\Modules\Accounts\Support\SwitchedOff;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * AD-23, the data rights queue (plan-WP-08 decision 35): the list by due day, one request with what the patient wrote,
 * the work on it, and a request opened for a dependant removed past the restore window. Every route asks
 * `accounts.data_rights.process`; DataRightsRequestPolicy says which requests the reader reaches (404 otherwise).
 * Opening one request writes an `access_logs` row: it shows the patient's own words.
 */
final class DataRequestController
{
    private const string LIST = '/admin/data-requests';

    public function __construct(
        private readonly DataRequests $requests,
        private readonly DataRightsRequestPolicy $policy,
        private readonly Clock $clock,
    ) {}

    public function index(Request $request, AuditActorLabels $labels): Response
    {
        Gate::authorize('viewAny', DataRightsRequest::class);
        $reader = self::actor($request);
        $now = $this->clock->now();

        $page = ListQuery::from($request)
            ->filters([
                'status' => 'status',
                'type' => 'type',
                'overdue' => fn (Builder $query, string $on) => $on === '1' ? $query->whereIn('status', DataRequests::OPEN)->where('due_at', '<', $now) : $query,
                'mine' => fn (Builder $query, string $on) => $on === '1' ? $query->where('assigned_to', $reader->id) : $query,
            ])
            ->defaultSort('due_at')
            ->pages($this->policy->visible($reader));

        $people = Person::query()->whereIn('id', array_map(fn (DataRightsRequest $row): string => $row->person_id, $page->data))->pluck('display_name', 'id');
        $assigned = array_values(array_unique(array_filter(array_map(fn (DataRightsRequest $row): ?string => $row->assigned_to, $page->data))));
        $names = array_combine($assigned, $labels->labels(array_map(fn (string $id): array => ['user_id' => $id, 'role' => null], $assigned)));
        $filter = $request->query('filter');
        $filter = is_array($filter) ? $filter : [];

        return Inertia::render('admin/data-rights/index', [
            'requests' => $page->through(fn (DataRightsRequest $row): array => [
                'requestId' => $row->id,
                'personName' => (string) ($people[$row->person_id] ?? ''),
                'type' => $row->type,
                'status' => $row->status,
                'origin' => (string) $row->getAttribute('origin'),
                'assignedToName' => $row->assigned_to === null ? null : $names[$row->assigned_to],
                'createdAt' => PeopleLists::iso($row->created_at),
                // An accepted deletion waits for its own date (CR-28): the last day to come back.
                'dueAt' => PeopleLists::iso($row->erase_after !== null && $row->status === 'switched_off' ? $row->erase_after : $row->due_at),
                'overdue' => $this->overdue($row),
                'url' => PublicUrl::to(self::LIST.'/'.$row->id),
            ])->toArray(),
            'filters' => [
                'status' => is_string($filter['status'] ?? null) ? $filter['status'] : null,
                'type' => is_string($filter['type'] ?? null) ? $filter['type'] : null,
                'overdue' => ($filter['overdue'] ?? null) === '1',
                'mine' => ($filter['mine'] ?? null) === '1',
            ],
            'actions' => ['openForRemoved' => Gate::allows('create', DataRightsRequest::class) ? PublicUrl::to(self::LIST) : null],
        ]);
    }

    public function show(Request $request, string $req, AccessLogger $log, AccountDisplayName $names, ExportJobs $exports): Response
    {
        $row = $this->requests->find($req);
        Gate::authorize('view', $row);
        $reader = self::actor($request);
        $person = Person::query()->findOrFail($row->person_id);
        $requester = User::query()->findOrFail($row->requested_by);
        $assignee = $row->assigned_to === null ? null : User::query()->find($row->assigned_to);
        $phone = $requester->phone_enc;
        $job = $exports->find($row->export_job_id);
        $export = $job === null ? null : $exports->view($job, 0);
        // While the person is switched off nothing about them changes but by the undo (409 request_switched_off).
        $off = SwitchedOff::requestsOf([$row->person_id]) !== [];
        $open = ! $off && in_array($row->status, DataRequests::OPEN, true);
        $next = $off ? [] : TransitionDataRequest::next($row);
        $url = PublicUrl::to(self::LIST.'/'.$row->id);
        $log->log($row->person_id, $row, AccessBasis::StaffPermission);

        return Inertia::render('admin/data-rights/show', [
            'request' => [
                'requestId' => $row->id,
                'type' => $row->type,
                'status' => $row->status,
                'origin' => (string) $row->getAttribute('origin'),
                'requester' => ['name' => self::nameOf($requester, $names), 'phoneMasked' => is_string($phone) && $phone !== '' ? BdPhone::mask($phone) : ''],
                'person' => ['personId' => $person->id, 'name' => $person->display_name],
                'details' => $row->details_enc,
                'outcome' => $row->outcome_enc,
                'assignedToName' => $assignee === null ? null : $names->for($assignee),
                'createdAt' => PeopleLists::iso($row->created_at),
                'dueAt' => PeopleLists::iso($row->due_at),
                'overdue' => $this->overdue($row),
                'closedAt' => $row->closed_at === null ? null : PeopleLists::iso($row->closed_at),
                'switchedOff' => self::switchedOff($row),
                'export' => $export === null ? null : [
                    'status' => $export['status'],
                    'expiresAt' => $export['expiresAt'] === null ? null : PeopleLists::iso($export['expiresAt']),
                ],
            ],
            'correction' => $row->type !== 'correction' || ! $open || $person->erased_at !== null ? null : [
                'version' => ETag::forModel($person),
                'name' => $person->display_name,
                'birthDate' => $person->birth_date === null ? null : CarbonImmutable::parse($person->birth_date)->format('Y-m-d'),
                'sex' => $person->sex,
                'preferredLanguage' => $person->preferred_language,
                'bloodGroup' => $person->blood_group,
            ],
            'nextStatuses' => $next,
            'actions' => [
                'update' => $next === [] ? null : $url,
                'assignToMe' => $open && $row->assigned_to !== $reader->id ? $url : null,
                // plan-WP-19 decision 27: a request about a signed paper goes to the doctor who signed it.
                'giveToSigner' => $open && $row->type === 'correction' && Gate::allows('create', DataRightsRequest::class) ? $url : null,
                'retryExport' => $open && ExportJobs::restartable($job) && $this->requests->askerRight($row) === AskerRight::Holds ? $url : null,
                // Decision 33: the accept and its undo. There is no address that starts the end of a deletion.
                'acceptDeletion' => $open && AcceptDeletion::startsFrom($row) && Gate::allows('accept', $row) ? $url.'/accept-deletion' : null,
                'undoAccept' => $row->status === 'switched_off' && $row->getAttribute('origin') !== DataRequests::RESTORE && Gate::allows('undoAccept', $row) ? $url.'/undo-accept' : null,
                'noticeAgain' => SendLastNoticeAgain::isOpenFor($row) && Gate::allows('noticeAgain', $row) ? $url.'/notice-again' : null,
                'history' => $url.'/history',
                'back' => PublicUrl::to(self::LIST),
            ],
        ]);
    }

    public function update(WorkDataRequestRequest $request, string $req, TransitionDataRequest $work): RedirectResponse
    {
        $staff = self::actor($request);
        if ($request->has('assign')) {
            $work->assignToMe($staff, $req);
        } elseif ($request->has('doctor_of')) {
            $work->giveToSigner($staff, $req, (string) $request->input('doctor_of'));
        } elseif ($request->has('retry_export')) {
            $work->retryExport($staff, $req);
        } else {
            $work->handle($staff, $req, (string) $request->input('status'), $request->text('note'), $request->text('outcome'), $request->fields(), $request->text('version'));
        }

        return self::saved(self::LIST.'/'.strtolower($req));
    }

    /** Accept and switch off (decision 33). A refusal comes back under `acceptDeletion`, wrong characters under `typed`. */
    public function acceptDeletion(AcceptDeletionRequest $request, string $req, AcceptDeletion $accept): RedirectResponse
    {
        return self::saved(self::LIST.'/'.$accept->handle(self::actor($request), $req, $request->typed())->id);
    }

    /** Take a wrong accept back (decision 33). */
    public function undoAccept(UndoAcceptRequest $request, string $req, UndoDeletionAccept $undo): RedirectResponse
    {
        return self::saved(self::LIST.'/'.$undo->handle(self::actor($request), $req, $request->reason())->id);
    }

    /** One more try of a last notice that failed three times, where nobody can undo the accept. The same form: a reason. */
    public function noticeAgain(UndoAcceptRequest $request, string $req, SendLastNoticeAgain $send): RedirectResponse
    {
        return self::saved(self::LIST.'/'.$send->handle(self::actor($request), $req, $request->reason())->id);
    }

    public function store(OpenDataRequestRequest $request, MakeDataRequest $make): RedirectResponse
    {
        Gate::authorize('create', DataRightsRequest::class);
        [$made] = $make->forRemoved(self::actor($request), (string) $request->input('person_id'), $request->type(), (string) $request->input('reason'));

        return self::saved(self::LIST.'/'.$made->id);
    }

    public function history(Request $request, string $req, AuditTrailReader $trail): Response
    {
        $row = $this->requests->find($req);
        Gate::authorize('view', $row);

        return RecordHistoryPage::render('data_request', Person::query()->findOrFail($row->person_id)->display_name,
            $trail->forModel($row, ListQuery::from($request)), self::LIST.'/'.$row->id);
    }

    /**
     * The days of an accepted deletion, and why its end is held up: a sentence, never the word behind it.
     *
     * @return array{acceptedAt: string, eraseAfter: string, lastNoticeAt: string|null, stopped: array{at: string, reason: string}|null}|null
     */
    private static function switchedOff(DataRightsRequest $row): ?array
    {
        if ($row->status !== 'switched_off' || $row->switched_off_at === null || $row->erase_after === null) {
            return null;
        }

        return [
            'acceptedAt' => PeopleLists::iso($row->switched_off_at),
            'eraseAfter' => PeopleLists::iso($row->erase_after),
            'lastNoticeAt' => $row->last_notice_at === null ? null : PeopleLists::iso($row->last_notice_at),
            'stopped' => $row->stopped_at === null || $row->stopped_by === null ? null
                : ['at' => PeopleLists::iso($row->stopped_at), 'reason' => StopReasons::sentence(SendLastNoticeAgain::isOpenFor($row) ? 'notice_failed_restore' : $row->stopped_by, $row->person_id)],
        ];
    }

    private function overdue(DataRightsRequest $row): bool
    {
        return in_array($row->status, DataRequests::OPEN, true) && CarbonImmutable::parse($row->due_at)->lessThan($this->clock->now());
    }

    /** The own profile's name of a patient; any other account as every page names it (never a full phone). */
    private static function nameOf(User $user, AccountDisplayName $names): string
    {
        $name = trim((string) Person::query()->where('user_id', $user->id)->value('display_name'));

        return $name !== '' ? $name : $names->for($user);
    }

    private static function saved(string $path): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => Words::get('accounts.admin.toast.request_saved')]);

        return new RedirectResponse(PublicUrl::to($path), 303);
    }

    private static function actor(Request $request): User
    {
        $user = $request->user();

        return $user instanceof User ? $user : abort(401);
    }
}
