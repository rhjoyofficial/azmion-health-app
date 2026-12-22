<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use App\Core\Audit\AccessBasis;
use App\Core\Audit\AccessLogger;
use App\Core\Audit\AuditActorReader;
use App\Core\Audit\AuditContext;
use App\Core\Audit\AuditLogger;
use App\Core\Auth\Contracts\AccountDisplayName;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Models\User;
use App\Modules\Accounts\Models\Person;
use App\Modules\Foundation\Support\SecondStepLock;
use App\Modules\Foundation\Support\SecurityNotices;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

/**
 * The one place behind the look-up pages of the admin panel (plan-WP-08 decision 36, "A search is a POST, never a
 * GET"): AD-09 (patient look-up), AD-57 (consent log, decision 28) and the account history under a look-up.
 *
 * A search posts the phone and the reason in its body. The controller finds the account (or nobody) and calls open(),
 * which
 *  - writes the audit row with the reason, and one access row (basis staff_permission) for every person the result page
 *    shows: the found one and, on AD-09, the others in their families (review RW8D2);
 *  - adds to ONE daily count per staff user and Dhaka day, shared by both pages and the history; when that count passes
 *    `accounts.patient_lookup_daily_alert`, every active admin is told once for that user and day
 *    (`accounts.patient_lookup_high`: the staff name and the count, no patient data);
 *  - keeps the look-up in the staff user's own session (encrypted at rest, config session.encrypt) under a random id:
 *    the page it belongs to, the found user and person id (or none), the reason and the end time. No phone is kept, and
 *    the id says nothing.
 * The controller then redirects (303) to the GET page that carries that id, and find() gives the look-up back while it
 * lives: `sessions.step_up_minutes` from the search, and never longer than the session. An id that is unknown, past its
 * time, of the other page, of another session or of another login gives ONE answer, null: the caller leads back to the
 * empty form and says nothing more.
 *
 * The count and the "told once" mark are read from the append-only audit trail (AuditActorReader, binding note 8), so
 * no cache and no editable column stands behind the insider alarm. One look-up of a staff user runs at a time (the user
 * row lock), so two at the same moment can neither both miss the line nor both tell the admins.
 *
 * The route's `throttle:patient_lookup` is the hourly limit (decision 41); this class does not count for it.
 */
final class StaffLookups
{
    /** The session key: id => [page, staff, user_id, person_id, reason, ends_at, others, left_by]. */
    public const string SESSION = 'accounts.staff_lookups';

    /** At most this many look-ups are kept in one session (the newest); each lives a few minutes anyway. */
    public const int KEEP = 20;

    public const string SEARCHED_ACCOUNT = 'patient_lookup.searched';

    public const string SEARCHED_CONSENT_LOG = 'consent_log.searched';

    public const string READ_HISTORY = 'patient_lookup.history_read';

    /** The audit actions that make the daily count. */
    public const array COUNTED = [self::SEARCHED_ACCOUNT, self::SEARCHED_CONSENT_LOG, self::READ_HISTORY];

    /** Written on the staff user when the admins were told: at most one a user and Dhaka day. */
    public const string ALERTED = 'patient_lookup.alert_sent';

    public const string NOTICE = 'accounts.patient_lookup_high';

    private const string ID_FORMAT = '/\A[A-Za-z0-9]{40}\z/';

    public function __construct(
        private readonly Clock $clock,
        private readonly SettingsService $settings,
        private readonly AuditLogger $audit,
        private readonly AccessLogger $access,
        private readonly AuditContext $context,
        private readonly AuditActorReader $trail,
        private readonly SecondStepLock $lock,
        private readonly AccountDisplayName $names,
    ) {}

    /**
     * Records a search and keeps it: the id of the GET page that shows its result. $account is the patient account an
     * exact phone found, $person the person concerned (the account's own, or the person a consent log search named);
     * both null is "no match", which is recorded, counted and kept exactly alike. $others are the other persons the page
     * will show; $leftByMove is the move by which the account left the number that was searched.
     *
     * @param  list<string>  $others
     */
    public function open(Request $request, StaffLookupPage $page, ?User $account, ?Person $person, ?string $reason, array $others = [], ?string $leftByMove = null): string
    {
        $staff = $this->staff($request);
        $this->record($staff, $page->action(), $account ?? $person, $person === null ? $others : [$person->id, ...$others], $reason);

        $id = Str::random(40);
        $kept = $this->kept($request, $staff);
        $kept[$id] = [
            'page' => $page->value,
            'staff' => $staff->id,
            'user_id' => $account?->id,
            'person_id' => $person?->id,
            'reason' => $reason,
            'ends_at' => $this->clock->now()->addMinutes($this->settings->int('sessions.step_up_minutes'))->getTimestamp(),
            'others' => $others,
            'left_by' => $leftByMove,
        ];
        $request->session()->put(self::SESSION, array_slice($kept, -self::KEEP, null, true));

        return $id;
    }

    /** The live look-up of this id on this page in this session, or null: one answer for every other case. Writes nothing. */
    public function find(Request $request, StaffLookupPage $page, string $id): ?StaffLookup
    {
        $staff = $request->user();
        if (! $staff instanceof User || preg_match(self::ID_FORMAT, $id) !== 1) {
            return null;
        }
        $entry = $this->kept($request, $staff)[$id] ?? null;
        if ($entry === null || $entry['page'] !== $page->value) {
            return null;
        }

        return new StaffLookup($id, $page, $entry['user_id'], $entry['person_id'], $entry['reason'], CarbonImmutable::createFromTimestampUTC($entry['ends_at']),
            $entry['others'], $entry['left_by']);
    }

    /**
     * The account history opened under a live look-up (decision 36, review RW8S3 L3): the account is read again and must
     * still be a patient account (ModelNotFoundException, a 404, otherwise); the read is written with the look-up's
     * reason, logged as a staff read and counted like a search. It gives the look-up no more time.
     */
    public function history(Request $request, StaffLookup $lookup): User
    {
        if ($lookup->page !== StaffLookupPage::Accounts || $lookup->userId === null) {
            throw new LogicException('the account history needs a look-up of the accounts page that found an account');
        }
        $staff = $this->staff($request);
        $account = User::query()->where('account_kind', 'patient')->findOrFail($lookup->userId);
        $this->record($staff, self::READ_HISTORY, $account, $lookup->personId === null ? [] : [$lookup->personId], $lookup->reason);

        return $account;
    }

    /** The look-ups of a staff user since the start of the Dhaka day, searches and history reads together. */
    public function countToday(string $staffUserId): int
    {
        return $this->today($staffUserId)['count'];
    }

    /** @param  list<string>  $personIds  everybody this reading shows */
    private function record(User $staff, string $action, ?Model $found, array $personIds, ?string $reason): void
    {
        DB::transaction(function () use ($staff, $action, $found, $personIds, $reason): void {
            // One look-up of this staff user at a time, so the count below is exact and the admins are told once.
            $this->lock->lockUser($staff->id);
            // A search that found nobody stands on the staff user who made it: there is nobody else to name.
            $this->audit->audit($action, $found ?? $staff, [], ['has_match' => $found !== null], $reason);
            foreach ($found === null ? [] : array_unique($personIds) as $personId) {
                $this->access->log($personId, $found, AccessBasis::StaffPermission);
            }

            $today = $this->today($staff->id);
            if ($today['alerted'] || $today['count'] <= $this->settings->int('accounts.patient_lookup_daily_alert')) {
                return;
            }
            $this->audit->audit(self::ALERTED, $staff, [], ['lookup_count' => $today['count']]);
            $values = ['staff' => $this->names->for($staff), 'count' => $today['count']];
            foreach (SecurityNotices::activeAdmins() as $admin) {
                SecurityNotices::sendAfterCommit($admin, self::NOTICE, $values);
            }
        }, 2);
    }

    /** @return array{count: int, alerted: bool} */
    private function today(string $staffUserId): array
    {
        // since() reads rows after a moment: one microsecond before the Dhaka midnight keeps a look-up made exactly then.
        $rows = $this->trail->since($staffUserId, [...self::COUNTED, self::ALERTED], DhakaTime::dayStart($this->clock->now())->subMicrosecond());
        $alerts = count(array_filter($rows, fn (array $row): bool => $row['action'] === self::ALERTED));

        return ['count' => count($rows) - $alerts, 'alerted' => $alerts > 0];
    }

    /**
     * The look-ups this session still holds for this login: entries past their time, of another login or not in the
     * shape open() writes are dropped.
     *
     * @return array<string, array{page: string, staff: string, user_id: string|null, person_id: string|null, reason: string|null, ends_at: int, others: list<string>, left_by: string|null}>
     */
    private function kept(Request $request, User $staff): array
    {
        $all = $request->hasSession() ? $request->session()->get(self::SESSION) : null;
        $now = $this->clock->now()->getTimestamp();
        $kept = [];
        foreach (is_array($all) ? $all : [] as $id => $entry) {
            if (is_string($id) && is_array($entry)
                && is_string($entry['page'] ?? null) && ($entry['staff'] ?? null) === $staff->id
                && (($entry['user_id'] ?? null) === null || is_string($entry['user_id']))
                && (($entry['person_id'] ?? null) === null || is_string($entry['person_id']))
                && (($entry['reason'] ?? null) === null || is_string($entry['reason']))
                && is_int($entry['ends_at'] ?? null) && $entry['ends_at'] > $now) {
                $kept[$id] = [
                    'page' => $entry['page'], 'staff' => $staff->id, 'user_id' => $entry['user_id'] ?? null,
                    'person_id' => $entry['person_id'] ?? null, 'reason' => $entry['reason'] ?? null, 'ends_at' => $entry['ends_at'],
                    'others' => array_values(array_filter((array) ($entry['others'] ?? []), is_string(...))),
                    'left_by' => is_string($entry['left_by'] ?? null) ? $entry['left_by'] : null,
                ];
            }
        }

        return $kept;
    }

    /** The signed-in user who looks up, reading under a role (the access row names it); anything else is a bug upstream. */
    private function staff(Request $request): User
    {
        $staff = $request->user();
        if (! $staff instanceof User || ! $request->hasSession() || $this->context->actorRole() === null) {
            throw new LogicException('a look-up needs a signed-in staff user, a session and the role they read as');
        }

        return $staff;
    }
}
