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
use App\Modules\Accounts\Actions\DataRights\MakeDataRequest;
use App\Modules\Accounts\Actions\DataRights\TransitionDataRequest;
use App\Modules\Accounts\Http\Requests\Admin\OpenDataRequestRequest;
use App\Modules\Accounts\Http\Requests\Admin\WorkDataRequestRequest;
use App\Modules\Accounts\Models\DataRightsRequest;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Policies\DataRightsRequestPolicy;
use App\Modules\Accounts\Support\AskerRight;
use App\Modules\Accounts\Support\DataRequests;
use App\Modules\Accounts\Support\ExportJobs;
use App\Modules\Accounts\Support\PeopleLists;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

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
                'dueAt' => PeopleLists::iso($row->due_at),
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
        $open = in_array($row->status, DataRequests::OPEN, true);
        $next = TransitionDataRequest::next($row);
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
                'retryExport' => $open && ExportJobs::restartable($job) && $this->requests->askerRight($row) === AskerRight::Holds ? $url : null,
                // Group F puts the address of its run-deletion route here (decision 33).
                'runDeletion' => null,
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
        } elseif ($request->has('retry_export')) {
            $work->retryExport($staff, $req);
        } else {
            $work->handle($staff, $req, (string) $request->input('status'), $request->text('note'), $request->text('outcome'), $request->fields(), $request->text('version'));
        }

        return self::saved(self::LIST.'/'.strtolower($req));
    }

    /** Accept and switch off (decision 33). Part F1 calls AcceptDeletion here; until then 404. */
    public function acceptDeletion(): RedirectResponse
    {
        throw new NotFoundHttpException;
    }

    /** Take the accept back (decision 33). Part F1 calls UndoDeletionAccept here; until then 404. */
    public function undoAccept(): RedirectResponse
    {
        throw new NotFoundHttpException;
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
