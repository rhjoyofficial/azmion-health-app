<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Support;

use App\Core\Audit\AccessBasis;
use App\Core\Audit\AccessLogger;
use App\Core\Audit\AuditLogger;
use App\Core\Http\ListQuery;
use App\Core\Http\Paginated;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Foundation\Models\EmergencyAccess;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

/**
 * The emergency accesses after they were opened (plan-WP-19 decision 23): which wait for their review, which are late, what was read by one,
 * and the one place that writes the review and that the patient's side was told. Who may review is asked by whoever calls: isOwn() says
 * which are the reader's own, by any login that has the same phone number.
 */
final readonly class EmergencyReviews
{
    public const string REVIEW = 'foundation.emergency_access.review';

    public const string LIST = '/admin/emergency-access';

    /** An ended window whose patient was not told in so many days is not told any more: the job stood still, or the setting said no. */
    private const int TELL_DAYS = 7;

    public function __construct(private SettingsService $settings, private AuditLogger $audit, private AccessLogger $access, private Clock $clock) {}

    /** @return Paginated<EmergencyCase> those nobody has looked at, the oldest first */
    public function waiting(ListQuery $list): Paginated
    {
        return $list->defaultSort('opened_at')->pages(EmergencyAccess::query()->whereNull('reviewed_at'))->through(EmergencyCase::of(...));
    }

    /** Before this moment an access that is not reviewed is late. */
    public function lateBefore(): CarbonImmutable
    {
        return $this->clock->now()->subDays($this->settings->int('access.emergency_review_days'));
    }

    /** How many are late that this reader may review. */
    public function lateFor(User $reader): int
    {
        return EmergencyAccess::query()->whereNull('reviewed_at')->where('opened_at', '<=', $this->lateBefore())->whereNotIn('user_id', self::loginsOf($reader))->count();
    }

    /** Is the login that opened it one of the reader's own? */
    public function isOwn(User $reader, string $openerId): bool
    {
        return in_array($openerId, self::loginsOf($reader), true);
    }

    /**
     * What was read by these accesses, counted: the record itself, prescriptions, papers.
     *
     * @param  list<EmergencyCase>  $cases
     * @return array<string, array{record: int, prescriptions: int, papers: int}>
     */
    public function seen(array $cases): array
    {
        if ($cases === []) {
            return [];
        }
        $seen = array_fill_keys(array_map(static fn (EmergencyCase $one): string => $one->id, $cases), ['record' => 0, 'prescriptions' => 0, 'papers' => 0]);
        // The log has an index by person and time, and a part for each month.
        $rows = DB::table('access_logs')->whereIn('person_id', array_values(array_unique(array_map(static fn (EmergencyCase $one): string => $one->personId, $cases))))
            ->whereBetween('occurred_at', [min(array_map(static fn (EmergencyCase $one): CarbonImmutable => $one->openedAt, $cases)), max(array_map(static fn (EmergencyCase $one): CarbonImmutable => $one->expiresAt, $cases))])
            ->whereIn('emergency_access_id', array_keys($seen))->groupBy('emergency_access_id', 'subject_type')->selectRaw('emergency_access_id, subject_type, count(*) AS times')->get();
        foreach ($rows as $row) {
            $what = match ((string) $row->subject_type) {
                'emergency_accesses' => 'record',
                'prescriptions', 'prescription_versions' => 'prescriptions',
                default => 'papers',
            };
            $one = $seen[(string) $row->emergency_access_id] ?? ['record' => 0, 'prescriptions' => 0, 'papers' => 0];
            $one[$what] += (int) $row->times;
            $seen[(string) $row->emergency_access_id] = $one;
        }

        return $seen;
    }

    /**
     * The names and reasons of these patients were shown to the reader.
     *
     * @param  list<EmergencyCase>  $cases
     */
    public function wereRead(array $cases): void
    {
        $rows = EmergencyAccess::query()->findMany(array_map(static fn (EmergencyCase $one): string => $one->id, $cases))->keyBy('id');
        $this->access->logMany(array_map(static fn (EmergencyCase $one): array => ['person' => $one->personId, 'subject' => $rows[$one->id]], $cases), AccessBasis::StaffPermission);
    }

    /** Locked until the transaction ends. */
    public function hold(string $accessId): ?EmergencyCase
    {
        self::inTransaction();
        $row = Str::isUuid($accessId) ? EmergencyAccess::query()->lockForUpdate()->find($accessId) : null;

        return $row === null ? null : EmergencyCase::of($row);
    }

    /** In the transaction that holds it. */
    public function write(User $reviewer, string $accessId, EmergencyOutcome $outcome, ?string $note, ?string $incidentNumber): void
    {
        self::inTransaction();
        $row = EmergencyAccess::query()->findOrFail($accessId);
        $row->forceFill(['reviewed_by' => $reviewer->id, 'reviewed_at' => $this->clock->now(), 'review_outcome' => $outcome->value, 'review_note_enc' => $note])->save();
        $this->audit->audit('emergency_access.reviewed', $row, after: ['review_outcome' => $outcome->value, 'incident' => $incidentNumber]);
    }

    /** @return list<string> windows that have ended and whose patient's side has not been told */
    public function toTell(int $most): array
    {
        return array_values(EmergencyAccess::query()->whereNull('patient_notified_at')->where('expires_at', '<=', $this->clock->now())->where('expires_at', '>', $this->clock->now()->subDays(self::TELL_DAYS))
            ->orderBy('expires_at')->limit($most)->pluck('id')->all());
    }

    /** Marks it as told and says what about, or null when another run was faster. In the transaction that writes the notices. */
    public function told(string $accessId): ?EmergencyCase
    {
        self::inTransaction();
        $row = EmergencyAccess::query()->whereNull('patient_notified_at')->lock('FOR UPDATE SKIP LOCKED')->find($accessId);
        $row?->forceFill(['patient_notified_at' => $this->clock->now()])->save();

        return $row === null ? null : EmergencyCase::of($row);
    }

    /** @return list<string> */
    private static function loginsOf(User $reader): array
    {
        return array_values(User::query()->whereKey($reader->id)
            ->orWhere(static fn ($same) => $same->whereNotNull('phone_hash')->whereRaw('phone_hash = (SELECT me.phone_hash FROM users me WHERE me.id = ?)', [$reader->id]))->pluck('id')->all());
    }

    private static function inTransaction(): void
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Asked in the transaction that writes.');
        }
    }
}
