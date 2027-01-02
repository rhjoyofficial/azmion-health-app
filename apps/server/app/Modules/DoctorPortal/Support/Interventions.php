<?php

declare(strict_types=1);

namespace App\Modules\DoctorPortal\Support;

use App\Core\Time\Clock;
use App\Modules\DoctorPortal\Models\BookingIntervention;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * The one door to `booking_interventions` (plan-WP-19 decisions 12 to 19): what a doctor, or the office for them, did when they could not
 * come. The booking module decides and moves; this class keeps the row. Every write belongs into the transaction of the caller, after the
 * booking was locked: the guard of the table writes the booking row too.
 */
final class Interventions
{
    /** What stands in place of the words of the reason after the deletion of the patient; the column is never empty. */
    public const string ERASED = '(erased text)';

    /** A pass that counts: done at once, or after the yes of the patient. */
    private const array DONE = [Intervention::NOT_NEEDED, Intervention::ACCEPTED];

    public function __construct(private readonly Clock $clock) {}

    public function find(string $id): ?Intervention
    {
        return self::of(BookingIntervention::query()->find($id));
    }

    /** What this tap did already: the second tap and the lost answer (`once_key`). */
    public function ofTap(string $userId, string $onceKey): ?Intervention
    {
        return self::of(BookingIntervention::query()->where('acted_by_user_id', $userId)->where('once_key', $onceKey)->first());
    }

    /** The offer of a dearer doctor that waits for the patient. The database lets a booking have one. */
    public function pendingOf(string $bookingId): ?Intervention
    {
        return self::of(BookingIntervention::query()->where('booking_id', $bookingId)->where('patient_decision', Intervention::PENDING)->first());
    }

    /**
     * @param  list<string>  $bookingIds
     * @return list<string> those with an offer that waits
     */
    public function pendingAmong(array $bookingIds): array
    {
        return $bookingIds === [] ? [] : array_values(BookingIntervention::query()->whereIn('booking_id', $bookingIds)
            ->where('patient_decision', Intervention::PENDING)->pluck('booking_id')->map(strval(...))->all());
    }

    /** The newest of a booking, for the page that tells of it. */
    public function lastOf(string $bookingId): ?Intervention
    {
        return self::of(BookingIntervention::query()->where('booking_id', $bookingId)->orderByDesc('created_at')->orderByDesc('id')->first());
    }

    /**
     * When each of these bookings was last given to another doctor. The consent of before does not count for the new one (decision 16).
     *
     * @param  list<string>  $bookingIds
     * @return array<string, CarbonImmutable> by booking id; one that was never passed is missing
     */
    public function lastPassOf(array $bookingIds): array
    {
        $at = [];
        $rows = $bookingIds === [] ? [] : BookingIntervention::query()->whereIn('booking_id', $bookingIds)->where('action', 'pass')
            ->whereIn('patient_decision', self::DONE)->orderBy('created_at')->get(['booking_id', 'created_at']);
        foreach ($rows as $row) {
            $at[$row->booking_id] = $row->created_at;
        }

        return $at;
    }

    /** How often this doctor could not come since then, whoever wrote it down. */
    public function countSince(string $doctorId, CarbonImmutable $since): int
    {
        return BookingIntervention::query()->where('doctor_id', $doctorId)->where('created_at', '>', $since)->count();
    }

    /** @return list<Intervention> the offers nobody has answered: first those whose time is over, then the one that ends next */
    public function waiting(int $limit): array
    {
        return array_values(BookingIntervention::query()->where('patient_decision', Intervention::PENDING)
            ->orderBy('decision_due_at')->orderBy('id')->limit($limit)->get()->map(fn (BookingIntervention $row): Intervention => self::seen($row))->all());
    }

    public function write(NewIntervention $new): Intervention
    {
        self::insideTransaction();
        $now = $this->clock->now();
        $isOffer = $new->decisionDueAt !== null;
        $row = BookingIntervention::query()->create([
            'id' => $new->id, 'booking_id' => $new->bookingId, 'doctor_id' => $new->doctorId, 'action' => $new->action, 'reason' => $new->reason,
            'acted_by_user_id' => $new->actedBy, 'once_key' => $new->onceKey, 'old_start' => $new->oldStart, 'new_start' => $new->newStart,
            'new_doctor_id' => $new->newDoctorId, 'new_slot_id' => $new->newSlotId, 'old_fee_taka' => $new->oldFeeTaka, 'new_fee_taka' => $new->newFeeTaka,
            'fee_difference_taka' => $new->oldFeeTaka === null || $new->newFeeTaka === null ? null : $new->newFeeTaka - $new->oldFeeTaka,
            'patient_decision' => $isOffer ? Intervention::PENDING : Intervention::NOT_NEEDED, 'decision_due_at' => $new->decisionDueAt,
            'support_task_id' => $new->supportTaskId, 'created_at' => $now, 'updated_at' => $now,
        ]);

        return self::seen($row);
    }

    /**
     * The end of an offer. The old state stands in the WHERE, so of two ends at one moment one counts.
     *
     * @param  Intervention::ACCEPTED|Intervention::DECLINED|Intervention::LAPSED  $decision
     * @return bool false: it had an end already
     */
    public function decide(string $id, string $decision): bool
    {
        self::insideTransaction();
        $now = $this->clock->now();

        return BookingIntervention::query()->whereKey($id)->where('patient_decision', Intervention::PENDING)
            ->update(['patient_decision' => $decision, 'decided_at' => $now, 'updated_at' => $now]) === 1;
    }

    /**
     * How the difference was paid. Payments decides the word and says it once, inside the transaction of the money.
     *
     * @throws LogicException it is settled already
     */
    public function settled(string $id, string $how, ?string $checkoutId, ?string $dueId, ?string $refundId): void
    {
        self::insideTransaction();
        $written = BookingIntervention::query()->whereKey($id)->whereNull('settlement')->update([
            'settlement' => $how, 'fee_difference_checkout_id' => $checkoutId, 'patient_due_id' => $dueId, 'refund_id' => $refundId, 'updated_at' => $this->clock->now(),
        ]);
        if ($written !== 1) {
            throw new LogicException("pass {$id} is settled already");
        }
    }

    /**
     * Everything that was ever done with these bookings, oldest first (the copy of a person's data).
     *
     * @param  list<string>  $bookingIds
     * @return array<string, list<Intervention>> by booking
     */
    public function allOf(array $bookingIds): array
    {
        $all = [];
        foreach ($bookingIds === [] ? [] : BookingIntervention::query()->whereIn('booking_id', $bookingIds)->orderBy('created_at')->orderBy('id')->get() as $row) {
            $all[$row->booking_id][] = self::seen($row);
        }

        return $all;
    }

    /** The words of the reason, for whoever may act for a doctor. They are in no Intervention, so no page and no log carries them by chance. */
    public function reasonOf(string $id): string
    {
        return (string) BookingIntervention::query()->whereKey($id)->sole(['reason'])->reason;
    }

    /**
     * The deletion of a person: what a doctor or the office typed about these consults goes; what happened, when and by whom stays. The guard
     * of the table lets this column change for this person only, and only while the door stands open.
     *
     * @return list<string> the rows whose words are gone
     */
    public function forgetReasons(string $personId): array
    {
        self::insideTransaction();
        DB::select("SELECT set_config('dorodi.person_erase', ?, true)", [$personId]);
        $rows = DB::select('UPDATE booking_interventions SET reason = ? WHERE reason <> ? AND booking_id IN (SELECT id FROM bookings WHERE person_id = ?) RETURNING id',
            [self::ERASED, self::ERASED, $personId]);
        DB::select("SELECT set_config('dorodi.person_erase', '', true)");

        return array_values(array_map(static fn (object $row): string => (string) data_get($row, 'id'), $rows));
    }

    private static function of(?BookingIntervention $row): ?Intervention
    {
        return $row === null ? null : self::seen($row);
    }

    private static function seen(BookingIntervention $row): Intervention
    {
        return new Intervention(
            id: $row->id, bookingId: $row->booking_id, doctorId: $row->doctor_id, actedBy: $row->acted_by_user_id, action: $row->action, decision: $row->patient_decision,
            oldStart: $row->old_start, newStart: $row->new_start, newDoctorId: $row->new_doctor_id, newSlotId: $row->new_slot_id,
            oldFeeTaka: $row->old_fee_taka, newFeeTaka: $row->new_fee_taka, differenceTaka: $row->fee_difference_taka,
            decisionDueAt: $row->decision_due_at, createdAt: $row->created_at,
        );
    }

    private static function insideTransaction(): void
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('an intervention is written inside the transaction that changes its booking');
        }
    }
}
