<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Accounts\Models\Person;
use App\Modules\Booking\Models\Booking;
use App\Modules\DoctorPortal\Models\BookingIntervention;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\Speciality;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Support\DatabaseHardening;
use Tests\Support\IndexPlan;

/*
 * The database rules of WP-19b, "the doctor cannot come" (plan-WP-19 "Database first"): who acted, that a second tap is one action, the
 * old and the new time, two new causes of a move, and the patient's "fits me". Two connections stand in Concurrency/Wp19RaceTest.
 */

const WP19B_INTERVENTIONS = '2026_12_29_019005_extend_booking_interventions';
const WP19B_MOVES = '2026_12_29_019010_booking_moves_by_the_doctor';

function wp19b_migration(string $name): object
{
    return require database_path("migrations/{$name}.php");
}

/** Runs $write as the reset of the sample data does, with its flag on until the end of the savepoint. */
function wp19b_reset(Closure $write): mixed
{
    return DB::transaction(function () use ($write): mixed {
        DB::select("SELECT set_config('dorodi.sample_reset', 'on', true)");
        $answer = $write();
        DB::select("SELECT set_config('dorodi.sample_reset', '', true)");

        return $answer;
    });
}

/** @return array<string, string> index name => definition */
function wp19b_indexes(string ...$names): array
{
    return DB::table('pg_indexes')->whereIn('indexname', $names)->orderBy('indexname')->pluck('indexdef', 'indexname')->all();
}

describe('who acted, once, and between which times (019005)', function (): void {
    it('names a login that exists, a key of the tap and the old time', function (array $values, string $rule): void {
        schemaRefuses(fn () => BookingIntervention::factory()->create($values), $rule);
    })->with([
        'nobody acted' => [['acted_by_user_id' => null], 'null value in column "acted_by_user_id"'],
        'an unknown login' => [['acted_by_user_id' => '01900000-0000-7000-8000-000000000001'], 'booking_interventions_acted_by_user_id_foreign'],
        'no key' => [['once_key' => null], 'null value in column "once_key"'],
        'an empty key' => [['once_key' => ''], 'booking_interventions_once_key_check'],
        'a key without end' => [['once_key' => str_repeat('k', 101)], 'booking_interventions_once_key_check'],
        'no old time' => [['old_start' => null], 'null value in column "old_start"'],
    ]);

    it('takes one key of one login once, and the same key of another login', function (): void {
        $first = BookingIntervention::factory()->create(['once_key' => 'tap-1']);

        schemaRefuses(fn () => BookingIntervention::factory()->create(['once_key' => 'tap-1', 'acted_by_user_id' => $first->acted_by_user_id]), 'booking_interventions_once_unique');
        schemaAccepts(fn () => BookingIntervention::factory()->create(['once_key' => 'tap-1', 'acted_by_user_id' => User::factory()->create()->id]));
    });

    it('has a new time that fits what was done', function (string $start, Closure $values): void {
        $factory = match ($start) {
            'cancel' => BookingIntervention::factory(),
            'pass' => BookingIntervention::factory()->pass(700, 500),
            'reschedule' => BookingIntervention::factory()->reschedule(),
        };

        schemaAccepts(fn () => $factory->create());
        schemaRefuses(fn () => $factory->create($values()), 'booking_interventions_new_start_check');
    })->with([
        'a cancel has none' => ['cancel', fn () => ['new_start' => CarbonImmutable::parse('2031-01-01 09:00+00')]],
        'a pass keeps the time' => ['pass', fn () => ['new_start' => CarbonImmutable::parse('2031-01-01 09:00+00')]],
        'a pass names it' => ['pass', fn () => ['new_start' => null]],
        'another time is named' => ['reschedule', fn () => ['new_start' => null]],
        'another time is another one' => ['reschedule', fn () => ['new_start' => fn (array $row) => $row['old_start']]],
    ]);

    it('never changes who acted, the key and the times', function (string $column): void {
        $row = BookingIntervention::factory()->reschedule()->create();
        $value = match ($column) {
            'acted_by_user_id' => User::factory()->create()->id,
            'once_key' => 'another tap',
            default => '2032-01-01 09:00+00',
        };

        schemaRefuses(fn () => DB::table('booking_interventions')->where('id', $row->id)->update([$column => $value]), 'never change');
    })->with(['acted_by_user_id', 'once_key', 'old_start', 'new_start']);

    it('lets the words of the reason be emptied by the erasure of this person, and nothing else change with them', function (?string $flag, array $change, bool $may): void {
        $row = BookingIntervention::factory()->create(['reason' => 'She told me that her son is ill']);
        $person = (string) DB::table('bookings')->where('id', $row->booking_id)->value('person_id');
        $before = (array) DB::table('booking_interventions')->where('id', $row->id)->sole();
        $write = fn (): int => DB::transaction(function () use ($flag, $change, $row, $person): int {
            if ($flag !== null) {
                DB::select("SELECT set_config('dorodi.person_erase', ?, true)", [$flag === 'this person' ? $person : (string) Person::factory()->create()->id]);
            }
            $count = DB::table('booking_interventions')->where('id', $row->id)->update($change);
            DB::select("SELECT set_config('dorodi.person_erase', '', true)");

            return $count;
        });

        $may ? expect($write())->toBe(1) : schemaRefuses($write, 'never change');
        // Kept as it was: who, when, which way, the fees and the answer of the patient.
        expect((array) DB::table('booking_interventions')->where('id', $row->id)->sole())->toBe($may ? [...$before, 'reason' => '(erased text)'] : $before);
    })->with([
        'under the flag of this person' => ['this person', ['reason' => '(erased text)'], true],
        'without the flag' => [null, ['reason' => '(erased text)'], false],
        'under the flag of another person' => ['another person', ['reason' => '(erased text)'], false],
        'with other words' => ['this person', ['reason' => 'Another reason'], false],
        'with another time of writing' => ['this person', ['reason' => '(erased text)', 'updated_at' => '2032-01-01 09:00+00'], false],
        'with another key' => ['this person', ['reason' => '(erased text)', 'once_key' => 'another tap'], false],
        'another column alone' => ['this person', ['once_key' => 'another tap'], false],
    ]);

    it('lets the rows of a sample person go with the reset of the sample data, and of nobody else', function (): void {
        $make = function (bool $isSample): string {
            $person = Person::factory()->create(['is_sample' => $isSample]);

            return (string) BookingIntervention::factory()->create(['booking_id' => Booking::factory()->create(['person_id' => $person->id])->id])->id;
        };
        [$sample, $real] = [$make(true), $make(false)];
        $delete = fn (string $id): int => DB::table('booking_interventions')->where('id', $id)->delete();

        schemaRefuses(fn () => $delete($sample), 'an intervention is never deleted');
        schemaRefuses(fn () => wp19b_reset(fn (): int => $delete($real)), 'an intervention is never deleted');
        expect(wp19b_reset(fn (): int => $delete($sample)))->toBe(1);
    });

    it('finds who is free at exactly this time, and how often a doctor acted, by an index', function (): void {
        IndexPlan::clean('slots');
        // On an empty table every partial index costs the same to the last cent, and PostgreSQL took slots_prune_index now and then.
        // With rows of the speciality that is asked for only the right index is cheap; IndexPlan counts them anew.
        $speciality = Speciality::factory()->create()->id;
        DB::statement(
            "INSERT INTO slots (doctor_id, speciality_id, starts_at, ends_at, modes, status)
             SELECT ?, ?, t, t + interval '15 minutes', ARRAY['video'], 'open'
             FROM (SELECT '2027-01-01 00:00+00'::timestamptz + make_interval(hours => g) AS t FROM generate_series(1, 3000) g) hours",
            [Doctor::factory()->create()->id, $speciality],
        );
        $id = (string) Str::uuid7();
        // Rows of one speciality at many times: on an empty table the index of the speciality alone costs the same, and either was taken.
        $speciality = Speciality::factory()->create()->id;
        DB::statement("INSERT INTO slots (doctor_id, speciality_id, starts_at, ends_at, modes, status)
            SELECT ?, ?, '2027-01-18 03:00+00'::timestamptz + make_interval(hours => g), '2027-01-18 03:15+00'::timestamptz + make_interval(hours => g), ARRAY['video'], 'open'
            FROM generate_series(1, 3000) g", [Doctor::factory()->create()->id, $speciality]);

        expect(IndexPlan::of("SELECT id FROM slots WHERE speciality_id = ? AND starts_at = '2027-01-18 03:00+00' AND status = 'open'", [$speciality]))->toContain('slots_open_at_index')
            ->and(IndexPlan::of("SELECT count(*) FROM booking_interventions WHERE doctor_id = ? AND created_at > '2027-01-01 00:00+00'", [$id]))->toContain('booking_interventions_doctor_created_index')
            ->and(wp19b_indexes('booking_interventions_doctor_id_index'))->toBe([]);
    });
});

describe('moves by the doctor and "fits me" (019010)', function (): void {
    beforeEach(function (): void {
        $booking = Booking::factory()->create(['status' => 'confirmed']);
        $this->move = fn (array $values = []): string => (string) DB::table('booking_moves')->insertGetId([
            'booking_id' => $booking->id, 'from_start' => '2027-02-01 09:00+00', 'to_start' => '2027-02-02 09:00+00',
            'moved_by' => $booking->booked_by_user_id, 'cause' => 'doctor_moved', 'moved_at' => '2027-01-10 10:00+00', ...$values,
        ]);
        $this->set = fn (string $id, array $values): int => DB::table('booking_moves')->where('id', $id)->update($values);
    });

    it('knows the two new causes', function (): void {
        foreach (['doctor_moved', 'doctor_passed', 'patient', 'doctor_out'] as $cause) {
            schemaAccepts(fn () => ($this->move)(['cause' => $cause]));
        }
        schemaRefuses(fn () => ($this->move)(['cause' => 'office']), 'booking_moves_cause_check');
    });

    it('writes down once that the new time fits, and nothing else', function (): void {
        $id = ($this->move)();
        $no = 'append-only table booking_moves: UPDATE refused';

        schemaRefuses(fn () => ($this->set)($id, ['agreed_at' => '2027-01-11 10:00+00', 'cause' => 'patient']), $no);
        schemaRefuses(fn () => ($this->set)($id, ['to_start' => '2027-02-03 09:00+00']), $no);
        schemaAccepts(fn () => ($this->set)($id, ['agreed_at' => '2027-01-11 10:00+00']));
        schemaRefuses(fn () => ($this->set)($id, ['agreed_at' => '2027-01-12 10:00+00']), $no);
        schemaRefuses(fn () => ($this->set)($id, ['agreed_at' => null]), $no);
    });

    it('is only asked for a move by the doctor, and after it', function (string $cause): void {
        $id = ($this->move)(['cause' => $cause]);

        schemaRefuses(fn () => ($this->set)($id, ['agreed_at' => '2027-01-11 10:00+00']), 'booking_moves_agreed_check');
        schemaRefuses(fn () => ($this->move)(['agreed_at' => '2027-01-09 10:00+00']), 'booking_moves_agreed_after_check');
    })->with(['patient', 'doctor_out', 'doctor_passed']);

    it('leaves the history of the states as it was: nothing changes there', function (): void {
        $id = (string) DB::table('booking_status_history')->insertGetId(['booking_id' => Booking::factory()->create()->id, 'to_status' => 'confirmed', 'changed_at' => '2027-01-10 10:00+00']);

        schemaRefuses(fn () => DB::table('booking_status_history')->where('id', $id)->update(['reason' => 'x']), 'append-only table booking_status_history: UPDATE refused');
    });
});

describe('the way back', function (): void {
    it('goes down and up with the guards word for word as before', function (): void {
        $guards = fn (): array => array_map(fn (string $name): string => (string) DB::scalar('SELECT prosrc FROM pg_proc WHERE proname = ?', [$name]), ['booking_interventions_guard', 'booking_history_guard']);
        $new = $guards();
        $words = fn (string $text): string => trim((string) preg_replace('/\s+/', ' ', $text));
        $old = array_map(function (array $one): string {
            preg_match('/FUNCTION '.$one[1].'\(\) RETURNS trigger\s+LANGUAGE plpgsql AS \$\$(.*?)\$\$;/s', (string) file_get_contents(database_path("migrations/{$one[0]}.php")), $body);

            return $body[1];
        }, [['2026_12_14_001310_create_booking_intervention_table', 'booking_interventions_guard'], ['2026_12_24_012000_extend_bookings', 'booking_history_guard']]);

        DatabaseHardening::off();
        wp19b_migration(WP19B_MOVES)->down();
        wp19b_migration(WP19B_INTERVENTIONS)->down();

        expect(array_map($words, $guards()))->toBe(array_map($words, $old))
            ->and(Schema::hasColumn('booking_interventions', 'once_key'))->toBeFalse()
            ->and(Schema::hasColumn('booking_moves', 'agreed_at'))->toBeFalse()
            ->and(array_keys(wp19b_indexes('slots_open_at_index', 'booking_interventions_doctor_created_index', 'booking_interventions_doctor_id_index')))->toBe(['booking_interventions_doctor_id_index']);

        wp19b_migration(WP19B_INTERVENTIONS)->up();
        wp19b_migration(WP19B_MOVES)->up();
        DatabaseHardening::on();

        expect($guards())->toBe($new)->and(Schema::hasColumns('booking_interventions', ['acted_by_user_id', 'once_key', 'old_start', 'new_start']))->toBeTrue();
    });

    it('keeps who acted: with a row in the table 019005 goes neither back nor in, and names it', function (string $start): void {
        $factory = BookingIntervention::factory();
        $id = (string) ($start === 'cancel' ? $factory : $factory->pass(700, 500))->create()->id;
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        $migration = wp19b_migration(WP19B_INTERVENTIONS);

        expect(fn () => DB::transaction(fn () => $migration->down()))->toThrow(RuntimeException::class, $id)
            ->and(Schema::hasColumns('booking_interventions', ['acted_by_user_id', 'once_key', 'old_start', 'new_start']))->toBeTrue()
            ->and(fn () => DB::transaction(fn () => $migration->up()))->toThrow(RuntimeException::class, $id);
    })->with(['cancel', 'pass']);

    it('refuses while a move by the doctor stands, and names it', function (string $cause): void {
        $booking = Booking::factory()->create(['status' => 'confirmed']);
        $id = (string) DB::table('booking_moves')->insertGetId(['booking_id' => $booking->id, 'from_start' => '2027-02-01 09:00+00', 'to_start' => '2027-02-02 09:00+00',
            'moved_by' => $booking->booked_by_user_id, 'cause' => $cause, 'moved_at' => '2027-01-10 10:00+00']);

        expect(fn () => wp19b_migration(WP19B_MOVES)->down())->toThrow(RuntimeException::class, $id);
    })->with(['doctor_moved', 'doctor_passed']);
});
