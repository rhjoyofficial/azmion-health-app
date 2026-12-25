<?php

declare(strict_types=1);

use App\Core\Database\RowVersion;
use App\Core\Ids\SystemActor;
use App\Models\User;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Models\BookingMove;
use App\Modules\Booking\Models\BookingStatusHistory;
use App\Modules\Booking\Models\IntakeForm;
use App\Modules\Booking\Models\IntakeFormTemplate;
use App\Modules\Booking\Models\VoiceNote;
use App\Modules\Doctors\Models\Slot;
use Database\Factories\Booking\VoiceNoteFactory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/*
 * The database rules of WP-12a's three migrations (plan-WP-12 "Database first", decisions 15 to 18, 24, 27 to 31). Each
 * rule refuses one bad row and lets one good row through. A value breaks exactly one rule (PostgreSQL names the CHECK that
 * sorts first, CLAUDE.md). The move with every trigger on is in BookingMoveSchemaTest, two connections in
 * Concurrency/Wp12BookingRaceTest.
 */

/** Oldest first; a rollback takes them from the end. */
const WP12A_MIGRATIONS = [
    '2026_12_24_012000_extend_bookings',
    '2026_12_24_012010_extend_intake',
    '2026_12_24_012020_add_slots_unkept_index',
];

/** Every status that holds the slot, as the guard of WP-03 has them. */
const WP12A_LIVE = ['pending_payment', 'confirmed', 'in_queue', 'assigned', 'in_call', 'completed'];

/** The three columns a decided debt has. */
const WP12A_DEBT = ['refund_bp' => 5000, 'refund_reason' => 'patient_cancel', 'refund_decided_at' => '2027-01-10 10:00+00'];

function wp12a_migration(string $name): object
{
    return require database_path("migrations/{$name}.php");
}

function wp12a_down(): void
{
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
    foreach (array_reverse(WP12A_MIGRATIONS) as $name) {
        wp12a_migration($name)->down();
    }
}

function wp12a_up(): void
{
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
    foreach (WP12A_MIGRATIONS as $name) {
        wp12a_migration($name)->up();
    }
}

/** A confirmed booking on a booked slot; $values over the booking. */
function wp12a_booking(array $values = []): Booking
{
    $booking = Booking::factory()->create(['status' => 'confirmed', ...$values]);
    $status = DB::table('bookings')->where('id', $booking->id)->value('status');
    if ($booking->slot_id !== null && in_array($status, WP12A_LIVE, true)) {
        DB::table('slots')->where('id', $booking->slot_id)->update(['status' => 'booked', 'booking_id' => $booking->id]);
    }

    return $booking;
}

/** Writes $values on the booking, past the model. */
function wp12a_write(Booking $booking, array $values): int
{
    return DB::table('bookings')->where('id', $booking->id)->update($values);
}

function wp12a_fee(): string
{
    return (string) DB::table('fee_schedules')->insertGetId([
        'speciality_id' => Slot::factory()->create()->speciality_id, 'booking_kind' => 'scheduled', 'mode' => 'video', 'fee_taka' => 500,
        'valid_from' => '2026-01-01 00:00+00', 'created_by' => SystemActor::ID,
    ]);
}

/** @return list<string> the definitions of the named indexes that exist, in order of name */
function wp12a_indexes(string ...$names): array
{
    return DB::table('pg_indexes')->where('schemaname', DB::raw('current_schema()'))->whereIn('indexname', $names)
        ->orderBy('indexname')->pluck('indexdef', 'indexname')->all();
}

/** The body of a trigger function as the database holds it. */
function wp12a_function(string $name): string
{
    return (string) DB::scalar('SELECT prosrc FROM pg_proc WHERE proname = ? AND pronamespace = current_schema()::regnamespace', [$name]);
}

describe('bookings: what a new booking carries', function (): void {
    it('needs a time to pay by while it is unpaid, and only then', function (): void {
        schemaRefuses(fn () => Booking::factory()->create(['pay_by' => null]), 'bookings_pay_by_check');
        schemaRefuses(fn () => Booking::factory()->instant()->create(['status' => 'pending_payment', 'pay_by' => null]), 'bookings_pay_by_check');
        schemaAccepts(fn () => Booking::factory()->create(['pay_by' => '2027-01-10 10:10+00']));
        schemaAccepts(fn () => Booking::factory()->create(['status' => 'confirmed', 'pay_by' => null]));
    });

    it('names a real price row and keeps it', function (): void {
        $feeId = wp12a_fee();

        schemaRefuses(fn () => Booking::factory()->create(['fee_schedule_id' => (string) Str::uuid7()]), 'bookings_fee_schedule_id_foreign');
        schemaAccepts(fn () => Booking::factory()->create(['fee_schedule_id' => $feeId]));
        // Past the guard of started prices, which the reset of sample data may pass: the foreign key alone stands there.
        schemaRefuses(function () use ($feeId): void {
            DB::statement("SET LOCAL dorodi.sample_reset = 'on'");
            DB::table('fee_schedules')->where('id', $feeId)->delete();
        }, 'bookings_fee_schedule_id_foreign');
    });

    it('takes a share from nothing to all, and no more', function (string $column, array $more): void {
        $booking = wp12a_booking();

        foreach ([-1, 10001] as $bad) {
            schemaRefuses(fn () => wp12a_write($booking, [...$more, $column => $bad]), "bookings_{$column}_check");
        }
        foreach ([0, 10000] as $good) {
            schemaAccepts(fn () => wp12a_write($booking, [...$more, $column => $good]));
        }
    })->with([
        'our share' => ['platform_fee_bp', []],
        'what is owed back' => ['refund_bp', WP12A_DEBT],
    ]);

    it('keeps its rules as an object, empty when none were written', function (): void {
        $booking = wp12a_booking();

        expect(DB::table('bookings')->where('id', $booking->id)->value('rules'))->toBe('{}');
        schemaRefuses(fn () => wp12a_write($booking, ['rules' => '[1]']), 'bookings_rules_check');
        schemaRefuses(fn () => wp12a_write($booking, ['rules' => 'null']), 'bookings_rules_check');
        schemaRefuses(fn () => wp12a_write($booking, ['rules' => null]), 'null value in column "rules"');
        schemaAccepts(fn () => wp12a_write($booking, ['rules' => '{"hold_minutes": 10}']));
    });

    it('has a time for every kind but instant and alert follow-up', function (string $kind): void {
        schemaRefuses(fn () => Booking::factory()->create(['kind' => $kind, 'slot_id' => null]), 'bookings_kind_slot_check');
        schemaAccepts(fn () => Booking::factory()->create(['kind' => $kind]));
    })->with(['scheduled', 'follow_up', 'referral', 'report_followup']);

    it('gives booking numbers out of one sequence', function (): void {
        [$first, $second] = [DB::scalar("SELECT nextval('booking_number_seq')"), DB::scalar("SELECT nextval('booking_number_seq')")];

        expect($second)->toBe($first + 1);
    });

    it('lets the sequence go with the table, or a second migrate:fresh would stop on it', function (): void {
        expect(DB::scalar("SELECT pg_get_serial_sequence('bookings', 'number')"))->toBe('public.booking_number_seq');
    });

    it('moves the version of a booking with every change', function (): void {
        $booking = wp12a_booking();
        $version = fn (): string => (string) DB::table('bookings')->where('id', $booking->id)->value('updated_at');
        $before = $version();

        expect(RowVersion::guards('bookings'))->toBeTrue();
        wp12a_write($booking, ['updated_at' => DB::raw('updated_at')]);
        expect($version())->toBe($before);
        // The office notes its call while the patient has the page open: their move or cancel is not refused for it.
        wp12a_write($booking, ['doctor_out_called_at' => '2027-01-10 10:00+00', 'doctor_out_called_by' => SystemActor::ID]);
        expect($version())->toBe($before);
        wp12a_write($booking, ['doctor_out_since' => '2027-01-10 10:00+00']);
        expect($version())->not->toBe($before);
    });
});

describe('bookings: the doctor cannot come', function (): void {
    it('knows who called and when, both or neither', function (): void {
        $booking = wp12a_booking();
        $staff = User::factory()->kind('staff')->create()->id;

        schemaRefuses(fn () => wp12a_write($booking, ['doctor_out_called_at' => '2027-01-10 10:00+00']), 'bookings_doctor_out_called_check');
        schemaRefuses(fn () => wp12a_write($booking, ['doctor_out_called_by' => $staff]), 'bookings_doctor_out_called_check');
        schemaRefuses(fn () => wp12a_write($booking, ['doctor_out_called_at' => '2027-01-10 10:00+00', 'doctor_out_called_by' => (string) Str::uuid7()]), 'bookings_doctor_out_called_by_foreign');
        // The mark may go while the call stays: "stands again" on the call list (decision 31).
        schemaAccepts(fn () => wp12a_write($booking, ['doctor_out_since' => null, 'doctor_out_called_at' => '2027-01-10 10:00+00', 'doctor_out_called_by' => $staff]));
        schemaRefuses(fn () => DB::table('users')->where('id', $staff)->delete(), 'bookings_doctor_out_called_by_foreign');
    });
});

describe('bookings: what is owed back', function (): void {
    it('is decided whole or not at all: share, reason and time', function (string $left): void {
        $booking = wp12a_booking();

        // Each of the three left out, and each of the three alone.
        schemaRefuses(fn () => wp12a_write($booking, [...WP12A_DEBT, $left => null]), 'bookings_refund_decided_check');
        schemaRefuses(fn () => wp12a_write($booking, [$left => WP12A_DEBT[$left]]), 'bookings_refund_decided_check');
        schemaAccepts(fn () => wp12a_write($booking, WP12A_DEBT));
    })->with(array_keys(WP12A_DEBT));

    it('knows the eight reasons and no other', function (): void {
        $booking = wp12a_booking();

        foreach (['patient_cancel', 'doctor_unavailable', 'office_cancel', 'instant_queue_timeout', 'queue_left', 'hold_expired_paid', 'doctor_no_show', 'patient_no_show'] as $reason) {
            schemaAccepts(fn () => wp12a_write($booking, [...WP12A_DEBT, 'refund_reason' => $reason]));
        }
        schemaRefuses(fn () => wp12a_write($booking, [...WP12A_DEBT, 'refund_reason' => 'goodwill']), 'bookings_refund_reason_check');
    });

    it('is settled only after it was decided', function (): void {
        $booking = wp12a_booking();

        schemaRefuses(fn () => wp12a_write($booking, ['refund_settled_at' => '2027-01-11 10:00+00']), 'bookings_refund_settled_check');
        schemaAccepts(fn () => wp12a_write($booking, [...WP12A_DEBT, 'refund_settled_at' => '2027-01-11 10:00+00']));
    });

    it('goes back the way it came or into the wallet, and is asked only for a debt', function (): void {
        $booking = wp12a_booking();

        schemaRefuses(fn () => wp12a_write($booking, ['refund_to' => 'wallet']), 'bookings_refund_to_decided_check');
        schemaRefuses(fn () => wp12a_write($booking, [...WP12A_DEBT, 'refund_to' => 'cash']), 'bookings_refund_to_check');
        foreach (['original_method', 'wallet', null] as $to) {
            schemaAccepts(fn () => wp12a_write($booking, [...WP12A_DEBT, 'refund_to' => $to]));
        }
    });
});

describe('a live booking needs a time that somebody holds (decision 15)', function (): void {
    it('refuses it on a slot nobody holds and takes it on a held or booked one', function (string $status): void {
        $values = ['status' => $status, 'pay_by' => '2027-01-10 10:10+00'];
        $free = fn (string $state): Slot => Slot::factory()->create(['status' => $state]);
        // Past the factory, which holds an open slot itself.
        $insert = function (Slot $slot) use ($values): void {
            $row = Booking::factory()->make(['slot_id' => $slot->id, ...$values])->getAttributes();
            DB::table('bookings')->insert([...$row, 'id' => (string) Str::uuid7()]);
        };

        foreach (['open', 'blocked'] as $state) {
            schemaRefuses(fn () => $insert($free($state)), "is {$state}: a live booking needs a held or booked slot");
        }
        schemaAccepts(fn () => $insert(Slot::factory()->held()->create()));

        $booked = wp12a_booking(['status' => 'confirmed']);
        schemaAccepts(fn () => wp12a_write($booked, ['status' => $status, 'pay_by' => '2027-01-10 10:10+00']));
    })->with(WP12A_LIVE);

    it('refuses to wake an ended booking on a slot that is free again', function (): void {
        $booking = wp12a_booking();
        wp12a_write($booking, ['status' => 'cancelled']);
        DB::table('slots')->where('id', $booking->slot_id)->update(['status' => 'open']);

        schemaRefuses(fn () => wp12a_write($booking, ['status' => 'confirmed']), 'a live booking needs a held or booked slot');
        DB::table('slots')->where('id', $booking->slot_id)->update(['status' => 'held', 'hold_expires_at' => '2027-01-10 10:10+00']);
        schemaAccepts(fn () => wp12a_write($booking, ['status' => 'confirmed']));
    });

    it('lets an ended booking stay on any slot', function (string $status): void {
        foreach (['open', 'blocked', 'void'] as $state) {
            schemaAccepts(fn () => Booking::factory()->create(['slot_id' => Slot::factory()->create(['status' => $state])->id, 'status' => $status]));
        }
    })->with(['cancelled', 'no_show_patient', 'no_show_doctor', 'expired', 'rescheduled']);
});

describe('booking_moves', function (): void {
    beforeEach(function (): void {
        $booking = wp12a_booking();
        $this->move = fn (array $values = []): string => (string) DB::table('booking_moves')->insertGetId([
            'booking_id' => $booking->id, 'from_start' => '2027-02-01 09:00+00', 'to_start' => '2027-02-02 09:00+00',
            'moved_by' => $booking->booked_by_user_id, 'cause' => 'patient', 'moved_at' => '2027-01-10 10:00+00', ...$values,
        ]);
        $this->booking = $booking;
    });

    it('knows two causes and points at a real booking and login', function (): void {
        foreach (['patient', 'doctor_out'] as $cause) {
            schemaAccepts(fn () => ($this->move)(['cause' => $cause]));
        }
        schemaRefuses(fn () => ($this->move)(['cause' => 'office']), 'booking_moves_cause_check');
        schemaRefuses(fn () => ($this->move)(['booking_id' => (string) Str::uuid7()]), 'booking_moves_booking_id_foreign');
        schemaRefuses(fn () => ($this->move)(['moved_by' => (string) Str::uuid7()]), 'booking_moves_moved_by_foreign');
    });

    it('is append-only, so a moved booking cannot be deleted', function (): void {
        $id = ($this->move)();

        schemaRefuses(fn () => DB::table('booking_moves')->where('id', $id)->update(['cause' => 'doctor_out']), 'append-only table booking_moves: UPDATE refused');
        schemaRefuses(fn () => DB::table('booking_moves')->where('id', $id)->delete(), 'append-only table booking_moves: DELETE refused');
        schemaRefuses(fn () => DB::statement('TRUNCATE booking_moves'), 'append-only table booking_moves: TRUNCATE refused');
        // Nothing else holds the booking: it is over and its slot is free.
        wp12a_write($this->booking, ['status' => 'cancelled']);
        DB::table('slots')->where('id', $this->booking->slot_id)->update(['status' => 'open']);
        schemaRefuses(fn () => DB::table('bookings')->where('id', $this->booking->id)->delete(), 'append-only table booking_moves: DELETE refused');
    });
});

describe('intake', function (): void {
    it('has one published template per speciality, and one for every speciality', function (): void {
        $first = IntakeFormTemplate::factory()->create();
        $general = IntakeFormTemplate::factory()->forEverySpeciality()->create();

        schemaRefuses(fn () => IntakeFormTemplate::factory()->create(['speciality_id' => $first->speciality_id, 'version' => 2]), 'intake_form_templates_one_published_unique');
        schemaRefuses(fn () => IntakeFormTemplate::factory()->forEverySpeciality()->create(['version' => 2]), 'intake_form_templates_one_published_unique');
        schemaAccepts(fn () => IntakeFormTemplate::factory()->create(['speciality_id' => $first->speciality_id, 'version' => 2, 'status' => 'draft']));

        // The next version takes the place of the old one.
        DB::table('intake_form_templates')->where('id', $general->id)->update(['status' => 'retired']);
        schemaAccepts(fn () => IntakeFormTemplate::factory()->forEverySpeciality()->create(['version' => 2]));
    });

    it('freezes a template once it is published', function (array $values): void {
        $published = IntakeFormTemplate::factory()->create();
        $draft = IntakeFormTemplate::factory()->create(['status' => 'draft']);
        $row = fn (IntakeFormTemplate $template) => DB::table('intake_form_templates')->where('id', $template->id);

        schemaRefuses(fn () => $row($published)->update($values), 'its questions are frozen');
        schemaAccepts(fn () => $row($draft)->update($values));
        $row($published)->update(['status' => 'retired']);
        schemaRefuses(fn () => $row($published)->update($values), 'its questions are frozen');
    })->with([
        'questions' => [['questions' => '[]']],
        'version' => [['version' => 9]],
        'speciality' => [['speciality_id' => null]],
    ]);

    it('moves a template from draft to published to retired, never back, and deletes only a draft', function (): void {
        $row = fn (string $id) => DB::table('intake_form_templates')->where('id', $id);
        $draft = IntakeFormTemplate::factory()->create(['status' => 'draft'])->id;

        schemaRefuses(fn () => IntakeFormTemplate::factory()->create(['status' => 'retired']), 'cannot be stored as retired');
        schemaRefuses(fn () => $row($draft)->update(['status' => 'retired']), 'cannot go from draft to retired');
        schemaAccepts(fn () => $row($draft)->update(['status' => 'published']));
        schemaRefuses(fn () => $row($draft)->update(['status' => 'draft']), 'cannot go from published to draft');
        schemaRefuses(fn () => $row($draft)->delete(), 'cannot be deleted');
        schemaAccepts(fn () => $row($draft)->update(['status' => 'retired']));
        schemaRefuses(fn () => $row($draft)->update(['status' => 'published']), 'cannot go from retired to published');
        schemaRefuses(fn () => $row($draft)->delete(), 'cannot be deleted');
        schemaAccepts(fn () => $row(IntakeFormTemplate::factory()->create(['status' => 'draft'])->id)->delete());
    });

    it('moves the version of a form with every save', function (): void {
        $form = IntakeForm::factory()->create();
        $version = fn (): string => (string) DB::table('intake_forms')->where('id', $form->id)->value('updated_at');
        $before = $version();

        expect(RowVersion::guards('intake_forms'))->toBeTrue();
        DB::table('intake_forms')->where('id', $form->id)->update(['answers_enc' => 'other']);
        expect($version())->not->toBe($before);
    });

    it('keeps one voice note per booking', function (): void {
        $note = VoiceNote::factory()->create();

        schemaRefuses(fn () => VoiceNote::factory()->create(['booking_id' => $note->booking_id]), 'voice_notes_booking_id_unique');
        // A new recording takes the place of the old one.
        schemaAccepts(fn () => DB::table('voice_notes')->where('id', $note->id)->update(['file_id' => VoiceNoteFactory::sampleFileId()]));
        schemaAccepts(fn () => VoiceNote::factory()->create());
    });
});

it('has the indexes of the real queries, and not the one they replace', function (): void {
    $indexes = array_map(
        fn (string $definition): string => trim((string) preg_replace('/^.* USING btree /', '', $definition)),
        wp12a_indexes('bookings_pay_by_index', 'bookings_pending_payment_index', 'bookings_newest_index', 'bookings_office_index',
            'bookings_refund_due_index', 'bookings_noshow_index', 'slots_unkept_index', 'booking_moves_booking_id_moved_at_index'),
    );

    expect($indexes)->toEqual([
        'booking_moves_booking_id_moved_at_index' => '(booking_id, moved_at)',
        'bookings_newest_index' => '(person_id, created_at DESC, id DESC)',
        'bookings_noshow_index' => "(scheduled_start) WHERE (status = 'confirmed'::text)",
        'bookings_office_index' => '(scheduled_start DESC, id DESC) WHERE (scheduled_start IS NOT NULL)',
        'bookings_pay_by_index' => "(pay_by) WHERE (status = 'pending_payment'::text)",
        'bookings_refund_due_index' => '(refund_decided_at) WHERE ((refund_decided_at IS NOT NULL) AND (refund_settled_at IS NULL))',
        'slots_unkept_index' => "(starts_at) WHERE ((status = ANY (ARRAY['held'::text, 'booked'::text])) AND (release_to <> 'open'::text))",
    ]);
});

describe('the reset of sample data', function (): void {
    /** A booking of a real or a sample person, with a sample or a real doctor, that has history and one move. */
    function wp12a_moved(bool $samplePerson, bool $sampleDoctor = false): array
    {
        $booking = wp12a_booking();
        DB::table('persons')->where('id', $booking->person_id)->update(['is_sample' => $samplePerson]);
        DB::table('doctors')->where('id', $booking->doctor_id)->update(['is_sample' => $sampleDoctor]);

        return [$booking->id, [
            'booking_status_history' => BookingStatusHistory::factory()->create(['booking_id' => $booking->id])->id,
            'booking_moves' => BookingMove::factory()->create(['booking_id' => $booking->id])->id,
        ]];
    }

    /** Runs $write with the flag the reset sets; what is refused is rolled back, and the flag with it. */
    function wp12a_reset(Closure $write, string $value = 'on'): mixed
    {
        return DB::transaction(function () use ($write, $value): mixed {
            DB::select("SELECT set_config('dorodi.sample_reset', ?, true)", [$value]);
            $answer = $write();
            DB::select("SELECT set_config('dorodi.sample_reset', '', true)");

            return $answer;
        });
    }

    it('lets the history and the moves of a sample person go, and of nobody else', function (string $table): void {
        [, $sample] = wp12a_moved(samplePerson: true);
        [, $real] = wp12a_moved(samplePerson: false);
        [, $realWithSampleDoctor] = wp12a_moved(samplePerson: false, sampleDoctor: true);
        $delete = fn (array $ids): int => DB::table($table)->where('id', $ids[$table])->delete();
        $no = "append-only table {$table}: ";

        schemaRefuses(fn () => $delete($sample), $no.'DELETE refused');
        schemaRefuses(fn () => wp12a_reset(fn (): int => $delete($sample), 'yes'), $no.'DELETE refused');
        schemaRefuses(fn () => wp12a_reset(fn (): int => $delete($real)), $no.'DELETE refused');
        schemaRefuses(fn () => wp12a_reset(fn (): int => $delete($realWithSampleDoctor)), $no.'DELETE refused');
        schemaRefuses(fn () => wp12a_reset(fn (): int => DB::table($table)->where('id', $sample[$table])->update(['created_at' => '2026-01-01 00:00+00'])), $no.'UPDATE refused');
        schemaRefuses(fn () => wp12a_reset(fn (): bool => DB::statement("TRUNCATE {$table}")), $no.'TRUNCATE refused');
        expect(wp12a_reset(fn (): int => $delete($sample)))->toBe(1)
            ->and(DB::table($table)->whereIn('id', [$real[$table], $realWithSampleDoctor[$table]])->count())->toBe(2);
    })->with(['booking_status_history', 'booking_moves']);

    it('asks for the children first: the cascade of a deleted booking finds no person and is refused', function (): void {
        [$bookingId, $children] = wp12a_moved(samplePerson: true);
        wp12a_write(Booking::query()->findOrFail($bookingId), ['status' => 'cancelled']);
        DB::table('slots')->where('booking_id', $bookingId)->update(['status' => 'open', 'booking_id' => null]);

        schemaRefuses(fn () => wp12a_reset(fn (): int => DB::table('bookings')->where('id', $bookingId)->delete()), 'DELETE refused');
        expect(wp12a_reset(function () use ($bookingId, $children): int {
            foreach (array_keys($children) as $table) {
                DB::table($table)->where('booking_id', $bookingId)->delete();
            }

            return DB::table('bookings')->where('id', $bookingId)->delete();
        }))->toBe(1);
    });

    it('forgets the flag with the end of the transaction', function (): void {
        config(['database.connections.wp12a_second' => config('database.connections.'.config('database.default'))]);
        $second = DB::connection('wp12a_second');
        $flag = "SELECT coalesce(current_setting('dorodi.sample_reset', true), '')";

        $inside = $second->transaction(function () use ($second, $flag): string {
            $second->select("SELECT set_config('dorodi.sample_reset', 'on', true)");

            return (string) $second->scalar($flag);
        });
        $after = (string) $second->scalar($flag);
        DB::purge('wp12a_second');

        expect([$inside, $after])->toBe(['on', '']);
    });

    it('puts the guard of WP-03 back on the way down', function (): void {
        $guards = fn (): array => DB::table('pg_trigger')->whereRaw("tgname IN ('booking_status_history_append_only', 'booking_moves_append_only')")
            ->join('pg_proc', 'pg_proc.oid', '=', 'pg_trigger.tgfoid')->orderBy('tgname')->pluck('proname', 'tgname')->all();
        $new = ['booking_moves_append_only' => 'booking_history_guard', 'booking_status_history_append_only' => 'booking_history_guard'];

        expect($guards())->toBe($new);
        wp12a_down();
        expect($guards())->toBe(['booking_status_history_append_only' => 'core_refuse_change'])
            ->and(wp12a_function('booking_history_guard'))->toBe('');
        wp12a_up();
        expect($guards())->toBe($new);
    });
});

describe('the migrations with rows in the tables', function (): void {
    /** One booking of every state, with a slot where the state allows one. @return array<string, string> status => id */
    function wp12a_every_state(): array
    {
        $ids = [];
        foreach ([...WP12A_LIVE, 'cancelled', 'no_show_patient', 'no_show_doctor', 'expired', 'rescheduled'] as $status) {
            $ids[$status] = $status === 'confirmed' ? wp12a_booking()->id : Booking::factory()->create(['status' => $status])->id;
        }
        $ids['instant'] = Booking::factory()->instant()->create()->id;

        return $ids;
    }

    /** Every booking in the columns both schemas have. */
    function wp12a_old_columns(): array
    {
        return DB::table('bookings')->orderBy('id')->get(['id', 'number', 'person_id', 'kind', 'status', 'slot_id', 'doctor_id', 'scheduled_start', 'fee_taka', 'created_at'])->toArray();
    }

    it('goes down and up again and changes no stored value', function (): void {
        $ids = wp12a_every_state();
        $form = IntakeForm::factory()->create();
        $note = VoiceNote::factory()->create();
        $rows = wp12a_old_columns();
        $guard = wp12a_function('bookings_slot_guard');

        wp12a_down();

        expect(wp12a_old_columns())->toEqual($rows)
            ->and(Schema::hasColumns('bookings', ['pay_by']))->toBeFalse()
            ->and(Schema::hasColumns('bookings', ['refund_to']))->toBeFalse()
            ->and(Schema::hasTable('booking_moves'))->toBeFalse()
            ->and(DB::scalar("SELECT to_regclass('booking_number_seq')"))->toBeNull()
            ->and(array_keys(wp12a_indexes('bookings_pay_by_index', 'bookings_pending_payment_index', 'slots_unkept_index', 'voice_notes_booking_id_index')))
            ->toBe(['bookings_pending_payment_index', 'voice_notes_booking_id_index'])
            ->and(RowVersion::guards('intake_forms'))->toBeFalse()
            ->and(RowVersion::guards('bookings'))->toBeFalse()
            ->and(wp12a_function('intake_form_templates_freeze_published'))->toBe('');

        wp12a_up();

        expect(wp12a_old_columns())->toEqual($rows)
            ->and(wp12a_function('bookings_slot_guard'))->toBe($guard)
            ->and(DB::table('bookings')->whereNotNull('pay_by')->pluck('id')->sort()->values()->all())
            ->toBe(collect([$ids['pending_payment'], $form->booking_id, $note->booking_id])->sort()->values()->all())
            ->and(DB::table('intake_forms')->where('id', $form->id)->exists())->toBeTrue()
            ->and(DB::table('voice_notes')->where('id', $note->id)->exists())->toBeTrue();
        schemaRefuses(fn () => Booking::factory()->create(['pay_by' => null]), 'bookings_pay_by_check');
    });

    it('puts the guard of WP-03 back word for word', function (): void {
        wp12a_down();
        $old = (string) file_get_contents(database_path('migrations/2026_12_12_000400_create_booking_tables.php'));
        preg_match('/FUNCTION bookings_slot_guard\(\) RETURNS trigger\s+LANGUAGE plpgsql AS \$\$(.*?)\$\$;/s', $old, $body);
        $words = fn (string $sql): string => trim((string) preg_replace('/\s+/', ' ', $sql));

        expect($words(wp12a_function('bookings_slot_guard')))->toBe($words($body[1]));
    });

    it('gives an unpaid booking the hold minutes that stand in the settings', function (?string $set, int $minutes): void {
        DB::table('setting_definitions')->where('key', 'booking.hold_minutes')->delete();
        if ($set !== null) {
            DB::table('setting_definitions')->insert([
                'key' => 'booking.hold_minutes', 'group' => 'booking', 'type' => 'int', 'default_value' => '12', 'edit_permission' => 'settings.edit',
                'takes_effect' => 'new_records', 'is_sensitive' => false, 'description_en' => 'x', 'scope_types' => '{global}',
            ]);
        }
        if ($set === 'changed') {
            DB::table('setting_changes')->insert([
                'key' => 'booking.hold_minutes', 'scope_type' => 'global', 'action' => 'set', 'new_value' => '20', 'version' => 1,
                'changed_by' => SystemActor::ID, 'effective_from' => DB::raw("now() - interval '1 day'"), 'changed_at' => DB::raw('now()'),
            ]);
        }
        $booking = Booking::factory()->create(['created_at' => '2026-12-20 10:00+00']);
        wp12a_down();
        wp12a_up();

        expect(DB::table('bookings')->where('id', $booking->id)->value('pay_by'))->toBe("2026-12-20 10:{$minutes}:00+00");
    })->with(['never seeded' => [null, 10], 'the default' => ['default', 12], 'changed by an admin' => ['changed', 20]]);

    it('goes on with the numbers after the highest one there is', function (): void {
        Booking::factory()->create(['number' => 'BK-2026-004711']);
        Booking::factory()->create(['number' => 'BK-2025-000009']);
        Booking::factory()->create(['number' => 'OLD-77777777']);
        wp12a_down();
        wp12a_up();

        expect(DB::scalar("SELECT nextval('booking_number_seq')"))->toBe(4712);
    });

    it('stops on the way up at a live booking on a slot nobody holds, with its id', function (): void {
        $booking = Booking::factory()->create(['status' => 'cancelled']);
        wp12a_down();
        // The older guard took this.
        wp12a_write($booking, ['status' => 'confirmed']);

        expect(fn () => wp12a_migration(WP12A_MIGRATIONS[0])->up())->toThrow(RuntimeException::class, $booking->id);
        expect(Schema::hasColumn('bookings', 'pay_by'))->toBeFalse();
    });

    it('stops on the way up at a follow-up without a time, with its id', function (): void {
        $booking = Booking::factory()->instant()->create(['status' => 'cancelled']);
        wp12a_down();
        wp12a_write($booking, ['kind' => 'follow_up']);

        expect(fn () => wp12a_migration(WP12A_MIGRATIONS[0])->up())->toThrow(RuntimeException::class, $booking->id);
    });

    it('stops on the way up at two published templates of one speciality, and at two notes of one booking', function (): void {
        $bookingId = Booking::factory()->create(['status' => 'cancelled'])->id;
        wp12a_down();
        $first = IntakeFormTemplate::factory()->create();
        $second = IntakeFormTemplate::factory()->create(['speciality_id' => $first->speciality_id, 'version' => 2]);
        $up = fn () => wp12a_migration(WP12A_MIGRATIONS[1])->up();

        expect($up)->toThrow(RuntimeException::class, $second->id);
        DB::table('intake_form_templates')->where('id', $first->id)->update(['status' => 'retired']);

        $notes = array_map(fn (): string => (string) DB::table('voice_notes')->insertGetId([
            'booking_id' => $bookingId, 'file_id' => VoiceNoteFactory::sampleFileId(), 'duration_s' => 30,
        ]), [1, 2]);
        expect($up)->toThrow(RuntimeException::class, $notes[1]);
    });

    it('stops on the way down while money is owed, and goes down once it is settled', function (): void {
        $booking = wp12a_booking();
        wp12a_write($booking, WP12A_DEBT);
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        wp12a_migration(WP12A_MIGRATIONS[2])->down();
        wp12a_migration(WP12A_MIGRATIONS[1])->down();

        expect(fn () => wp12a_migration(WP12A_MIGRATIONS[0])->down())->toThrow(RuntimeException::class, $booking->id);
        expect(Schema::hasColumn('bookings', 'refund_bp'))->toBeTrue();

        wp12a_write($booking, ['refund_settled_at' => '2027-01-11 10:00+00']);
        wp12a_migration(WP12A_MIGRATIONS[0])->down();
        expect(Schema::hasColumn('bookings', 'refund_bp'))->toBeFalse();
    });
});
