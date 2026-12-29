<?php

declare(strict_types=1);

use App\Core\Ids\SystemActor;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Models\NoShowRecord;
use App\Modules\Booking\Models\QueueEntry;
use App\Modules\Doctors\Models\Doctor;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/*
 * The database rules of WP-12b's two migrations (plan-WP-12 "Database first", decisions 34, 38, 41 and 42): the line of
 * "a doctor now" and what the office overrules. Each rule refuses one bad row and lets one good row through.
 */

/** Oldest first; a rollback takes them from the end. */
const WP12B_MIGRATIONS = ['2026_12_28_012030_extend_queue_entries', '2026_12_28_012040_extend_no_show_records'];

const WP12B_AT = '2027-01-10 10:00:00+00';

function wp12b_down(): void
{
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
    foreach (array_reverse(WP12B_MIGRATIONS) as $name) {
        (require database_path("migrations/{$name}.php"))->down();
    }
}

function wp12b_up(): void
{
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
    foreach (WP12B_MIGRATIONS as $name) {
        (require database_path("migrations/{$name}.php"))->up();
    }
}

/** @return array<string, mixed> an offer to this doctor */
function wp12b_offered(?string $doctorId = null): array
{
    return ['status' => 'offered', 'offered_doctor_id' => $doctorId ?? Doctor::factory()->create()->id, 'offer_expires_at' => WP12B_AT];
}

/** @return array<string, mixed> a patient of this doctor */
function wp12b_assigned(?string $doctorId = null): array
{
    return ['status' => 'assigned', 'assigned_doctor_id' => $doctorId ?? Doctor::factory()->create()->id, 'assigned_at' => WP12B_AT, 'assigned_how' => 'offer_accepted'];
}

describe('queue_entries', function (): void {
    it('knows a consult that has ended, with its time', function (): void {
        schemaRefuses(fn () => QueueEntry::factory()->create([...wp12b_assigned(), 'status' => 'done']), 'queue_entries_done_check');
        schemaAccepts(fn () => QueueEntry::factory()->create([...wp12b_assigned(), 'status' => 'done', 'ended_at' => WP12B_AT]));
    });

    it('names the doctor of an offer', function (): void {
        schemaRefuses(fn () => QueueEntry::factory()->create([...wp12b_offered(), 'offered_doctor_id' => null]), 'queue_entries_offered_doctor_check');
        schemaAccepts(fn () => QueueEntry::factory()->create(wp12b_offered()));
    });

    it('names the doctor, the time and the way of an assigned patient', function (string $column): void {
        schemaRefuses(fn () => QueueEntry::factory()->create([...wp12b_assigned(), $column => null]), 'queue_entries_assigned_check');
        schemaAccepts(fn () => QueueEntry::factory()->create(wp12b_assigned()));
    })->with(['assigned_doctor_id', 'assigned_at', 'assigned_how']);

    it('makes one offer to a doctor at a time, and a new one after it', function (): void {
        $doctor = Doctor::factory()->create()->id;
        $first = QueueEntry::factory()->create(wp12b_offered($doctor));

        schemaRefuses(fn () => QueueEntry::factory()->create(wp12b_offered($doctor)), 'queue_entries_one_offer_unique');
        DB::table('queue_entries')->where('id', $first->id)->update(['status' => 'waiting']);
        schemaAccepts(fn () => QueueEntry::factory()->create(wp12b_offered($doctor)));
    });

    it('gives a doctor one patient at a time, and the next one after that', function (): void {
        $doctor = Doctor::factory()->create()->id;
        $first = QueueEntry::factory()->create(wp12b_assigned($doctor));

        schemaRefuses(fn () => QueueEntry::factory()->create(wp12b_assigned($doctor)), 'queue_entries_one_patient_unique');
        DB::table('queue_entries')->where('id', $first->id)->update(['status' => 'done', 'ended_at' => WP12B_AT]);
        schemaAccepts(fn () => QueueEntry::factory()->create(wp12b_assigned($doctor)));
    });

    it('remembers the supervisor who sent an offer, a real login', function (): void {
        schemaRefuses(fn () => QueueEntry::factory()->create([...wp12b_offered(), 'offered_by' => (string) Str::uuid7()]), 'queue_entries_offered_by_foreign');
        schemaAccepts(fn () => QueueEntry::factory()->create([...wp12b_offered(), 'offered_by' => SystemActor::ID]));
    });

    it('has the index of the patients who were given a doctor', function (): void {
        $definition = (string) DB::table('pg_indexes')->where('schemaname', DB::raw('current_schema()'))->where('indexname', 'queue_entries_assigned_index')->value('indexdef');

        expect($definition)->toEndWith("(assigned_at) WHERE (status = 'assigned'::text)");
    });
});

describe('bookings: one patient stands in the line once', function (): void {
    it('refuses a second live instant booking of the same person', function (string $status): void {
        $first = Booking::factory()->instant()->create(['status' => $status]);
        $again = ['person_id' => $first->person_id];

        schemaRefuses(fn () => Booking::factory()->instant()->create($again), 'bookings_one_instant_unique');
        schemaRefuses(fn () => Booking::factory()->instant()->create([...$again, 'status' => 'pending_payment']), 'bookings_one_instant_unique');
        schemaAccepts(fn () => Booking::factory()->create($again));
        schemaAccepts(fn () => Booking::factory()->instant()->create());
    })->with(['pending_payment', 'in_queue', 'assigned']);

    it('lets the person come again when the first one is over', function (string $status): void {
        $first = Booking::factory()->instant()->create(['status' => $status]);

        schemaAccepts(fn () => Booking::factory()->instant()->create(['person_id' => $first->person_id]));
    })->with(['completed', 'cancelled', 'expired', 'no_show_patient', 'no_show_doctor']);
});

describe('no_show_records: overruled by a person, with a reason', function (): void {
    it('keeps who, when and why together or not at all', function (): void {
        $all = ['overridden_at' => WP12B_AT, 'overridden_by' => SystemActor::ID, 'override_reason' => 'The doctor was in the call by phone.'];

        foreach (array_keys($all) as $missing) {
            schemaRefuses(fn () => NoShowRecord::factory()->create([...$all, $missing => null]), 'no_show_records_override_check');
        }
        schemaAccepts(fn () => NoShowRecord::factory()->create($all));
        schemaAccepts(fn () => NoShowRecord::factory()->create());
        schemaRefuses(fn () => NoShowRecord::factory()->create([...$all, 'overridden_by' => (string) Str::uuid7()]), 'no_show_records_overridden_by_foreign');
    });

    it('asks for a reason of 10 to 500 characters', function (): void {
        $with = fn (string $reason): array => ['overridden_at' => WP12B_AT, 'overridden_by' => SystemActor::ID, 'override_reason' => $reason];

        foreach ([str_repeat('ক', 9), str_repeat('ক', 501)] as $bad) {
            schemaRefuses(fn () => NoShowRecord::factory()->create($with($bad)), 'no_show_records_override_reason_check');
        }
        foreach ([str_repeat('ক', 10), str_repeat('ক', 500)] as $good) {
            schemaAccepts(fn () => NoShowRecord::factory()->create($with($good)));
        }
    });

    it('has the index of the doctors who did not come', function (): void {
        $definition = (string) DB::table('pg_indexes')->where('schemaname', DB::raw('current_schema()'))->where('indexname', 'no_show_records_party_detected_at_index')->value('indexdef');

        expect($definition)->toEndWith('(party, detected_at)');
    });
});

describe('the migrations with rows in the tables', function (): void {
    function wp12b_old_columns(): array
    {
        return DB::table('queue_entries')->orderBy('id')->get(['id', 'booking_id', 'entered_at', 'status', 'offered_doctor_id', 'assigned_doctor_id', 'assigned_at', 'assigned_how'])->toArray();
    }

    it('go down and up again and change no value both schemas have', function (): void {
        foreach ([[], wp12b_offered(), wp12b_assigned(), ['status' => 'left'], ['status' => 'timed_out']] as $values) {
            QueueEntry::factory()->create($values);
        }
        $record = NoShowRecord::factory()->create();
        $rows = wp12b_old_columns();

        wp12b_down();

        expect(wp12b_old_columns())->toEqual($rows)
            ->and(Schema::hasColumns('queue_entries', ['ended_at']))->toBeFalse()
            ->and(Schema::hasColumns('no_show_records', ['overridden_at']))->toBeFalse();
        schemaRefuses(fn () => QueueEntry::factory()->create([...wp12b_assigned(), 'status' => 'done']), 'queue_entries_status_check');

        wp12b_up();

        expect(wp12b_old_columns())->toEqual($rows)
            ->and(DB::table('no_show_records')->where('id', $record->id)->exists())->toBeTrue();
        schemaRefuses(fn () => QueueEntry::factory()->create([...wp12b_offered(), 'offered_doctor_id' => null]), 'queue_entries_offered_doctor_check');
    });

    it('call an ended consult assigned on the way down, and ended again on the way up', function (): void {
        $doctor = Doctor::factory()->create()->id;
        $ids = [];
        foreach ([1, 2] as $_) {
            $booking = Booking::factory()->instant()->create(['status' => 'completed']);
            $ids[] = QueueEntry::factory()->create([...wp12b_assigned($doctor), 'booking_id' => $booking->id, 'status' => 'done', 'ended_at' => WP12B_AT])->id;
        }
        $states = fn (): array => DB::table('queue_entries')->whereIn('id', $ids)->pluck('status')->unique()->all();

        wp12b_down();
        expect($states())->toBe(['assigned']);
        wp12b_up();
        expect($states())->toBe(['done'])->and(DB::table('queue_entries')->whereIn('id', $ids)->whereNull('ended_at')->count())->toBe(0);
    });

    it('stop on rows that no rule can put right, and name them', function (Closure $spoil, string $why): void {
        wp12b_down();
        $id = $spoil();

        expect(fn () => DB::transaction(fn () => wp12b_up()))->toThrow(RuntimeException::class, $why);
        expect(fn () => DB::transaction(fn () => wp12b_up()))->toThrow(RuntimeException::class, $id);
    })->with([
        'an offer to nobody' => [fn (): string => QueueEntry::factory()->create([...wp12b_offered(), 'offered_doctor_id' => null])->id, 'an offer names no doctor'],
        'a patient of nobody' => [fn (): string => QueueEntry::factory()->create([...wp12b_assigned(), 'assigned_doctor_id' => null])->id, 'no doctor, no time or no way'],
        'a patient without a way' => [fn (): string => QueueEntry::factory()->create([...wp12b_assigned(), 'assigned_how' => null])->id, 'no doctor, no time or no way'],
        'two offers to one doctor' => [function (): string {
            $doctor = Doctor::factory()->create()->id;
            QueueEntry::factory()->create(wp12b_offered($doctor));
            QueueEntry::factory()->create(wp12b_offered($doctor));

            return $doctor;
        }, 'a doctor holds two offers or two patients'],
        'a person who stands in the line twice' => [function (): string {
            $person = Booking::factory()->instant()->create()->person_id;
            Booking::factory()->instant()->create(['person_id' => $person, 'status' => 'pending_payment']);

            return $person;
        }, 'a person has two live instant bookings'],
    ]);
});
