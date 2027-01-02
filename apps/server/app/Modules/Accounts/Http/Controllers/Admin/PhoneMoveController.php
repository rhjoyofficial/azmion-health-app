<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Controllers\Admin;

use App\Core\Audit\AccessBasis;
use App\Core\Audit\AccessLogger;
use App\Core\Auth\Contracts\AccountDisplayName;
use App\Core\Files\FileStore;
use App\Core\Files\Models\StoredFile;
use App\Core\Http\ListQuery;
use App\Core\Http\PublicUrl;
use App\Core\Phone\BdPhone;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Core\Ui\Words;
use App\Models\User;
use App\Modules\Accounts\Actions\Moves\ApproveSupportNumberMove;
use App\Modules\Accounts\Actions\Moves\CheckSupportNumberMove;
use App\Modules\Accounts\Actions\Moves\RefuseSupportNumberMove;
use App\Modules\Accounts\Actions\Moves\ShowMoveNumbers;
use App\Modules\Accounts\Actions\Moves\WarnMoveOwner;
use App\Modules\Accounts\Http\Requests\ApproveNumberMoveRequest;
use App\Modules\Accounts\Http\Requests\CheckNumberMoveRequest;
use App\Modules\Accounts\Http\Requests\WrittenReasonRequest;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Models\PhoneChangeEvidence;
use App\Modules\Accounts\Models\PhoneChangeRequest;
use App\Modules\Accounts\Support\AccountsProblem;
use App\Modules\Accounts\Support\FamiliesSinceMove;
use App\Modules\Accounts\Support\MoveDeciders;
use App\Modules\Accounts\Support\MoveHistory;
use App\Modules\Accounts\Support\MoveWait;
use App\Modules\Accounts\Support\ReturnMark;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The support number moves of operations (plan-WP-08 decision 37; props: types/admin-pages.d.ts PhoneMovesPageProps and
 * PhoneMovePageProps). Every route carries `accounts.phone_move.approve` on the admin surface; the approval also a fresh
 * step-up. What a decision needs is asked in the Actions, under the locks: the buttons here only follow the state.
 *
 * Both numbers are masked on every page; numbers() answers them in full, once a press and written down (review RW8D2, H-3:
 * staff call both sides themselves, never whoever calls in). The photo is served only through its request, by a signed link of a few minutes,
 * and each view writes an access log row.
 */
final class PhoneMoveController
{
    public const string EVIDENCE_ROUTE = 'admin.phone-moves.evidence';

    private const string BASE = '/admin/phone-moves';

    public function __construct(
        private readonly AccountDisplayName $names,
        private readonly MoveHistory $history,
        private readonly FamiliesSinceMove $families,
    ) {}

    /** Pending and verified requests, the oldest first. */
    public function index(Request $request): Response
    {
        $moves = ListQuery::from($request)->defaultSort('created_at')->pages(PhoneChangeRequest::query()->with('user')
            ->where('method', 'support_check')->whereIn('status', ['pending', 'verified']));
        $people = Person::query()->whereIn('user_id', array_map(fn (PhoneChangeRequest $move): string => $move->user_id, $moves->data))
            ->pluck('display_name', 'user_id');
        $earlier = $this->history->ofAll($moves->data);

        return Inertia::render('admin/accounts/phone-moves', ['moves' => $moves->through(fn (PhoneChangeRequest $move): array => [
            'requestId' => $move->id,
            'returns' => $move->returns,
            'accountName' => $this->accountName($move, $people->get($move->user_id)),
            'oldPhoneMasked' => self::masked($move->user?->phone_enc),
            'newPhoneMasked' => self::masked($move->new_phone_enc),
            'status' => $move->status,
            'nameMatched' => $move->name_matched === true,
            'birthDateMatched' => $move->birth_date_matched === true,
            'earlier' => $earlier[$move->id],
            'otherClaims' => $move->other_claims,
            'createdAt' => self::iso($move->created_at),
            'url' => PublicUrl::to(self::BASE.'/'.$move->id),
        ])]);
    }

    public function show(Request $request, string $move, FileStore $files, Clock $clock, AccessLogger $access): Response
    {
        $viewer = self::viewer($request);
        $found = self::find($move);
        $owner = Person::query()->where('user_id', $found->user_id)->first();
        if ($owner !== null) {
            // The page tells about one person: each look is logged, as on the look-up page (decision 36).
            $access->log($owner->id, $owner, AccessBasis::StaffPermission);
        }
        $open = in_array($found->status, ['pending', 'verified'], true);
        $closesAt = $open ? MoveWait::closesAt($found) : null;
        // Past its 14 days only a refusal is left to it, whether or not the job that closes it came round.
        $alive = $closesAt !== null && $clock->now()->lessThan($closesAt);
        $isChecker = $found->checked_by === $viewer->id;
        $needsAdmin = $open && $this->history->needsAdmin($found);
        $first = ReturnMark::undoes($found);
        // The checker of the wrong move decides nothing here, and the approval of a way back lifts a lock.
        $wasFirstChecker = $first !== null && $first->checked_by === $viewer->id;
        $mayApprove = ! $isChecker && ! $wasFirstChecker && (! $needsAdmin || MoveDeciders::mayDecideAsAdmin($viewer->id)) && (! $found->returns || MoveDeciders::mayReturn($viewer->id));
        $base = self::BASE.'/'.$found->id;
        $approvableAt = $open ? MoveWait::until($found) : null;
        $waited = $alive && $approvableAt !== null && ! $clock->now()->lessThan($approvableAt);

        return Inertia::render('admin/accounts/phone-move', [
            'move' => [
                'requestId' => $found->id,
                'returns' => $found->returns,
                'firstMove' => $first === null ? null : ['viewerChecked' => $wasFirstChecker, 'changedSince' => $this->changedSince($found, $first, $access)] + $this->firstMove($first, $files),
                'accountName' => $this->accountName($found, $owner?->display_name),
                'oldPhoneMasked' => $open ? self::masked($found->user?->phone_enc) : null,
                'newPhoneMasked' => $found->new_phone_enc === null ? null : self::masked($found->new_phone_enc),
                'status' => $found->status,
                'nameMatched' => $found->name_matched === true,
                'birthDateMatched' => $found->birth_date_matched === true,
                'earlier' => $this->history->of($found),
                'tries' => $found->tries,
                'otherClaims' => $found->other_claims,
                'otherAccounts' => $found->other_accounts,
                'needsAdmin' => $needsAdmin,
                'viewerMayApprove' => $mayApprove,
                'objectedAt' => self::iso($found->objected_at),
                'createdAt' => self::iso($found->created_at),
                'ownerWarnedAt' => self::iso($found->owner_warned_at),
                'approvableAt' => self::iso($approvableAt),
                'closesAt' => self::iso($closesAt),
                'checkedByName' => $found->checker === null ? null : $this->names->for($found->checker),
                // With its microseconds: the approval sends it back, and it must name this check and no other.
                'checkedAt' => $found->checked_at === null ? null : DhakaTime::toDhaka($found->checked_at)->format('Y-m-d\TH:i:s.uP'),
                'checkNote' => $found->check_note,
                'faceMatched' => $found->face_matched,
                'oldNumberAnswer' => $found->old_number_answer,
                'approvedByName' => $found->approver === null ? null : $this->names->for($found->approver),
                'approvedAt' => self::iso($found->approved_at),
                'completedAt' => self::iso($found->completed_at),
                'evidence' => $this->evidenceOf($found, $files),
            ],
            'viewerIsChecker' => $isChecker,
            'actions' => [
                'numbers' => $alive ? PublicUrl::to($base.'/numbers') : null,
                'warn' => $alive && $found->owner_warned_at === null ? PublicUrl::to($base.'/warn') : null,
                'check' => $alive && $found->status === 'pending' && ! $wasFirstChecker ? PublicUrl::to($base.'/check') : null,
                'approve' => $found->status === 'verified' && $waited && $mayApprove ? PublicUrl::to($base.'/approve') : null,
                'refuse' => $open ? PublicUrl::to($base.'/refuse') : null,
                'back' => PublicUrl::to(self::BASE),
            ],
        ]);
    }

    /** One photo of THIS request (404 for another's), by the signed link of its page; the view is logged before a byte leaves. */
    public function evidence(Request $request, string $move, string $evidence, FileStore $files, AccessLogger $access): StreamedResponse
    {
        $found = self::find($move);
        $row = PhoneChangeEvidence::query()->where('request_id', $found->id)->findOrFail(strtolower($evidence));
        $file = StoredFile::query()->findOrFail($row->file_id);
        // The link names the evidence; FileStore asks for the file it was signed for, which is in the signed query.
        $request->route()->setParameter('file', (string) $request->query('file'));
        $personId = (string) Person::query()->where('user_id', $found->user_id)->firstOrFail()->id;

        return $files->serve($request, $file, function () use ($access, $personId, $row): bool {
            $access->log($personId, $row, AccessBasis::StaffPermission);

            return true;
        });
    }

    /**
     * Both full numbers, for the calls of a check.
     *
     * @throws AccountsProblem
     */
    public function numbers(Request $request, string $move, ShowMoveNumbers $numbers): JsonResponse
    {
        return new JsonResponse($numbers->handle(self::viewer($request), self::find($move)->id), headers: ['Cache-Control' => 'no-store, private']);
    }

    /**
     * The warning to the old number again, while none was sent.
     *
     * @throws AccountsProblem
     */
    public function warn(Request $request, string $move, WarnMoveOwner $warn): RedirectResponse
    {
        $warn->handle(self::viewer($request), self::find($move)->id);

        return self::done($move, 'accounts.phone_move.toast.warned');
    }

    /** @throws AccountsProblem */
    public function check(CheckNumberMoveRequest $request, string $move, CheckSupportNumberMove $check): RedirectResponse
    {
        $check->handle(self::viewer($request), self::find($move)->id, $request->validated('note'), (string) $request->validated('reason'),
            (string) $request->validated('old_number_answer'), $request->boolean('face_matched'));

        return self::done($move, 'accounts.phone_move.toast.checked');
    }

    /** @throws AccountsProblem */
    public function approve(ApproveNumberMoveRequest $request, string $move, ApproveSupportNumberMove $approve): RedirectResponse
    {
        $done = $approve->handle(self::viewer($request), self::find($move)->id, (string) $request->validated('reason'), $request->checkedAt());
        if ($done === 'moved') {
            return self::done($move, 'accounts.phone_move.toast.approved');
        }
        if ($done !== 'returned') {
            // What became of the owner's own deletion is said first; both texts send staff to what else has changed.
            return self::done($move, "accounts.phone_move.toast.{$done}");
        }
        $found = self::find($move);
        $since = ReturnMark::undoes($found)?->completed_at;

        return self::done($move, $since === null || $this->families->changes($found, $since) === [] ? 'accounts.phone_move.toast.returned' : 'accounts.phone_move.toast.returned_changed');
    }

    /** @throws AccountsProblem */
    public function refuse(WrittenReasonRequest $request, string $move, RefuseSupportNumberMove $refuse): RedirectResponse
    {
        $refuse->handle(self::viewer($request), self::find($move)->id, $request->reason());

        return self::done($move, 'accounts.phone_move.toast.refused');
    }

    /** A support request; a move of the other method and an unknown id are not found. */
    private static function find(string $id): PhoneChangeRequest
    {
        $found = PhoneChangeRequest::query()->findOrFail(strtolower($id));
        Gate::authorize('decide', $found);

        return $found;
    }

    /**
     * The move a way back undoes, to be read beside it.
     *
     * @return array<string, mixed> FirstMove of types/admin-pages.d.ts
     */
    private function firstMove(PhoneChangeRequest $first, FileStore $files): array
    {
        $locked = ReturnMark::lastSet($first->user_id);

        return [
            'leftAt' => self::iso($first->completed_at),
            'leftBy' => $first->method === 'support_check' ? 'support' : 'both_codes',
            'lockedAt' => $locked['at'],
            'lockedBy' => $locked['by'],
            'nameMatched' => $first->name_matched,
            'birthDateMatched' => $first->birth_date_matched,
            'checkedByName' => $first->checker === null ? null : $this->names->for($first->checker),
            'checkNote' => $first->check_note,
            'oldNumberAnswer' => $first->old_number_answer,
            'approvedByName' => $first->approver === null ? null : $this->names->for($first->approver),
            'evidence' => $this->evidenceOf($first, $files),
        ];
    }

    /**
     * What the way back does not undo in the families, for staff to ask the owner. A removed dependant is named by their record,
     * which the account can no longer open itself: each look at it is logged, as on the look-up page.
     *
     * @return list<array{what: string, familyName: string, name: string|null, at: string|null}>
     */
    private function changedSince(PhoneChangeRequest $found, PhoneChangeRequest $first, AccessLogger $access): array
    {
        $shown = [];
        foreach ($first->completed_at === null ? [] : $this->families->changes($found, $first->completed_at) as $change) {
            if ($change['personId'] !== null) {
                $access->log($change['personId'], Person::query()->findOrFail($change['personId']), AccessBasis::StaffPermission);
            }
            $shown[] = ['what' => $change['what'], 'familyName' => $change['familyName'], 'name' => $change['name'], 'at' => self::iso($change['at'])];
        }

        return $shown;
    }

    /** @return list<array{evidenceId: string, kind: string, url: string}> the photos not yet purged */
    private function evidenceOf(PhoneChangeRequest $move, FileStore $files): array
    {
        $rows = PhoneChangeEvidence::query()->where('request_id', $move->id)->orderBy('created_at')->orderBy('id')->get();
        $stored = StoredFile::query()->whereIn('id', $rows->pluck('file_id'))->whereNull('deleted_at')->get()->keyBy('id');
        $shown = [];
        foreach ($rows as $row) {
            $file = $stored->get($row->file_id);
            if ($file !== null) {
                $shown[] = ['evidenceId' => $row->id, 'kind' => $row->kind, 'url' => $files->link($file, self::EVIDENCE_ROUTE, ['move' => $move->id, 'evidence' => $row->id])];
            }
        }

        return $shown;
    }

    private function accountName(PhoneChangeRequest $move, mixed $displayName): string
    {
        $name = is_string($displayName) ? trim($displayName) : '';

        return $name !== '' || $move->user === null ? $name : $this->names->for($move->user);
    }

    private static function masked(?string $phone): string
    {
        return $phone === null || $phone === '' ? '' : BdPhone::mask($phone);
    }

    private static function iso(?CarbonImmutable $at): ?string
    {
        return $at === null ? null : DhakaTime::toDhaka($at)->toIso8601String();
    }

    private static function viewer(Request $request): User
    {
        $user = $request->user();

        return $user instanceof User ? $user : abort(401);
    }

    private static function done(string $move, string $toast): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => Words::get($toast)]);

        return new RedirectResponse(PublicUrl::to(self::BASE.'/'.strtolower($move)), 303);
    }
}
