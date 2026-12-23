<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Models\User;
use App\Modules\Doctors\Jobs\ReconcileDoctorSlotsJob;
use App\Modules\Doctors\Support\DoctorProblem;
use App\Modules\Doctors\Support\SpecialityDoctors;
use App\Modules\Payments\Models\FeeSchedule;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use LogicException;
use stdClass;

/**
 * The one writer of a new price (plan-WP-11 decision 26), used by SetFee and by the acceptance of an offer, and the locks
 * both take. A price is never changed: the row in force gets its end and a new row begins at that instant.
 *
 * Lock order of every fee Action: the `doctors` row (for a doctor's price), then `doctor_fee_offers`, then the rows of the
 * key. Each lock is an UPDATE that changes nothing: at READ COMMITTED the next statement reads what the other writer
 * committed, at REPEATABLE READ the later writer fails and writes nothing (CLAUDE.md, lock-only guards).
 */
final class FeeRows
{
    public function __construct(private readonly Clock $clock, private readonly AuditLogger $audit) {}

    /**
     * Locks the doctor's row and gives its status and login as they are now.
     *
     * @return stdClass{id: string, user_id: string, status: string}
     *
     * @throws ModelNotFoundException<Model> no such doctor, or an erased application
     */
    public static function lockDoctor(string $doctorId): stdClass
    {
        return self::inTransaction(fn (): ?stdClass => DB::selectOne(
            'UPDATE doctors SET updated_at = updated_at WHERE id = ?::uuid AND erased_at IS NULL RETURNING id, user_id, status', [$doctorId],
        )) ?? throw new ModelNotFoundException;
    }

    /** Locks every row of the key that has not ended. */
    public function lockKey(FeeKey $key): void
    {
        self::inTransaction(fn (): int => DB::update(
            'UPDATE fee_schedules SET updated_at = updated_at WHERE '.self::KEY.' AND (valid_to IS NULL OR valid_to > ?::timestamptz)',
            [...self::bindings($key), self::text($this->clock->now())],
        ));
    }

    /** Is a price of this key still waiting for its day? Ask under the lock of the doctor or of the key. */
    public function hasWaiting(FeeKey $key): bool
    {
        return DB::table('fee_schedules')->whereRaw(self::KEY, self::bindings($key))->where('valid_from', '>', self::text($this->clock->now()))->exists();
    }

    /**
     * The new price, from the start of $startsOn in Dhaka; no day, today or a day that has passed means this instant.
     * Nothing ever starts before now. Call it inside the transaction of the Action, with the doctor's row locked.
     *
     * @param  array<string, string>  $auditMore  what the audit row names besides the price (the offer it came from)
     *
     * @throws DoctorProblem 409 `future_fee_exists`, `fee_just_changed`
     */
    public function begin(FeeKey $key, int $feeTaka, ?string $startsOn, User $actor, ?string $reason, array $auditMore = []): FeeSchedule
    {
        $this->lockKey($key);
        // Read after the lock: whoever waited for another writer starts after that writer, not before.
        $now = $this->clock->now();
        if ($this->hasWaiting($key)) {
            throw new DoctorProblem('future_fee_exists', 409, namespace: 'fees');
        }
        $start = $startsOn === null || $startsOn <= DhakaTime::date($now) ? $now : DhakaTime::dayStart($startsOn);

        $open = FeeSchedule::query()->whereRaw(self::KEY, self::bindings($key))->whereNull('valid_to')->first();
        if ($open !== null) {
            // An end at its own start is not possible: the same instant is a lost race.
            $closed = $open->valid_from >= $start ? 0
                : DB::update('UPDATE fee_schedules SET valid_to = ?::timestamptz, updated_at = ?::timestamptz WHERE id = ?::uuid AND valid_to IS NULL', [self::text($start), self::text($now), $open->id]);
            if ($closed !== 1) {
                throw new DoctorProblem('fee_just_changed', 409, namespace: 'fees');
            }
        }

        $fee = $this->insert($key, $feeTaka, $start, $now, $actor);
        $this->audit->audit('fee_schedule.set', $fee, $open === null ? [] : ['fee_taka' => $open->fee_taka], [
            'fee_taka' => $feeTaka, 'speciality_id' => $key->specialityId, 'doctor_id' => $key->doctorId, 'booking_kind' => $key->bookingKind,
            'mode' => $key->mode, 'valid_from' => self::text($start), ...$auditMore,
        ], $reason);

        // The first price is what makes free times possible; every later one only takes the place of another.
        if ($open === null && $start->equalTo($now) && $key->bookingKind === 'scheduled') {
            ReconcileDoctorSlotsJob::queueFor($key->doctorId === null ? SpecialityDoctors::ids($key->specialityId) : [$key->doctorId]);
        }

        return $fee;
    }

    private function insert(FeeKey $key, int $feeTaka, CarbonImmutable $start, CarbonImmutable $now, User $actor): FeeSchedule
    {
        try {
            $row = DB::selectOne('INSERT INTO fee_schedules (speciality_id, booking_kind, mode, doctor_id, fee_taka, valid_from, created_by, created_at, updated_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?) RETURNING id',
                [...self::bindings($key), $feeTaka, self::text($start), $actor->id, self::text($now), self::text($now)]);
        } catch (QueryException $e) {
            // Another writer made a price for the same time first. The transaction is over: whoever called writes nothing.
            throw $e->getCode() === '23P01' && str_contains($e->getMessage(), 'fee_schedules_no_overlap')
                ? new DoctorProblem('fee_just_changed', 409, namespace: 'fees') : $e;
        }

        return FeeSchedule::query()->findOrFail($row->id);
    }

    /** Microseconds are bound as text: the query builder drops them from a Carbon value (CLAUDE.md trap). */
    public static function text(CarbonImmutable $moment): string
    {
        return $moment->utc()->format('Y-m-d H:i:s.uP');
    }

    private const string KEY = 'speciality_id = ?::uuid AND booking_kind = ? AND mode = ? AND doctor_id IS NOT DISTINCT FROM ?::uuid';

    /** @return list<string|null> */
    private static function bindings(FeeKey $key): array
    {
        return [$key->specialityId, $key->bookingKind, $key->mode, $key->doctorId];
    }

    /**
     * @template T
     *
     * @param  callable(): T  $lock
     * @return T
     */
    private static function inTransaction(callable $lock): mixed
    {
        return DB::transactionLevel() > 0 ? $lock() : throw new LogicException('A fee lock is taken inside the transaction that needs it.');
    }
}
