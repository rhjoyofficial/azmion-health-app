<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Http\Controllers\Admin;

use App\Core\Http\ListQuery;
use App\Core\Http\PublicUrl;
use App\Core\Phone\BdPhone;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Core\Ui\Words;
use App\Models\User;
use App\Modules\Foundation\Actions\DecideStaffApproval;
use App\Modules\Foundation\Http\Requests\Admin\ApproveStaffApprovalRequest;
use App\Modules\Foundation\Models\StaffApproval;
use App\Modules\Foundation\Support\StaffApprovals;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The requests that wait for a second admin (WP-09 security review 19 Dec, departure FIX-1): the list
 * (GET /admin/staff-approvals, foundation.roles.manage) and the three ends of a request: approve and refuse (a fresh
 * step-up, by an admin who is neither the requester nor the account), cancel (the requester). The Actions check all of
 * it again. The staff detail page shows the same rows for its account (rows()).
 */
final class StaffApprovalController
{
    public function index(Request $request): Response
    {
        $viewer = StaffController::actor($request);
        $page = ListQuery::from($request)
            ->sorts('created_at')
            ->defaultSort('created_at')
            ->pages(self::open());
        /** @var list<StaffApproval> $approvals */
        $approvals = $page->data;
        $rows = self::rows($viewer, $approvals);

        return Inertia::render('admin/staff/approvals', [
            'approvals' => $page->through(fn (StaffApproval $approval): array => $rows[$approval->id])->toArray(),
        ]);
    }

    public function approve(ApproveStaffApprovalRequest $request, StaffApproval $staffApproval, DecideStaffApproval $decide): RedirectResponse
    {
        $phone = $request->validated('phone');
        $decide->approve(StaffController::actor($request), $staffApproval, is_string($phone) ? $phone : null);

        return self::back('admin_access.toast.approval_approved');
    }

    public function refuse(Request $request, StaffApproval $staffApproval, DecideStaffApproval $decide): RedirectResponse
    {
        $decide->refuse(StaffController::actor($request), $staffApproval);

        return self::back('admin_access.toast.approval_refused');
    }

    public function cancel(Request $request, StaffApproval $staffApproval, DecideStaffApproval $decide): RedirectResponse
    {
        $decide->cancel(StaffController::actor($request), $staffApproval);

        return self::back('admin_access.toast.approval_cancelled');
    }

    /**
     * The requests still open: pending and not past their time.
     *
     * @return Builder<StaffApproval>
     */
    public static function open(): Builder
    {
        return StaffApproval::query()->where('status', 'pending')
            ->where('expires_at', '>', app(Clock::class)->now()->utc()->format('Y-m-d H:i:s.uP'));
    }

    /**
     * The rows as the pages show them, for $viewer: names in two queries and the requesters' admin state in one,
     * whatever the count (no N+1).
     *
     * @param  list<StaffApproval>  $approvals
     * @return array<string, array<string, mixed>> approval id => row
     */
    public static function rows(User $viewer, array $approvals): array
    {
        $ids = [];
        foreach ($approvals as $approval) {
            $ids[] = $approval->target_user_id;
            $ids[] = $approval->requested_by;
        }
        $names = DB::table('staff_profiles')->whereIn('user_id', array_values(array_unique($ids)))->pluck('display_name', 'user_id')->all();
        $phones = [];
        foreach (User::query()->whereIn('id', array_values(array_unique($ids)))->get() as $user) {
            $phones[$user->id] = is_string($user->phone_enc) && $user->phone_enc !== '' ? BdPhone::mask($user->phone_enc) : '';
        }
        $name = fn (string $id): string => isset($names[$id]) ? (string) $names[$id] : ($phones[$id] ?? '');
        // Which requesters are still active admins, in one query for the page (WP-09 follow-up 2).
        $activeAdmins = array_flip(app(StaffApprovals::class)->activeAdminsAmong(
            array_values(array_unique(array_map(fn (StaffApproval $approval): string => $approval->requested_by, $approvals)))));

        $rows = [];
        foreach ($approvals as $approval) {
            $base = "/admin/staff-approvals/{$approval->id}";
            $mine = $approval->requested_by === $viewer->id;
            $decides = ! $mine && $approval->target_user_id !== $viewer->id;
            // A requester locked, or no longer ADM, since asking: the approval would answer 403 (StaffApprovals::
            // isActiveAdmin, LockedRequesterApprovalTest), so Approve is closed and the row says why; Refuse stays.
            $inactive = ! isset($activeAdmins[$approval->requested_by]);
            $rows[$approval->id] = [
                'approvalId' => $approval->id,
                'action' => $approval->action,
                'targetUserId' => $approval->target_user_id,
                'targetName' => $name($approval->target_user_id),
                'targetUrl' => PublicUrl::to("/admin/staff/{$approval->target_user_id}"),
                'requestedByName' => $name($approval->requested_by),
                'reason' => $approval->reason,
                'newPhoneMasked' => is_string($approval->new_phone_enc) ? BdPhone::mask($approval->new_phone_enc) : null,
                // A role grant (the owner's decision B): the whole set asked for, so the approver sees what they approve.
                'roleCodes' => $approval->role_codes,
                'isMine' => $mine,
                'createdAt' => DhakaTime::toDhaka($approval->created_at)->toIso8601String(),
                'expiresAt' => DhakaTime::toDhaka($approval->expires_at)->toIso8601String(),
                'requesterInactive' => $inactive,
                'approveUrl' => $decides && ! $inactive ? PublicUrl::to("{$base}/approve") : null,
                'refuseUrl' => $decides ? PublicUrl::to("{$base}/refuse") : null,
                'cancelUrl' => $mine ? PublicUrl::to("{$base}/cancel") : null,
            ];
        }

        return $rows;
    }

    private static function back(string $toast): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => Words::get($toast)]);

        return redirect()->back(303);
    }
}
