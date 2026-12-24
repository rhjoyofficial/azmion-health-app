<?php

declare(strict_types=1);

use App\Core\Database\RowVersion;
use App\Core\Ids\SystemActor;
use App\Models\User;
use App\Modules\Accounts\Models\ConsentDocument;
use App\Modules\Booking\Models\Booking;
use App\Modules\Doctors\Models\Speciality;
use Database\Factories\Doctors\DoctorCredentialFactory;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Symfony\Component\Console\Output\ConsoleOutput;

/*
 * The database rules of WP-11's six migrations (plan-WP-11 decisions 3, 7 to 11, 15 to 17, 24, 26, 30 to 34, 40 to 43,
 * 45, 49, 50; Proof "Schema guards"). Raw SQL, each rule refused and its allowed case. A value breaks exactly one rule
 * (PostgreSQL names the CHECK that sorts first, CLAUDE.md).
 *
 * A door (decision 49) is a transaction-local flag: wp11SchemaDoor() opens it, runs the write and closes it again, as
 * the one class that owns the flag does. The last test of the doors uses a second connection and real transactions.
 */

/** Oldest first; a rollback takes them from the end. */
const WP11_SCHEMA_MIGRATIONS = [
    '2026_12_22_011000_extend_doctor_tables',
    '2026_12_22_011010_extend_credential_tables',
    '2026_12_22_011020_create_fee_offers_and_fee_guard',
    '2026_12_22_011030_extend_schedule_tables',
    '2026_12_22_011040_extend_roster_tables',
    '2026_12_22_011050_create_duty_shift_swap_requests',
];

const WP11_SCHEMA_EVIDENCE = ['doctor_approval_reviews', 'doctor_status_history', 'doctor_consent_records', 'duty_status_events'];

function wp11SchemaUser(string $kind = 'staff'): string
{
    return (string) User::factory()->kind($kind)->create()->id;
}

/** An approved sample doctor, not bookable, with no credential; $values over that. */
function wp11SchemaDoctor(array $values = []): string
{
    return (string) DB::table('doctors')->insertGetId([
        'user_id' => $values['user_id'] ?? wp11SchemaUser('doctor'), 'full_name' => 'Dr. Schema',
        'bmdc_number' => 'SAMPLE-'.Str::upper(Str::random(10)), 'sex' => 'female', 'languages' => '{bn}',
        'status' => 'approved', 'is_sample' => true,
        // Whoever applied, or was refused after applying, has the day of it (R10 L4).
        ...(in_array($values['status'] ?? null, ['applied', 'rejected'], true) ? ['submitted_at' => '2026-12-01 00:00+00'] : []), ...$values,
    ]);
}

function wp11SchemaCredential(string $doctorId, array $values = []): string
{
    return (string) DB::table('doctor_credentials')->insertGetId([
        'doctor_id' => $doctorId, 'type' => 'bmdc_registration', 'issued_on' => '2020-01-01', 'expires_on' => '2030-12-31',
        'file_id' => DoctorCredentialFactory::sampleFileId(), 'status' => 'verified', 'verified_by' => SystemActor::ID, 'verified_at' => DB::raw('now()'),
        'check_note' => 'checked', ...$values,
    ]);
}

/** A bookable doctor, made the way the database allows: approved, verified registration, then bookable. */
function wp11SchemaBookable(): string
{
    $doctorId = wp11SchemaDoctor();
    wp11SchemaCredential($doctorId);
    DB::table('doctors')->where('id', $doctorId)->update(['is_bookable' => true]);

    return $doctorId;
}

/** @return array{0: bool, 1: string|null} [is_bookable, credentials_valid_until] */
function wp11SchemaBookability(string $doctorId): array
{
    $row = DB::table('doctors')->where('id', $doctorId)->first(['is_bookable', 'credentials_valid_until']);

    return [$row->is_bookable, $row->credentials_valid_until];
}

function wp11SchemaSpeciality(): string
{
    return (string) Speciality::factory()->create()->id;
}

function wp11SchemaSlot(string $doctorId, array $values = []): string
{
    return (string) DB::table('slots')->insertGetId([
        'doctor_id' => $doctorId, 'speciality_id' => $values['speciality_id'] ?? wp11SchemaSpeciality(),
        'starts_at' => '2027-03-01 09:00+00', 'ends_at' => '2027-03-01 09:30+00', 'modes' => '{video}', 'status' => 'open', ...$values,
    ]);
}

function wp11SchemaHeld(string $doctorId, array $values = []): string
{
    return wp11SchemaSlot($doctorId, ['status' => 'held', 'hold_expires_at' => '2027-03-01 08:00+00', ...$values]);
}

/** A booked slot whose booking has the status $booking. */
function wp11SchemaBooked(string $doctorId, string $booking = 'cancelled'): string
{
    $slotId = wp11SchemaSlot($doctorId);
    $bookingId = Booking::factory()->create(['slot_id' => $slotId, 'status' => $booking])->id;
    DB::table('slots')->where('id', $slotId)->update(['status' => 'booked', 'booking_id' => $bookingId]);

    return $slotId;
}

/** A weekly Monday block of 15-minute consults, in the columns both schemas have. */
function wp11SchemaBlock(string $doctorId, string $from, string $to): string
{
    return (string) DB::table('schedule_templates')->insertGetId([
        'doctor_id' => $doctorId, 'weekday' => 1, 'start_time' => $from, 'end_time' => $to, 'slot_minutes' => 15, 'modes' => '{video}', 'valid_from' => '2027-01-01',
    ]);
}

function wp11SchemaSlotStatus(string $slotId): string
{
    return (string) DB::table('slots')->where('id', $slotId)->value('status');
}

/** A draft shift, 1 March 2027 09:00 to 13:00 UTC. The two actors are named beforehand (R10 L11), where the schema has them. */
function wp11SchemaShift(array $values = []): string
{
    return (string) DB::table('duty_shifts')->insertGetId([
        'kind' => 'instant_gp', 'starts_at' => '2027-03-01 09:00+00', 'ends_at' => '2027-03-01 13:00+00',
        'rate_setting_key' => 'shifts.rate.instant_gp_hour_taka', 'status' => 'planned', 'created_by' => SystemActor::ID,
        ...(Schema::hasColumn('duty_shifts', 'published_by') ? ['published_by' => SystemActor::ID, 'cancelled_by' => SystemActor::ID] : []), ...$values,
    ]);
}

function wp11SchemaSeat(string $shiftId, string $doctorId, string $role = 'duty_doctor'): string
{
    return (string) DB::table('duty_shift_members')->insertGetId([
        'duty_shift_id' => $shiftId, 'doctor_id' => $doctorId, 'role' => $role, 'availability' => 'off',
    ]);
}

/** A published shift with $doctorId on duty and another doctor as the supervisor. */
function wp11SchemaLiveShift(string $doctorId): string
{
    $shiftId = wp11SchemaShift();
    wp11SchemaSeat($shiftId, $doctorId);
    wp11SchemaSeat($shiftId, wp11SchemaDoctor(), 'supervisor');
    DB::table('duty_shifts')->where('id', $shiftId)->update(['published_at' => DB::raw('now()'), 'published_by' => SystemActor::ID]);

    return $shiftId;
}

/** A 500 taka video fee that has started long ago. */
function wp11SchemaFee(array $values = []): string
{
    return (string) DB::table('fee_schedules')->insertGetId([
        'speciality_id' => $values['speciality_id'] ?? wp11SchemaSpeciality(), 'booking_kind' => 'scheduled', 'mode' => 'video',
        'fee_taka' => 500, 'valid_from' => '2026-01-01 00:00+00', 'created_by' => SystemActor::ID, ...$values,
    ]);
}

/** An open offer by the doctor's own login; it is its own thread, or it stays with the speciality of the thread it is given. */
function wp11SchemaOffer(string $doctorId, array $values = []): string
{
    $id = (string) Str::uuid7();
    DB::table('doctor_fee_offers')->insert([
        'id' => $id, 'doctor_id' => $doctorId, 'mode' => 'video',
        'speciality_id' => $values['speciality_id'] ?? DB::table('doctor_fee_offers')->where('id', $values['thread_id'] ?? $id)->value('speciality_id') ?? wp11SchemaSpeciality(),
        'thread_id' => $id, 'made_by_side' => 'doctor', 'made_by' => DB::table('doctors')->where('id', $doctorId)->value('user_id'), 'fee_taka' => 700, ...$values,
    ]);

    return $id;
}

/** What an answer writes. */
function wp11SchemaAnswer(string $status, array $values = []): array
{
    return ['status' => $status, 'answered_by' => SystemActor::ID, 'answered_at' => DB::raw('now()'), ...$values];
}

/** An accepted offer whose fee starts in ten days. @return array{0: string, 1: string} [offer, fee] */
function wp11SchemaAcceptedOffer(string $doctorId): array
{
    $terms = ['speciality_id' => wp11SchemaSpeciality(), 'fee_taka' => 700];
    $feeId = wp11SchemaFee(['doctor_id' => $doctorId, 'valid_from' => DB::raw("now() + interval '10 days'"), ...$terms]);

    return [wp11SchemaOffer($doctorId, wp11SchemaAnswer('accepted', ['applies_from' => '2027-02-01', 'fee_schedule_id' => $feeId, ...$terms])), $feeId];
}

/** Runs $write with the flag open for its own time only. */
function wp11SchemaDoor(string $flag, string $value, Closure $write): void
{
    DB::transaction(function () use ($flag, $value, $write): void {
        DB::select('SELECT set_config(?, ?, true)', ["dorodi.{$flag}", $value]);
        $write();
        DB::select('SELECT set_config(?, ?, true)', ["dorodi.{$flag}", '']);
    });
}

/** One row of an evidence table for this doctor. */
function wp11SchemaEvidence(string $table, string $doctorId): string
{
    return (string) match ($table) {
        'doctor_approval_reviews' => DB::table($table)->insertGetId([
            'doctor_id' => $doctorId, 'reviewer_id' => SystemActor::ID, 'checklist' => '{}', 'decision' => 'approve', 'decided_at' => DB::raw('now()'),
        ]),
        'doctor_status_history' => DB::table($table)->insertGetId([
            'doctor_id' => $doctorId, 'from_status' => 'applied', 'to_status' => 'approved', 'changed_by' => SystemActor::ID, 'changed_at' => DB::raw('now()'),
        ]),
        'doctor_consent_records' => DB::table($table)->insertGetId(wp11SchemaConsent($doctorId)),
        'duty_status_events' => DB::table($table)->insertGetId([
            'duty_shift_member_id' => wp11SchemaSeat(wp11SchemaShift(), $doctorId), 'from_status' => 'off', 'to_status' => 'available',
            'changed_by' => SystemActor::ID, 'changed_at' => DB::raw('now()'),
        ]),
    };
}

/** @return array<string, mixed> */
function wp11SchemaConsent(string $doctorId, array $values = []): array
{
    return [
        'doctor_id' => $doctorId, 'consent_document_id' => ConsentDocument::factory()->create()->id, 'action' => 'given',
        'method' => 'in_app_tick', 'given_by_user_id' => SystemActor::ID, 'recorded_at' => DB::raw('now()'), ...$values,
    ];
}

/** An open give-up request on a seat; it names no colleague. */
function wp11SchemaSwap(string $shiftId, ?string $seatId, array $values = []): string
{
    return (string) DB::table('duty_shift_swap_requests')->insertGetId([
        'duty_shift_id' => $shiftId, 'duty_shift_member_id' => $seatId, 'requested_by' => SystemActor::ID, 'kind' => 'give_up',
        'status' => 'open', ...$values,
    ]);
}

/** @return list<string> triggers of the table that fire before a row UPDATE, in the order they fire */
function wp11SchemaBeforeUpdate(string $table): array
{
    return array_column(DB::select(
        'SELECT tgname FROM pg_trigger WHERE tgrelid = ?::regclass AND NOT tgisinternal AND (tgtype & 19) = 19 ORDER BY tgname COLLATE "C"',
        [$table],
    ), 'tgname');
}

function wp11SchemaMigration(int $index): object
{
    return require database_path('migrations/'.WP11_SCHEMA_MIGRATIONS[$index].'.php');
}

/**
 * Takes the six migrations down inside this test's transaction (rolled back with it).
 *
 * @return object{text: string} the terminal: what the way up writes to it afterwards
 */
function wp11SchemaAllDown(): object
{
    $terminal = new class extends ConsoleOutput
    {
        public string $text = '';

        protected function doWrite(string $message, bool $newline): void
        {
            $this->text .= $message.($newline ? "\n" : '');
        }
    };
    app()->instance(ConsoleOutput::class, $terminal);
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
    foreach (array_reverse(array_keys(WP11_SCHEMA_MIGRATIONS)) as $index) {
        wp11SchemaMigration($index)->down();
    }

    return $terminal;
}

function wp11SchemaAllUp(): void
{
    foreach (array_keys(WP11_SCHEMA_MIGRATIONS) as $index) {
        wp11SchemaMigration($index)->up();
    }
}

describe('doctors', function (): void {
    it('keeps one working doctor per BMDC number, however it is typed, and any number of applications', function (): void {
        $first = wp11SchemaDoctor(['bmdc_number' => 'SAMPLE-A-12345']);

        expect(DB::table('doctors')->where('id', $first)->value('bmdc_number_key'))->toBe('SAMPLEA12345');
        schemaRefuses(fn () => wp11SchemaDoctor(['bmdc_number' => 'SAMPLE-a 12345']), 'doctors_bmdc_number_key_unique');
        schemaRefuses(fn () => wp11SchemaDoctor(['bmdc_number' => 'SAMPLE-A12345', 'status' => 'suspended']), 'doctors_bmdc_number_key_unique');
        // Any number of applications may carry it, and only one of them can be approved.
        schemaAccepts(fn () => wp11SchemaDoctor(['bmdc_number' => 'SAMPLE-A12345', 'status' => 'applied']));
        $application = wp11SchemaDoctor(['bmdc_number' => 'SAMPLE-A-12345', 'status' => 'under_review']);
        schemaRefuses(fn () => DB::table('doctors')->where('id', $application)->update(['status' => 'approved']), 'doctors_bmdc_number_key_unique');
        // A doctor who left frees the number.
        DB::table('doctors')->where('id', $first)->update(['status' => 'left']);
        schemaAccepts(fn () => DB::table('doctors')->where('id', $application)->update(['status' => 'approved']));
    });

    it('lets only an approved, visible, dated and not erased doctor be bookable', function (array $values): void {
        $doctorId = wp11SchemaBookable();

        schemaRefuses(fn () => DB::table('doctors')->where('id', $doctorId)->update($values), 'doctors_bookable_floor_check');
        schemaAccepts(fn () => DB::table('doctors')->where('id', $doctorId)->update([...$values, 'is_bookable' => false]));
    })->with([
        'suspended' => [['status' => 'suspended']],
        'hidden' => [['is_hidden' => true]],
        'undated' => [['credentials_valid_until' => null]],
        'erased' => [['status' => 'left', 'erased_at' => '2027-01-01 00:00+00']],
    ]);

    it('knows the eight statuses and no other', function (): void {
        foreach (['draft', 'applied', 'under_review', 'changes_requested', 'approved', 'rejected', 'suspended', 'left'] as $status) {
            wp11SchemaDoctor(['status' => $status]);
        }
        schemaRefuses(fn () => wp11SchemaDoctor(['status' => 'retired']), 'doctors_status_check');
    });

    it('marks as erased only a doctor who does not work here', function (): void {
        $erased = ['erased_at' => '2027-01-01 00:00+00'];

        foreach (['applied', 'under_review', 'approved', 'suspended'] as $status) {
            schemaRefuses(fn () => wp11SchemaDoctor(['status' => $status, ...$erased]), 'doctors_erased_status_check');
        }
        foreach (['draft', 'changes_requested', 'rejected', 'left'] as $status) {
            schemaAccepts(fn () => wp11SchemaDoctor(['status' => $status, ...$erased]));
        }
    });

    it('takes a retention override only on a rejected row, and a date only with its actor and reason', function (): void {
        $rejected = ['status' => 'rejected'];
        $full = ['erase_after' => '2027-06-01 00:00+00', 'retention_override_by' => SystemActor::ID, 'retention_override_reason' => 'asked by phone'];

        schemaRefuses(fn () => wp11SchemaDoctor([...$rejected, ...$full, 'retention_override_by' => null]), 'doctors_retention_override_actor_check');
        schemaRefuses(fn () => wp11SchemaDoctor([...$rejected, ...$full, 'retention_override_reason' => null]), 'doctors_retention_override_actor_check');
        schemaRefuses(fn () => wp11SchemaDoctor([...$rejected, 'reapply_allowed_from' => '2027-06-01 00:00+00']), 'doctors_retention_override_actor_check');
        schemaAccepts(fn () => wp11SchemaDoctor([...$rejected, ...$full, 'reapply_allowed_from' => '2027-02-01 00:00+00']));
        schemaAccepts(fn () => wp11SchemaDoctor($rejected));

        foreach ([
            $full,
            ['reapply_allowed_from' => '2027-06-01 00:00+00', 'retention_override_by' => SystemActor::ID, 'retention_override_reason' => 'x'],
            ['retention_override_by' => SystemActor::ID],
            ['retention_override_reason' => 'x'],
        ] as $values) {
            schemaRefuses(fn () => wp11SchemaDoctor(['status' => 'applied', ...$values]), 'doctors_retention_override_status_check');
        }
        // So a new application must clear it in the same statement.
        $doctorId = wp11SchemaDoctor([...$rejected, ...$full]);
        schemaRefuses(fn () => DB::table('doctors')->where('id', $doctorId)->update(['status' => 'applied']), 'doctors_retention_override_status_check');
        schemaAccepts(fn () => DB::table('doctors')->where('id', $doctorId)
            ->update(['status' => 'applied', 'erase_after' => null, 'retention_override_by' => null, 'retention_override_reason' => null]));
    });

    it('takes only a number it can compare: Latin letters and digits', function (string $number): void {
        schemaRefuses(fn () => wp11SchemaDoctor(['bmdc_number' => $number, 'is_sample' => false]), 'doctors_bmdc_number_check');
    })->with([
        'Bangla digits' => ['১২৩৪৫'], 'a letter and Bangla digits' => ['A-১২৩৪৫'], 'dashes' => ['---'], 'nothing' => [''], 'two lines' => ["A-1\nA-2"],
    ]);

    it('takes the ways a real number is written', function (string $number): void {
        schemaAccepts(fn () => wp11SchemaDoctor(['bmdc_number' => $number, 'is_sample' => false]));
    })->with(['A-12345', 'a 12345', '12345', 'A/12.345']);

    it('has the day of an application that waits', function (): void {
        schemaRefuses(fn () => wp11SchemaDoctor(['status' => 'applied', 'submitted_at' => null]), 'doctors_applied_submitted_check');
        $draft = wp11SchemaDoctor(['status' => 'draft']);
        schemaRefuses(fn () => DB::table('doctors')->where('id', $draft)->update(['status' => 'applied']), 'doctors_applied_submitted_check');
        schemaAccepts(fn () => DB::table('doctors')->where('id', $draft)->update(['status' => 'applied', 'submitted_at' => DB::raw('now()')]));
    });

    it('keeps the time and the actor of a recovery mark together', function (string $time, string $actor, string $constraint): void {
        $doctorId = wp11SchemaDoctor();
        $write = fn (array $values): int => DB::table('doctors')->where('id', $doctorId)->update($values);

        schemaRefuses(fn () => $write([$time => DB::raw('now()')]), $constraint);
        schemaRefuses(fn () => $write([$actor => SystemActor::ID]), $constraint);
        schemaAccepts(fn () => $write([$time => DB::raw('now()'), $actor => SystemActor::ID]));
        schemaAccepts(fn () => $write([$time => null, $actor => null]));
    })->with([
        'phone' => ['phone_changed_at', 'phone_changed_by', 'doctors_phone_changed_pair_check'],
        'second step' => ['second_step_reset_at', 'second_step_reset_by', 'doctors_second_step_reset_pair_check'],
    ]);

    it('freezes a tombstone, and lets what hangs on it go', function (): void {
        [$photo, $waiting] = [DoctorCredentialFactory::sampleFileId(), DoctorCredentialFactory::sampleFileId()];
        $doctorId = wp11SchemaDoctor(['status' => 'rejected', 'photo_file_id' => $photo, 'pending_photo_file_id' => $waiting]);
        wp11SchemaCredential($doctorId);
        $doctor = DB::table('doctors')->where('id', $doctorId);
        // The erasure itself: one UPDATE of a row that is not erased yet.
        schemaAccepts(fn () => $doctor->clone()->update(['full_name' => 'Erased', 'erased_at' => DB::raw('now()')]));

        foreach ([
            ['erased_at' => null], ['full_name' => 'Dr. Back'], ['status' => 'left'], ['is_hidden' => true], ['submitted_at' => null],
            ['credentials_valid_until' => '2031-01-01'], ['photo_file_id' => $waiting], ['pending_photo_file_id' => $photo],
        ] as $values) {
            schemaRefuses(fn () => $doctor->clone()->update($values), 'is erased: this UPDATE is refused');
        }
        // The row lock, the documents and the pictures.
        schemaAccepts(fn () => $doctor->clone()->update(['updated_at' => DB::raw('updated_at')]));
        schemaAccepts(fn () => DB::table('doctor_credentials')->where('doctor_id', $doctorId)->delete());
        schemaAccepts(fn () => DB::table('files')->whereIn('id', [$photo, $waiting])->delete());
        expect($doctor->clone()->first(['credentials_valid_until', 'photo_file_id', 'pending_photo_file_id', 'full_name']))
            ->toEqual((object) ['credentials_valid_until' => null, 'photo_file_id' => null, 'pending_photo_file_id' => null, 'full_name' => 'Erased']);
    });

    it('drops only the reference when a waiting photo file goes', function (): void {
        $fileId = DoctorCredentialFactory::sampleFileId();
        $doctorId = wp11SchemaDoctor(['pending_photo_file_id' => $fileId, 'pending_submitted_at' => DB::raw('now()')]);

        DB::table('files')->where('id', $fileId)->delete();

        expect(DB::table('doctors')->where('id', $doctorId)->first(['pending_photo_file_id'])->pending_photo_file_id)->toBeNull();
    });

    it('gives a calendar row that goes with its doctor and starts at zero', function (): void {
        $doctorId = wp11SchemaDoctor();
        DB::table('doctor_calendars')->insert(['doctor_id' => $doctorId]);
        $row = DB::table('doctor_calendars')->where('doctor_id', $doctorId)->sole();

        expect([$row->version, $row->lock_seq, $row->generated_through, $row->reconciled_at])->toBe([0, 0, null, null]);
        schemaRefuses(fn () => DB::table('doctor_calendars')->insert(['doctor_id' => $doctorId]), 'doctor_calendars_pkey');

        DB::table('doctors')->where('id', $doctorId)->delete();
        expect(DB::table('doctor_calendars')->where('doctor_id', $doctorId)->exists())->toBeFalse();
    });
});

describe('the evidence tables', function (): void {
    it('refuse UPDATE, DELETE and TRUNCATE', function (string $table): void {
        $id = wp11SchemaEvidence($table, wp11SchemaDoctor());

        schemaRefuses(fn () => DB::table($table)->where('id', $id)->update(['created_at' => DB::raw("now() + interval '1 day'")]), "append-only table {$table}: UPDATE refused");
        schemaRefuses(fn () => DB::table($table)->where('id', $id)->delete(), "append-only table {$table}: DELETE refused");
        schemaRefuses(fn () => DB::statement("TRUNCATE {$table}"), "append-only table {$table}: TRUNCATE refused");
    })->with(WP11_SCHEMA_EVIDENCE);

    it('let the sample reset delete the rows of a sample doctor, and nothing else', function (string $table): void {
        $sample = wp11SchemaEvidence($table, wp11SchemaDoctor());
        $real = wp11SchemaEvidence($table, wp11SchemaDoctor(['is_sample' => false]));
        $delete = fn (string $id): int => DB::table($table)->where('id', $id)->delete();

        schemaRefuses(fn () => wp11SchemaDoor('sample_reset', 'on', fn () => $delete($real)), "append-only table {$table}: DELETE refused");
        schemaRefuses(fn () => wp11SchemaDoor('sample_reset', 'yes', fn () => $delete($sample)), "append-only table {$table}: DELETE refused");
        schemaRefuses(fn () => wp11SchemaDoor('sample_reset', 'on', fn () => DB::table($table)->where('id', $sample)
            ->update(['created_at' => DB::raw("now() + interval '1 day'")])), "append-only table {$table}: UPDATE refused");
        schemaRefuses(fn () => wp11SchemaDoor('sample_reset', 'on', fn () => DB::statement("TRUNCATE {$table}")), "append-only table {$table}: TRUNCATE refused");
        schemaAccepts(fn () => wp11SchemaDoor('sample_reset', 'on', fn () => expect($delete($sample))->toBe(1)));
        // Closed again right after.
        $next = wp11SchemaEvidence($table, wp11SchemaDoctor());
        schemaRefuses(fn () => $delete($next), "append-only table {$table}: DELETE refused");
    })->with(WP11_SCHEMA_EVIDENCE);

    it('stay shut for the erasure door and the "left" door', function (string $table): void {
        $doctorId = wp11SchemaDoctor(['status' => 'left', 'erased_at' => '2027-01-01 00:00+00']);
        $id = wp11SchemaEvidence($table, $doctorId);

        foreach (['doctor_erase', 'doctor_left'] as $flag) {
            schemaRefuses(fn () => wp11SchemaDoor($flag, $doctorId, fn () => DB::table($table)->where('id', $id)->delete()), "append-only table {$table}: DELETE refused");
        }
    })->with(WP11_SCHEMA_EVIDENCE);

    it('know only the words of the two status lists', function (string $table, string $column, string $word): void {
        $id = wp11SchemaEvidence($table, wp11SchemaDoctor());
        $row = array_diff_key((array) DB::table($table)->where('id', $id)->first(), ['id' => true]);

        schemaRefuses(fn () => DB::table($table)->insert([...$row, $column => $word]), "{$table}_{$column}_check");
        schemaAccepts(fn () => DB::table($table)->insert([...$row, 'from_status' => null]));
    })->with([
        ['doctor_status_history', 'from_status', 'aproved'], ['doctor_status_history', 'to_status', 'available'],
        ['duty_status_events', 'from_status', 'approved'], ['duty_status_events', 'to_status', 'on duty'],
    ]);

    it('hold a consent that was given or withdrawn by a tick in the app, and nothing else', function (): void {
        $doctorId = wp11SchemaDoctor();
        $insert = fn (array $values): bool => DB::table('doctor_consent_records')->insert(wp11SchemaConsent($doctorId, $values));

        schemaRefuses(fn () => $insert(['action' => 'seen']), 'doctor_consent_records_action_check');
        schemaRefuses(fn () => $insert(['method' => 'phone']), 'doctor_consent_records_method_check');
        schemaAccepts(fn () => $insert(['action' => 'withdrawn']));
    });
});

describe('doctor_document_types', function (): void {
    it('starts with the six types of the plan, five of them required', function (): void {
        $types = DB::table('doctor_document_types')->orderBy('sort')->get()->keyBy('code');

        expect($types->keys()->all())->toBe(['bmdc_registration', 'degree_certificate', 'nid', 'specialist_certificate', 'background', 'other'])
            ->and($types->where('is_required', true)->keys()->all())->toBe(['bmdc_registration', 'degree_certificate', 'nid', 'specialist_certificate', 'background'])
            ->and($types->where('required_when', 'non_gp_speciality')->keys()->all())->toBe(['specialist_certificate'])
            ->and($types->where('is_system', true)->keys()->all())->toBe(['bmdc_registration'])
            ->and($types->every(fn (object $type): bool => $type->is_active))->toBeTrue()
            ->and($types->pluck('accepts')->unique()->all())->toBe(['{image/jpeg,image/png,application/pdf}'])
            ->and($types['nid']->has_number)->toBeFalse();
    });

    it('refuses what would loosen a rule', function (string $code, array $values, string $constraint): void {
        schemaRefuses(fn () => DB::table('doctor_document_types')->where('code', $code)->update($values), $constraint);
    })->with([
        'a number on the NID' => ['nid', ['has_number' => true], 'doctor_document_types_nid_number_check'],
        'an optional registration' => ['bmdc_registration', ['is_required' => false], 'doctor_document_types_registration_check'],
        'a registration switched off' => ['bmdc_registration', ['is_active' => false], 'doctor_document_types_registration_check'],
        'a registration for specialists only' => ['bmdc_registration', ['required_when' => 'non_gp_speciality'], 'doctor_document_types_registration_check'],
        'no format' => ['other', ['accepts' => '{}'], 'doctor_document_types_accepts_check'],
        'a fourth format' => ['other', ['accepts' => '{image/png,image/heic}'], 'doctor_document_types_accepts_check'],
        'an unknown moment' => ['other', ['required_when' => 'sometimes'], 'doctor_document_types_required_when_check'],
        'a registration with no end date' => ['bmdc_registration', ['has_expiry' => false], 'doctor_document_types_registration_check'],
        'a blank Bangla name' => ['other', ['name_bn' => ' '], 'doctor_document_types_names_check'],
        'a blank English name' => ['other', ['name_en' => ''], 'doctor_document_types_names_check'],
    ]);

    it('takes a new type with a slug nobody has', function (string $code, string $constraint): void {
        schemaRefuses(fn () => DB::table('doctor_document_types')->insert([
            'code' => $code, 'name_bn' => 'x', 'name_en' => 'x', 'is_required' => false, 'accepts' => '{image/png}', 'sort' => 9,
        ]), $constraint);
    })->with([
        'no slug' => ['Other Paper', 'doctor_document_types_code_check'],
        'a code twice' => ['nid', 'doctor_document_types_code_unique'],
    ]);

    it('keeps every type and its code, used or not', function (): void {
        $type = fn (string $code) => DB::table('doctor_document_types')->where('code', $code);

        schemaRefuses(fn () => $type('bmdc_registration')->delete(), 'never deleted (DELETE)');
        schemaRefuses(fn () => $type('other')->delete(), 'never deleted (DELETE)');
        schemaRefuses(fn () => $type('nid')->update(['code' => 'national-id', 'has_number' => true]), 'its code never changes');
        schemaAccepts(fn () => $type('other')->update(['code' => 'other', 'name_en' => 'Another document']));
    });

    it('lets the other types be changed and new ones be added', function (): void {
        schemaAccepts(fn () => DB::table('doctor_document_types')->where('code', 'degree_certificate')
            ->update(['is_required' => false, 'is_active' => false, 'accepts' => '{image/png}', 'has_number' => true]));
        schemaAccepts(fn () => DB::table('doctor_document_types')->insert([
            'code' => 'training-letter', 'name_bn' => 'x', 'name_en' => 'Training letter', 'is_required' => false, 'accepts' => '{application/pdf}', 'sort' => 7,
        ]));
    });

    it('is the list a credential type comes from, and a type in use stays', function (): void {
        $doctorId = wp11SchemaDoctor();

        schemaRefuses(fn () => wp11SchemaCredential($doctorId, ['type' => 'passport']), 'doctor_credentials_type_foreign');
        wp11SchemaCredential($doctorId, ['type' => 'background', 'status' => 'pending']);
        schemaRefuses(fn () => DB::table('doctor_document_types')->where('code', 'background')->update(['code' => 'cv']), 'its code never changes');
        schemaRefuses(fn () => DB::table('doctor_document_types')->where('code', 'background')->delete(), 'never deleted');
    });
});

describe('doctor_credentials', function (): void {
    it('refuses an end before the issue, an NID number and a verified registration with no end', function (): void {
        $doctorId = wp11SchemaDoctor();

        schemaRefuses(fn () => wp11SchemaCredential($doctorId, ['type' => 'other', 'issued_on' => '2025-01-02', 'expires_on' => '2025-01-01']), 'doctor_credentials_dates_check');
        schemaAccepts(fn () => wp11SchemaCredential($doctorId, ['type' => 'other', 'issued_on' => '2025-01-01', 'expires_on' => '2025-01-01']));
        schemaRefuses(fn () => wp11SchemaCredential($doctorId, ['type' => 'nid', 'number' => '1234567890']), 'doctor_credentials_nid_number_check');
        schemaAccepts(fn () => wp11SchemaCredential($doctorId, ['type' => 'nid', 'number' => null, 'expires_on' => null]));
        schemaRefuses(fn () => wp11SchemaCredential($doctorId, ['expires_on' => null]), 'doctor_credentials_registration_expiry_check');
        schemaAccepts(fn () => wp11SchemaCredential($doctorId, ['expires_on' => null, 'status' => 'pending']));
    });

    it('says who checked it and when, why it was refused, and ends on a real day', function (): void {
        $doctorId = wp11SchemaDoctor();
        $other = fn (array $values): string => wp11SchemaCredential($doctorId, ['type' => 'other', ...$values]);

        schemaRefuses(fn () => $other(['verified_by' => null]), 'doctor_credentials_verified_by_check');
        schemaRefuses(fn () => $other(['verified_at' => null]), 'doctor_credentials_verified_by_check');
        schemaRefuses(fn () => $other(['status' => 'rejected', 'check_note' => null]), 'doctor_credentials_rejected_note_check');
        schemaRefuses(fn () => $other(['status' => 'rejected', 'check_note' => '  ']), 'doctor_credentials_rejected_note_check');
        schemaRefuses(fn () => $other(['expires_on' => 'infinity']), 'doctor_credentials_expires_on_check');
        $nobody = ['verified_by' => null, 'verified_at' => null, 'check_note' => null];
        $waiting = $other(['status' => 'pending', ...$nobody]);
        schemaRefuses(fn () => DB::table('doctor_credentials')->where('id', $waiting)->update(['replaces_id' => $waiting]), 'doctor_credentials_replaces_other_check');
        schemaAccepts(fn () => $other(['status' => 'expired', ...$nobody]));
        schemaAccepts(fn () => $other(['status' => 'rejected', ...$nobody, 'check_note' => 'the scan is not readable']));
    });

    it('refuses TRUNCATE, which would leave the doctors bookable', function (): void {
        schemaRefuses(fn () => DB::statement('TRUNCATE doctor_credentials CASCADE'), 'append-only table doctor_credentials: TRUNCATE refused');
    });

    it('allows one verified registration and one verified NID per doctor, and several degrees', function (): void {
        $doctorId = wp11SchemaDoctor();
        foreach (['bmdc_registration', 'nid', 'degree_certificate'] as $type) {
            wp11SchemaCredential($doctorId, ['type' => $type]);
        }

        schemaRefuses(fn () => wp11SchemaCredential($doctorId), 'doctor_credentials_one_verified_unique');
        schemaRefuses(fn () => wp11SchemaCredential($doctorId, ['type' => 'nid']), 'doctor_credentials_one_verified_unique');
        schemaAccepts(fn () => wp11SchemaCredential($doctorId, ['type' => 'degree_certificate']));
        schemaAccepts(fn () => wp11SchemaCredential($doctorId, ['status' => 'expired']));
        schemaAccepts(fn () => wp11SchemaCredential(wp11SchemaDoctor()));
    });

    it('renews a credential of the same doctor and type, one waiting renewal at a time', function (): void {
        $doctorId = wp11SchemaDoctor();
        $old = wp11SchemaCredential($doctorId);
        $renewal = ['status' => 'pending', 'replaces_id' => $old];

        schemaRefuses(fn () => wp11SchemaCredential(wp11SchemaDoctor(), $renewal), 'doctor_credentials_replaces_id_foreign');
        schemaRefuses(fn () => wp11SchemaCredential($doctorId, [...$renewal, 'type' => 'other']), 'doctor_credentials_replaces_id_foreign');
        $first = wp11SchemaCredential($doctorId, $renewal);
        schemaRefuses(fn () => wp11SchemaCredential($doctorId, $renewal), 'doctor_credentials_one_pending_renewal_unique');
        DB::table('doctor_credentials')->where('id', $first)->update(['status' => 'rejected']);
        schemaAccepts(fn () => wp11SchemaCredential($doctorId, $renewal));
    });

    it('takes bookability away in the same statement when the verified registration goes', function (Closure $write): void {
        $doctorId = wp11SchemaBookable();
        $credentialId = (string) DB::table('doctor_credentials')->where('doctor_id', $doctorId)->value('id');
        expect(wp11SchemaBookability($doctorId))->toBe([true, '2030-12-31']);

        $write($credentialId);

        expect(wp11SchemaBookability($doctorId))->toBe([false, null]);
    })->with([
        'by its status' => [fn (string $id) => DB::table('doctor_credentials')->where('id', $id)->update(['status' => 'expired'])],
        'by its type' => [fn (string $id) => DB::table('doctor_credentials')->where('id', $id)->update(['type' => 'other'])],
        'by its doctor' => [fn (string $id) => DB::table('doctor_credentials')->where('id', $id)->update(['doctor_id' => wp11SchemaDoctor()])],
        'by a DELETE' => [fn (string $id) => DB::table('doctor_credentials')->where('id', $id)->delete()],
    ]);

    it('copies the end date to the doctor on every path, for the old and the new doctor, and never gives bookability', function (): void {
        $first = wp11SchemaBookable();
        $second = wp11SchemaDoctor();
        $credential = DB::table('doctor_credentials')->where('doctor_id', $first);

        $credential->clone()->update(['expires_on' => '2029-06-30']);
        expect(wp11SchemaBookability($first))->toBe([true, '2029-06-30']);

        $credential->clone()->update(['doctor_id' => $second]);
        expect(wp11SchemaBookability($first))->toBe([false, null])
            ->and(wp11SchemaBookability($second))->toBe([false, '2029-06-30']);

        // The order of a verified renewal: the old one out, the new one in.
        $renewal = wp11SchemaCredential($second, ['status' => 'pending', 'expires_on' => '2035-01-31']);
        DB::table('doctors')->where('id', $second)->update(['is_bookable' => true]);
        DB::table('doctor_credentials')->where('doctor_id', $second)->where('status', 'verified')->update(['status' => 'superseded']);
        expect(wp11SchemaBookability($second))->toBe([false, null]);
        DB::table('doctor_credentials')->where('id', $renewal)->update(['status' => 'verified']);
        expect(wp11SchemaBookability($second))->toBe([false, '2035-01-31']);
    });

    it('leaves the doctor alone when another document changes, and a waiting registration changes nothing', function (): void {
        $doctorId = wp11SchemaBookable();
        $version = DB::table('doctors')->where('id', $doctorId)->value('updated_at');

        wp11SchemaCredential($doctorId, ['type' => 'other']);
        $waiting = wp11SchemaCredential($doctorId, ['status' => 'pending', 'expires_on' => '2040-01-01']);
        DB::table('doctor_credentials')->where('id', $waiting)->update(['status' => 'rejected']);

        expect(wp11SchemaBookability($doctorId))->toBe([true, '2030-12-31'])
            ->and(DB::table('doctors')->where('id', $doctorId)->value('updated_at'))->toBe($version);
    });

    it('keeps the pages of a credential in order, each file once', function (): void {
        $credentialId = wp11SchemaCredential(wp11SchemaDoctor());
        $page = fn (int $sort, ?string $file = null): bool => DB::table('doctor_credential_files')
            ->insert(['credential_id' => $credentialId, 'file_id' => $file ?? DoctorCredentialFactory::sampleFileId(), 'sort' => $sort]);
        $fileId = DoctorCredentialFactory::sampleFileId();
        $page(1, $fileId);

        schemaRefuses(fn () => $page(1), 'doctor_credential_files_credential_id_sort_unique');
        schemaRefuses(fn () => $page(2, $fileId), 'doctor_credential_files_file_id_unique');
        schemaRefuses(fn () => $page(5), 'doctor_credential_files_sort_check');
        schemaRefuses(fn () => $page(0), 'doctor_credential_files_sort_check');
        schemaAccepts(fn () => $page(4));
        schemaRefuses(fn () => DB::table('files')->where('id', $fileId)->delete(), 'doctor_credential_files_file_id_foreign');

        DB::table('doctor_credentials')->where('id', $credentialId)->delete();
        expect(DB::table('doctor_credential_files')->where('credential_id', $credentialId)->exists())->toBeFalse();
    });

    it('counts the sheets of a page file from one up, or not at all', function (): void {
        $credentialId = wp11SchemaCredential(wp11SchemaDoctor());
        $page = fn (int $sort, ?int $count): bool => DB::table('doctor_credential_files')
            ->insert(['credential_id' => $credentialId, 'file_id' => DoctorCredentialFactory::sampleFileId(), 'sort' => $sort, 'page_count' => $count]);

        schemaRefuses(fn () => $page(1, 0), 'doctor_credential_files_page_count_check');
        schemaAccepts(fn () => $page(1, 1));
        schemaAccepts(fn () => $page(2, null));
    });

    it('refuses a review by the doctor, also through a second account on the same phone', function (): void {
        $phone = '+8801711000011';
        $login = User::factory()->kind('doctor')->withPhone($phone)->create();
        $doctorId = wp11SchemaDoctor(['user_id' => $login->id, 'status' => 'under_review']);
        $review = fn (string $reviewer): bool => DB::table('doctor_approval_reviews')->insert([
            'doctor_id' => $doctorId, 'reviewer_id' => $reviewer, 'checklist' => '{}', 'decision' => 'approve', 'decided_at' => DB::raw('now()'),
        ]);

        schemaRefuses(fn () => $review($login->id), 'a doctor cannot review their own application');
        $samePhone = User::factory()->kind('staff')->withPhone($phone)->create();
        schemaRefuses(fn () => $review($samePhone->id), 'a doctor cannot review their own application');
        schemaAccepts(fn () => $review(User::factory()->kind('staff')->withPhone('+8801711000012')->create()->id));
        // The doctor's own login is refused by itself, not only through the phone.
        $noPhone = wp11SchemaUser('doctor');
        schemaRefuses(fn () => DB::table('doctor_approval_reviews')->insert([
            'doctor_id' => wp11SchemaDoctor(['user_id' => $noPhone, 'status' => 'under_review']), 'reviewer_id' => $noPhone, 'checklist' => '{}',
            'decision' => 'approve', 'decided_at' => DB::raw('now()'),
        ]), 'a doctor cannot review their own application');
        // No phone on either side is not "the same phone".
        schemaAccepts(fn () => DB::table('doctor_approval_reviews')->insert([
            'doctor_id' => wp11SchemaDoctor(), 'reviewer_id' => wp11SchemaUser(), 'checklist' => '{}', 'decision' => 'approve', 'decided_at' => DB::raw('now()'),
        ]));
    });
});

describe('doctor_fee_offers', function (): void {
    it('refuses values outside its rules', function (array $values, string $constraint): void {
        $doctorId = wp11SchemaDoctor();

        schemaRefuses(fn () => wp11SchemaOffer($doctorId, $values), $constraint);
    })->with([
        'another kind' => [['booking_kind' => 'instant'], 'doctor_fee_offers_booking_kind_check'],
        'another mode' => [['mode' => 'chat'], 'doctor_fee_offers_mode_check'],
        'a third side' => [['made_by_side' => 'patient'], 'doctor_fee_offers_made_by_side_check'],
        'no amount' => [['fee_taka' => 0], 'doctor_fee_offers_fee_taka_check'],
        'an unknown status' => [['status' => 'paused'], 'doctor_fee_offers_status_check'],
        'an answer by nobody' => [['status' => 'countered', 'answered_at' => '2027-01-01 00:00+00'], 'doctor_fee_offers_answered_check'],
        'an answer at no time' => [['status' => 'countered', 'answered_by' => SystemActor::ID], 'doctor_fee_offers_answered_check'],
        'an admin declines with no reason' => [['status' => 'declined', 'answered_by' => SystemActor::ID, 'answered_at' => '2027-01-01 00:00+00'], 'doctor_fee_offers_declined_reason_check'],
        'a note of 501 characters' => [['note' => str_repeat('x', 501)], 'doctor_fee_offers_note_check'],
        'a reason of 501 characters' => [['status' => 'withdrawn', 'answer_reason' => str_repeat('x', 501)], 'doctor_fee_offers_answer_reason_check'],
        'a withdrawal mark on an open offer' => [['fee_withdrawn_at' => '2027-01-01 00:00+00', 'fee_withdrawn_by' => SystemActor::ID], 'doctor_fee_offers_fee_only_accepted_check'],
    ]);

    it('lets a doctor decline with no reason and an admin with one', function (): void {
        schemaAccepts(fn () => wp11SchemaOffer(wp11SchemaDoctor(), wp11SchemaAnswer('declined', ['made_by_side' => 'admin'])));
        schemaAccepts(fn () => wp11SchemaOffer(wp11SchemaDoctor(), wp11SchemaAnswer('declined', ['answer_reason' => 'too high'])));
    });

    it('accepts only with a day and exactly one of a fee or a withdrawal mark', function (): void {
        $doctorId = wp11SchemaDoctor();
        $terms = ['speciality_id' => wp11SchemaSpeciality(), 'fee_taka' => 700];
        $feeId = wp11SchemaFee(['doctor_id' => $doctorId, ...$terms]);
        $mark = ['fee_withdrawn_at' => '2027-01-01 00:00+00', 'fee_withdrawn_by' => SystemActor::ID];
        $accepted = fn (array $values): string => wp11SchemaOffer($doctorId, wp11SchemaAnswer('accepted', ['applies_from' => '2027-02-01', ...$terms, ...$values]));

        schemaRefuses(fn () => $accepted(['applies_from' => null, 'fee_schedule_id' => $feeId]), 'doctor_fee_offers_accepted_check');
        schemaRefuses(fn () => $accepted([]), 'doctor_fee_offers_accepted_check');
        schemaRefuses(fn () => $accepted(['fee_schedule_id' => $feeId, ...$mark]), 'doctor_fee_offers_accepted_check');
        schemaRefuses(fn () => $accepted([...$mark, 'fee_withdrawn_by' => null]), 'doctor_fee_offers_withdrawn_pair_check');
        schemaAccepts(fn () => $accepted(['fee_schedule_id' => $feeId]));
        schemaAccepts(fn () => $accepted($mark));
    });

    it('keeps one open offer per doctor', function (): void {
        $doctorId = wp11SchemaDoctor();
        $offerId = wp11SchemaOffer($doctorId);

        schemaRefuses(fn () => wp11SchemaOffer($doctorId), 'doctor_fee_offers_one_open_unique');
        schemaAccepts(fn () => wp11SchemaOffer(wp11SchemaDoctor()));
        DB::table('doctor_fee_offers')->where('id', $offerId)->update(wp11SchemaAnswer('countered'));
        schemaAccepts(fn () => wp11SchemaOffer($doctorId, ['thread_id' => $offerId, 'made_by_side' => 'admin']));
    });

    it('takes an answer on an open row and nothing else', function (): void {
        $doctorId = wp11SchemaDoctor();
        $offerId = wp11SchemaOffer($doctorId);
        $offer = DB::table('doctor_fee_offers')->where('id', $offerId);
        $other = wp11SchemaOffer(wp11SchemaDoctor());

        foreach ([
            ['fee_taka' => 701], ['mode' => 'audio'], ['speciality_id' => wp11SchemaSpeciality()], ['note' => 'later'],
            ['made_by_side' => 'admin'], ['made_by' => wp11SchemaUser()], ['doctor_id' => wp11SchemaDoctor()], ['thread_id' => $other],
            ['booking_kind' => 'instant'], ['created_at' => '2026-01-01 00:00+00'],
        ] as $values) {
            schemaRefuses(fn () => $offer->clone()->update($values), 'is frozen: this UPDATE is refused');
        }
        // The row lock of the Actions.
        schemaAccepts(fn () => $offer->clone()->update(['updated_at' => DB::raw('updated_at')]));
        $offer->clone()->update(['applies_from' => '2027-02-01']);
        schemaRefuses(fn () => $offer->clone()->update(['applies_from' => '2027-03-01']), 'is frozen: this UPDATE is refused');
        $fee = ['doctor_id' => $doctorId, 'speciality_id' => $offer->clone()->value('speciality_id'), 'fee_taka' => 700];
        schemaAccepts(fn () => $offer->clone()->update(wp11SchemaAnswer('accepted', ['fee_schedule_id' => wp11SchemaFee($fee)])));
    });

    it('changes an answered row in one case only: the withdrawal of the fee it made', function (): void {
        [$offerId] = wp11SchemaAcceptedOffer(wp11SchemaDoctor());
        $offer = DB::table('doctor_fee_offers')->where('id', $offerId);
        $withdrawal = ['fee_schedule_id' => null, 'fee_withdrawn_at' => DB::raw('now()'), 'fee_withdrawn_by' => SystemActor::ID];

        foreach ([
            ['status' => 'open'], ['answer_reason' => 'x'], ['fee_taka' => 1], ['fee_schedule_id' => null],
            [...$withdrawal, 'fee_withdrawn_by' => null], [...$withdrawal, 'fee_taka' => 1], [...$withdrawal, 'status' => 'declined'],
        ] as $values) {
            schemaRefuses(fn () => $offer->clone()->update($values), 'is frozen: this UPDATE is refused');
        }
        schemaAccepts(fn () => $offer->clone()->update($withdrawal));
        // Once.
        schemaRefuses(fn () => $offer->clone()->update(['fee_withdrawn_at' => DB::raw("now() + interval '1 day'")]), 'is frozen: this UPDATE is refused');

        $declined = wp11SchemaOffer(wp11SchemaDoctor(), wp11SchemaAnswer('declined', ['answer_reason' => 'too high']));
        schemaRefuses(fn () => DB::table('doctor_fee_offers')->where('id', $declined)->update(['answer_reason' => 'other']), 'is frozen: this UPDATE is refused');
    });

    it('lets an accepted offer name only the fee it made', function (array $fee): void {
        $doctorId = wp11SchemaDoctor();
        $offerId = wp11SchemaOffer($doctorId);
        $fee = array_map(fn (mixed $value): mixed => match ($value) {
            'a doctor' => wp11SchemaDoctor(), 'a speciality' => wp11SchemaSpeciality(), default => $value,
        }, $fee);
        $feeId = wp11SchemaFee([
            'doctor_id' => $doctorId, 'speciality_id' => DB::table('doctor_fee_offers')->where('id', $offerId)->value('speciality_id'), 'fee_taka' => 700, ...$fee,
        ]);

        schemaRefuses(fn () => DB::table('doctor_fee_offers')->where('id', $offerId)
            ->update(wp11SchemaAnswer('accepted', ['applies_from' => '2027-02-01', 'fee_schedule_id' => $feeId])), 'doctor_fee_offers_fee_schedule_id_foreign');
    })->with([
        'of another doctor' => [['doctor_id' => 'a doctor']], 'the fee of the speciality' => [['doctor_id' => null]],
        'another amount' => [['fee_taka' => 1500]], 'another mode' => [['mode' => 'audio']],
        'another speciality' => [['speciality_id' => 'a speciality']], 'another kind' => [['booking_kind' => 'instant']],
    ]);

    it('gives one fee to one offer', function (): void {
        $doctorId = wp11SchemaDoctor();
        [$offerId, $feeId] = wp11SchemaAcceptedOffer($doctorId);
        $speciality = DB::table('doctor_fee_offers')->where('id', $offerId)->value('speciality_id');

        schemaRefuses(fn () => wp11SchemaOffer($doctorId, wp11SchemaAnswer('accepted', [
            'speciality_id' => $speciality, 'applies_from' => '2027-02-01', 'fee_schedule_id' => $feeId,
        ])), 'doctor_fee_offers_fee_schedule_id_unique');
    });

    it('marks no fee as withdrawn once it has started', function (): void {
        $doctorId = wp11SchemaDoctor();
        $offerId = wp11SchemaOffer($doctorId);
        $offer = DB::table('doctor_fee_offers')->where('id', $offerId);
        $feeId = wp11SchemaFee(['doctor_id' => $doctorId, 'speciality_id' => $offer->clone()->value('speciality_id'), 'fee_taka' => 700]);
        $offer->clone()->update(wp11SchemaAnswer('accepted', ['applies_from' => '2026-01-01', 'fee_schedule_id' => $feeId]));

        schemaRefuses(fn () => $offer->clone()
            ->update(['fee_schedule_id' => null, 'fee_withdrawn_at' => DB::raw('now()'), 'fee_withdrawn_by' => SystemActor::ID]), 'is frozen: this UPDATE is refused');
    });

    it('keeps a thread with one doctor, one speciality and one mode', function (): void {
        $doctorId = wp11SchemaDoctor();
        $first = wp11SchemaOffer($doctorId, wp11SchemaAnswer('countered'));

        schemaRefuses(fn () => wp11SchemaOffer(wp11SchemaDoctor(), ['thread_id' => $first]), 'doctor_fee_offers_thread_id_foreign');
        schemaRefuses(fn () => wp11SchemaOffer($doctorId, ['thread_id' => $first, 'mode' => 'audio']), 'doctor_fee_offers_thread_id_foreign');
        schemaRefuses(fn () => wp11SchemaOffer($doctorId, ['thread_id' => $first, 'speciality_id' => wp11SchemaSpeciality()]), 'doctor_fee_offers_thread_id_foreign');
        schemaAccepts(fn () => wp11SchemaOffer($doctorId, ['thread_id' => $first, 'fee_taka' => 650]));
    });

    it('is answered by another user than the one who made it', function (string $status): void {
        $doctorId = wp11SchemaDoctor();
        $offerId = wp11SchemaOffer($doctorId, ['made_by_side' => 'admin', 'made_by' => SystemActor::ID]);
        $offer = DB::table('doctor_fee_offers')->where('id', $offerId);
        $fee = ['doctor_id' => $doctorId, 'speciality_id' => $offer->clone()->value('speciality_id'), 'fee_taka' => 700];
        $answer = wp11SchemaAnswer($status, $status === 'accepted' ? ['applies_from' => '2027-02-01', 'fee_schedule_id' => wp11SchemaFee($fee)] : []);

        schemaRefuses(fn () => $offer->clone()->update($answer), 'doctor_fee_offers_not_own_answer_check');
        schemaAccepts(fn () => $offer->clone()->update([...$answer, 'answered_by' => DB::table('doctors')->where('id', $doctorId)->value('user_id')]));
    })->with(['accepted', 'countered', 'declined']);

    it('may be taken back by the one who made it', function (): void {
        $offerId = wp11SchemaOffer(wp11SchemaDoctor(), ['made_by_side' => 'admin', 'made_by' => SystemActor::ID]);

        schemaAccepts(fn () => DB::table('doctor_fee_offers')->where('id', $offerId)->update(wp11SchemaAnswer('withdrawn')));
    });

    it('has no answer while it is open', function (array $values): void {
        schemaRefuses(fn () => wp11SchemaOffer(wp11SchemaDoctor(), $values), 'doctor_fee_offers_open_unanswered_check');
    })->with([
        'by somebody' => [['answered_by' => SystemActor::ID]], 'at a time' => [['answered_at' => '2027-01-01 00:00+00']], 'for a reason' => [['answer_reason' => 'x']],
    ]);

    it('keeps the fee an accepted offer points at', function (): void {
        [$offerId, $feeId] = wp11SchemaAcceptedOffer(wp11SchemaDoctor());

        schemaRefuses(fn () => DB::table('fee_schedules')->where('id', $feeId)->delete(), 'doctor_fee_offers_fee_schedule_id_foreign');
        DB::table('doctor_fee_offers')->where('id', $offerId)
            ->update(['fee_schedule_id' => null, 'fee_withdrawn_at' => DB::raw('now()'), 'fee_withdrawn_by' => SystemActor::ID]);
        schemaAccepts(fn () => DB::table('fee_schedules')->where('id', $feeId)->delete());
    });
});

describe('the doors to doctor_fee_offers and fee_schedules', function (): void {
    it('refuses an ordinary DELETE and TRUNCATE', function (): void {
        $offerId = wp11SchemaOffer(wp11SchemaDoctor());

        schemaRefuses(fn () => DB::table('doctor_fee_offers')->where('id', $offerId)->delete(), 'is history: DELETE refused');
        schemaRefuses(fn () => DB::statement('TRUNCATE doctor_fee_offers'), 'append-only table doctor_fee_offers: TRUNCATE refused');
        schemaRefuses(fn () => DB::statement('TRUNCATE fee_schedules CASCADE'), 'append-only table fee_schedules: TRUNCATE refused');
    });

    it('opens for the doctor in the flag once the fact is on the row', function (string $flag, array $fact): void {
        // Without the fact the doctor is a rejected applicant: not erased and not left.
        $without = wp11SchemaDoctor(['status' => 'rejected', 'is_sample' => false]);
        $with = wp11SchemaDoctor(['status' => 'rejected', 'is_sample' => false, ...$fact]);
        $other = wp11SchemaDoctor(['status' => 'rejected', 'is_sample' => false, ...$fact]);
        $offers = [$without => wp11SchemaOffer($without), $with => wp11SchemaOffer($with), $other => wp11SchemaOffer($other)];
        $delete = fn (string $doctorId): int => DB::table('doctor_fee_offers')->where('id', $offers[$doctorId])->delete();

        // The flag alone, the fact alone, another doctor's id in the flag.
        schemaRefuses(fn () => wp11SchemaDoor($flag, $without, fn () => $delete($without)), 'is history: DELETE refused');
        schemaRefuses(fn () => $delete($with), 'is history: DELETE refused');
        schemaRefuses(fn () => wp11SchemaDoor($flag, $other, fn () => $delete($with)), 'is history: DELETE refused');
        // An open door is a door for DELETE only.
        schemaRefuses(fn () => wp11SchemaDoor($flag, $with, fn () => DB::table('doctor_fee_offers')->where('id', $offers[$with])->update(['fee_taka' => 1])), 'is frozen');
        schemaAccepts(fn () => wp11SchemaDoor($flag, $with, fn () => expect($delete($with))->toBe(1)));
        // Closed again right after.
        $next = wp11SchemaOffer($with);
        schemaRefuses(fn () => DB::table('doctor_fee_offers')->where('id', $next)->delete(), 'is history: DELETE refused');
    })->with([
        'erasure' => ['doctor_erase', ['erased_at' => '2027-01-01 00:00+00']],
        'mark as left' => ['doctor_left', ['status' => 'left']],
    ]);

    it('opens for the sample reset on a sample doctor only', function (): void {
        $sample = wp11SchemaOffer(wp11SchemaDoctor());
        $real = wp11SchemaOffer(wp11SchemaDoctor(['is_sample' => false]));
        $delete = fn (string $id): int => DB::table('doctor_fee_offers')->where('id', $id)->delete();

        schemaRefuses(fn () => wp11SchemaDoor('sample_reset', 'on', fn () => $delete($real)), 'is history: DELETE refused');
        schemaAccepts(fn () => wp11SchemaDoor('sample_reset', 'on', fn () => expect($delete($sample))->toBe(1)));
    });

    it('deletes a whole thread in one statement', function (): void {
        $doctorId = wp11SchemaDoctor();
        $first = wp11SchemaOffer($doctorId, wp11SchemaAnswer('countered'));
        wp11SchemaOffer($doctorId, ['thread_id' => $first, 'made_by_side' => 'admin']);

        schemaAccepts(fn () => wp11SchemaDoor('sample_reset', 'on', fn () => expect(DB::table('doctor_fee_offers')->where('doctor_id', $doctorId)->delete())->toBe(2)));
    });

    it('lets a started fee go with the sample flag alone, and a fee still ahead at any time', function (): void {
        $started = wp11SchemaFee();
        $ahead = wp11SchemaFee(['valid_from' => DB::raw("now() + interval '1 day'")]);
        $delete = fn (string $id): int => DB::table('fee_schedules')->where('id', $id)->delete();

        schemaRefuses(fn () => $delete($started), 'has started and is history: DELETE refused');
        schemaRefuses(fn () => wp11SchemaDoor('doctor_erase', $started, fn () => $delete($started)), 'has started and is history: DELETE refused');
        schemaAccepts(fn () => $delete($ahead));
        schemaAccepts(fn () => wp11SchemaDoor('sample_reset', 'on', fn () => expect($delete($started))->toBe(1)));
    });

    it('forgets the flag of a finished transaction', function (): void {
        $default = config('database.default');
        config(['database.connections.wp11_door' => config("database.connections.{$default}")]);
        $second = DB::connection('wp11_door');
        $doctorId = (string) Str::uuid7();

        // One committed transaction that opened all three doors and wrote nothing.
        $second->transaction(function () use ($second, $doctorId): void {
            foreach (['doctor_erase' => $doctorId, 'doctor_left' => $doctorId, 'sample_reset' => 'on'] as $flag => $value) {
                $second->select('SELECT set_config(?, ?, true)', ["dorodi.{$flag}", $value]);
            }
        });

        $second->beginTransaction();
        try {
            $user = $second->table('users')->insertGetId(['account_kind' => 'doctor', 'email' => "door-{$doctorId}@example.test"]);
            $second->table('doctors')->insert([
                'id' => $doctorId, 'user_id' => $user, 'full_name' => 'Dr. Door', 'bmdc_number' => 'SAMPLE-DOOR', 'sex' => 'female', 'languages' => '{bn}',
                'status' => 'left', 'erased_at' => '2027-01-01 00:00+00', 'is_sample' => true,
            ]);
            $department = $second->table('departments')->insertGetId(['name_en' => "Door {$doctorId}", 'name_bn' => 'x', 'sort' => 1, 'is_active' => true]);
            $speciality = $second->table('specialities')->insertGetId([
                'department_id' => $department, 'slug' => "door-{$doctorId}", 'name_en' => 'Door', 'name_bn' => 'x', 'is_gp' => false, 'sort' => 1, 'is_active' => true,
            ]);
            $offer = (string) Str::uuid7();
            $second->table('doctor_fee_offers')->insert([
                'id' => $offer, 'doctor_id' => $doctorId, 'speciality_id' => $speciality, 'mode' => 'video', 'thread_id' => $offer,
                'made_by_side' => 'doctor', 'made_by' => $user, 'fee_taka' => 700,
            ]);

            expect(fn () => $second->table('doctor_fee_offers')->where('id', $offer)->delete())->toThrow(QueryException::class, 'is history: DELETE refused');
        } finally {
            $second->rollBack();
            DB::purge('wp11_door');
        }
    });
});

describe('fee_schedules', function (): void {
    it('is frozen but for its end', function (): void {
        $feeId = wp11SchemaFee();
        $fee = DB::table('fee_schedules')->where('id', $feeId);

        // The row lock of SetFee.
        schemaAccepts(fn () => $fee->clone()->update(['updated_at' => DB::raw('updated_at')]));
        foreach ([['fee_taka' => 600], ['mode' => 'audio'], ['valid_from' => '2026-02-01 00:00+00'], ['doctor_id' => wp11SchemaDoctor()], ['platform_fee_bp' => 100]] as $values) {
            schemaRefuses(fn () => $fee->clone()->update($values), 'is frozen: only its end may be written');
        }
        schemaRefuses(fn () => $fee->clone()->update(['valid_to' => '2026-06-01 00:00+00', 'fee_taka' => 600]), 'is frozen: only its end may be written');
        schemaAccepts(fn () => $fee->clone()->update(['valid_to' => '2026-06-01 00:00+00']));
        // That end has passed: it stays.
        schemaRefuses(fn () => $fee->clone()->update(['valid_to' => '2026-07-01 00:00+00']), 'is written once');
        schemaRefuses(fn () => $fee->clone()->update(['valid_to' => null]), 'is written once');
    });

    it('takes back an end that is still ahead, and never moves it', function (): void {
        $feeId = wp11SchemaFee(['valid_to' => DB::raw("now() + interval '2 days'")]);
        $fee = DB::table('fee_schedules')->where('id', $feeId);

        schemaRefuses(fn () => $fee->clone()->update(['valid_to' => DB::raw("now() + interval '3 days'")]), 'is written once');
        schemaAccepts(fn () => $fee->clone()->update(['valid_to' => null]));
        // An overlap is refused as before.
        $specialityId = (string) $fee->clone()->value('speciality_id');
        schemaRefuses(fn () => wp11SchemaFee(['speciality_id' => $specialityId, 'valid_from' => '2026-05-01 00:00+00']), 'fee_schedules_no_overlap');
    });
});

describe('schedule_templates', function (): void {
    it('keeps two blocks of one doctor from covering the same hour (Setup check 1)', function (): void {
        $doctorId = wp11SchemaDoctor();
        $block = fn (array $values = [], ?string $doctor = null): string => (string) DB::table('schedule_templates')->insertGetId([
            'doctor_id' => $doctor ?? $doctorId, 'weekday' => 1, 'start_time' => '09:00', 'end_time' => '13:00', 'slot_minutes' => 15,
            'modes' => '{video}', 'valid_from' => '2027-01-01', 'valid_to' => '2027-06-30', ...$values,
        ]);
        $block();

        schemaRefuses(fn () => $block(['start_time' => '12:55', 'end_time' => '14:10']), 'schedule_templates_no_overlap');
        schemaRefuses(fn () => $block(['valid_from' => '2027-06-30', 'valid_to' => null]), 'schedule_templates_no_overlap');
        // Another weekday, the hour after, the day after the end, another doctor.
        schemaAccepts(fn () => $block(['weekday' => 2]));
        schemaAccepts(fn () => $block(['start_time' => '13:00', 'end_time' => '14:00']));
        schemaAccepts(fn () => $block(['valid_from' => '2027-07-01', 'valid_to' => null]));
        schemaAccepts(fn () => $block([], wp11SchemaDoctor()));
    });

    it('starts and ends on a 5-minute mark and holds a whole number of consults', function (): void {
        $doctorId = wp11SchemaDoctor();
        $block = fn (string $from, string $to, int $minutes): bool => DB::table('schedule_templates')->insert([
            'doctor_id' => $doctorId, 'weekday' => 1, 'start_time' => $from, 'end_time' => $to, 'slot_minutes' => $minutes, 'modes' => '{video}', 'valid_from' => '2027-01-01',
        ]);

        schemaRefuses(fn () => $block('09:07', '09:37', 15), 'schedule_templates_times_mark_check');
        schemaRefuses(fn () => $block('09:00:30', '09:30:30', 15), 'schedule_templates_times_mark_check');
        schemaRefuses(fn () => $block('09:00', '09:40', 15), 'schedule_templates_whole_slots_check');
        schemaAccepts(fn () => $block('09:05', '09:35', 15));
        // To the end of the day.
        schemaAccepts(fn () => $block('23:00', '24:00', 20));
    });
});

describe('schedule_exceptions', function (): void {
    it('carries consult length and modes for extra hours, and for nothing else', function (): void {
        $doctorId = wp11SchemaDoctor();
        $exception = fn (string $kind, array $values = []): bool => DB::table('schedule_exceptions')->insert([
            'doctor_id' => $doctorId, 'kind' => $kind, 'starts_at' => '2027-03-01 09:00+00', 'ends_at' => '2027-03-01 12:00+00', 'created_by' => SystemActor::ID, ...$values,
        ]);
        $extra = ['slot_minutes' => 15, 'modes' => '{video}'];

        schemaRefuses(fn () => $exception('extra_hours'), 'schedule_exceptions_extra_hours_check');
        schemaRefuses(fn () => $exception('extra_hours', ['slot_minutes' => 15]), 'schedule_exceptions_extra_hours_check');
        schemaRefuses(fn () => $exception('extra_hours', ['modes' => '{video}']), 'schedule_exceptions_extra_hours_check');
        schemaRefuses(fn () => $exception('leave', $extra), 'schedule_exceptions_extra_hours_check');
        schemaRefuses(fn () => $exception('leave', ['slot_minutes' => 15]), 'schedule_exceptions_extra_hours_check');
        schemaRefuses(fn () => $exception('leave', ['speciality_id' => wp11SchemaSpeciality()]), 'schedule_exceptions_extra_hours_check');
        schemaRefuses(fn () => $exception('extra_hours', [...$extra, 'slot_minutes' => 4]), 'schedule_exceptions_slot_minutes_check');
        schemaRefuses(fn () => $exception('extra_hours', [...$extra, 'modes' => '{chat}']), 'schedule_exceptions_modes_check');
        schemaRefuses(fn () => $exception('extra_hours', [...$extra, 'modes' => '{}']), 'schedule_exceptions_modes_check');
        schemaRefuses(fn () => $exception('leave', ['ends_at' => '2028-03-03 09:00+00']), 'schedule_exceptions_length_check');
        schemaRefuses(fn () => $exception('leave', ['created_by' => null]), 'null value in column "created_by"');
        schemaAccepts(fn () => $exception('leave', ['ends_at' => '2028-03-01 09:00+00']));

        // Two extra-hours blocks never overlap; leave over extra hours is fine.
        schemaAccepts(fn () => $exception('extra_hours', [...$extra, 'speciality_id' => wp11SchemaSpeciality()]));
        schemaRefuses(fn () => $exception('extra_hours', [...$extra, 'starts_at' => '2027-03-01 11:00+00', 'ends_at' => '2027-03-01 13:00+00']), 'schedule_exceptions_extra_no_overlap');
        schemaAccepts(fn () => $exception('extra_hours', [...$extra, 'starts_at' => '2027-03-01 12:00+00', 'ends_at' => '2027-03-01 13:00+00']));
        schemaAccepts(fn () => $exception('leave'));
    });

    it('holds extra hours to the rules of a weekly block, and leave to none of them', function (): void {
        $doctorId = wp11SchemaDoctor();
        $exception = fn (string $kind, string $from, string $to, array $values = []): bool => DB::table('schedule_exceptions')->insert([
            'doctor_id' => $doctorId, 'kind' => $kind, 'starts_at' => $from, 'ends_at' => $to, 'created_by' => SystemActor::ID,
            ...($kind === 'extra_hours' ? ['slot_minutes' => 15, 'modes' => '{video,audio}'] : []), ...$values,
        ]);

        schemaRefuses(fn () => $exception('extra_hours', '2027-03-01 09:07:13+00', '2027-03-01 09:37:13+00'), 'schedule_exceptions_times_mark_check');
        schemaRefuses(fn () => $exception('extra_hours', '2027-03-01 09:00+00', '2027-03-01 09:32+00', ['slot_minutes' => 32]), 'schedule_exceptions_times_mark_check');
        schemaRefuses(fn () => $exception('extra_hours', '2027-03-01 09:02+00', '2027-03-01 09:10+00', ['slot_minutes' => 8]), 'schedule_exceptions_times_mark_check');
        schemaRefuses(fn () => $exception('extra_hours', '2027-03-01 09:00+00', '2027-03-01 09:40+00'), 'schedule_exceptions_whole_slots_check');
        schemaRefuses(fn () => $exception('extra_hours', '2027-03-01 09:00+00', '2027-03-01 09:30+00', ['slot_minutes' => 0]), 'schedule_exceptions_slot_minutes_check');
        schemaRefuses(fn () => $exception('extra_hours', '2027-03-01 09:00+00', '2027-03-02 09:15+00'), 'schedule_exceptions_length_check');
        schemaRefuses(fn () => $exception('extra_hours', '2027-03-01 09:00+00', '2027-03-01 10:00+00', ['modes' => '{video,video}']), 'schedule_exceptions_modes_check');
        schemaAccepts(fn () => $exception('extra_hours', '2027-03-01 09:05+00', '2027-03-02 09:05+00'));
        schemaAccepts(fn () => $exception('leave', '2027-03-01 09:07:13+00', '2027-03-01 09:12+00'));
    });
});

describe('slots', function (): void {
    it('needs a speciality, a known release mark and, when booked, its booking', function (): void {
        $doctorId = wp11SchemaDoctor();

        schemaRefuses(fn () => DB::table('slots')->insert([
            'doctor_id' => $doctorId, 'starts_at' => '2027-03-01 09:00+00', 'ends_at' => '2027-03-01 09:30+00', 'modes' => '{video}', 'status' => 'open',
        ]), 'null value in column "speciality_id"');
        schemaRefuses(fn () => wp11SchemaSlot($doctorId, ['release_to' => 'held']), 'slots_release_to_check');
        schemaRefuses(fn () => wp11SchemaSlot($doctorId, ['status' => 'booked']), 'slots_booked_check');
        $slotId = wp11SchemaHeld($doctorId);
        schemaRefuses(fn () => DB::table('slots')->where('id', $slotId)->update(['status' => 'booked']), 'slots_booked_check');
        $bookingId = Booking::factory()->create(['slot_id' => $slotId, 'status' => 'confirmed'])->id;
        schemaAccepts(fn () => DB::table('slots')->where('id', $slotId)->update(['status' => 'booked', 'booking_id' => $bookingId]));
        expect(DB::table('slots')->where('id', $slotId)->value('release_to'))->toBe('open');
    });

    it('lets a taken slot be booked or released, and nothing else', function (): void {
        $held = wp11SchemaHeld(wp11SchemaDoctor());
        $booked = wp11SchemaBooked(wp11SchemaDoctor());

        foreach (['void', 'blocked'] as $status) {
            schemaRefuses(fn () => DB::table('slots')->where('id', $held)->update(['status' => $status]), "is held: it can be booked or released, not set to {$status}");
            schemaRefuses(fn () => DB::table('slots')->where('id', $booked)->update(['status' => $status]), "is booked: it can be booked or released, not set to {$status}");
        }
        schemaRefuses(fn () => DB::table('slots')->where('id', $booked)->update(['status' => 'held', 'hold_expires_at' => '2027-03-01 08:00+00']), 'not set to held');
    });

    it('ends a release as the mark on the row says', function (string $mark): void {
        $held = wp11SchemaHeld(wp11SchemaDoctor(), ['release_to' => $mark]);
        $booked = wp11SchemaBooked(wp11SchemaDoctor());
        DB::table('slots')->where('id', $booked)->update(['release_to' => $mark]);

        DB::table('slots')->whereIn('id', [$held, $booked])->update(['status' => 'open']);

        expect([wp11SchemaSlotStatus($held), wp11SchemaSlotStatus($booked)])->toBe([$mark, $mark]);
    })->with(['open', 'blocked', 'void']);

    it('is clean when it is let go, so the next patient never meets the old booking', function (string $mark): void {
        $held = wp11SchemaHeld(wp11SchemaDoctor(), ['release_to' => $mark]);
        $booked = wp11SchemaBooked(wp11SchemaDoctor());
        DB::table('slots')->where('id', $booked)->update(['release_to' => $mark]);

        DB::table('slots')->whereIn('id', [$held, $booked])->update(['status' => 'open']);

        foreach ([$held, $booked] as $slotId) {
            expect(DB::table('slots')->where('id', $slotId)->first(['status', 'booking_id', 'hold_expires_at']))
                ->toEqual((object) ['status' => $mark, 'booking_id' => null, 'hold_expires_at' => null]);
        }
    })->with(['open', 'blocked', 'void']);

    it('ends by the mark that stood there, not by one written with the release', function (): void {
        $slotId = wp11SchemaHeld(wp11SchemaDoctor(), ['release_to' => 'void']);

        DB::table('slots')->where('id', $slotId)->update(['status' => 'open', 'release_to' => 'open']);

        expect(wp11SchemaSlotStatus($slotId))->toBe('void');
    });

    it('names a booking only while it is taken', function (string $status): void {
        $slotId = wp11SchemaSlot(wp11SchemaDoctor(), ['status' => $status]);
        $bookingId = Booking::factory()->create(['slot_id' => $slotId, 'status' => 'cancelled'])->id;

        schemaRefuses(fn () => DB::table('slots')->where('id', $slotId)->update(['booking_id' => $bookingId]), 'slots_free_no_booking_check');
    })->with(['open', 'blocked', 'void']);

    it('is never taken once it is void, and comes back through the reconcile only', function (): void {
        $slotId = wp11SchemaSlot(wp11SchemaDoctor(), ['status' => 'void', 'release_to' => 'void']);
        $bookingId = Booking::factory()->create(['slot_id' => $slotId, 'status' => 'cancelled'])->id;
        $slot = DB::table('slots')->where('id', $slotId);

        schemaRefuses(fn () => $slot->clone()->update(['status' => 'held', 'hold_expires_at' => '2027-03-01 08:00+00']), 'is void: it cannot be held');
        schemaRefuses(fn () => $slot->clone()->update(['status' => 'booked', 'booking_id' => $bookingId]), 'is void: it cannot be booked');
        schemaAccepts(fn () => $slot->clone()->update(['status' => 'open', 'release_to' => 'open']));
    });

    it('is not deleted while a patient has it; only the sample reset may', function (): void {
        $delete = fn (string $id): int => DB::table('slots')->where('id', $id)->delete();
        $held = wp11SchemaHeld(wp11SchemaDoctor());
        $booked = wp11SchemaBooked(wp11SchemaDoctor());
        $real = wp11SchemaHeld(wp11SchemaDoctor(['is_sample' => false]));

        schemaRefuses(fn () => $delete($held), 'is held: DELETE refused');
        schemaRefuses(fn () => $delete($booked), 'is booked: DELETE refused');
        schemaRefuses(fn () => wp11SchemaDoor('sample_reset', 'on', fn () => $delete($real)), 'is held: DELETE refused');
        schemaRefuses(fn () => wp11SchemaDoor('sample_reset', 'yes', fn () => $delete($held)), 'is held: DELETE refused');
        schemaAccepts(fn () => wp11SchemaDoor('sample_reset', 'on', fn () => expect($delete($held))->toBe(1)));
        foreach (['open', 'blocked', 'void'] as $status) {
            schemaAccepts(fn () => $delete(wp11SchemaSlot(wp11SchemaDoctor(), ['status' => $status])));
        }
    });

    it('does not rewrite the reopening of a blocked slot by the reconcile', function (): void {
        $slotId = wp11SchemaSlot(wp11SchemaDoctor(), ['status' => 'blocked', 'release_to' => 'blocked']);

        DB::table('slots')->where('id', $slotId)->update(['status' => 'open']);

        expect(wp11SchemaSlotStatus($slotId))->toBe('open');
    });

    it('lets one UPDATE name the status of every row and change only the mark of a taken one (Setup check 8)', function (): void {
        $doctorId = wp11SchemaDoctor();
        $held = wp11SchemaHeld($doctorId, ['starts_at' => '2027-03-01 08:00+00', 'ends_at' => '2027-03-01 08:30+00']);
        // A live booking, which slots_booking_guard protects.
        $booked = wp11SchemaBooked($doctorId, 'confirmed');
        $free = wp11SchemaSlot($doctorId, ['starts_at' => '2027-03-01 10:00+00', 'ends_at' => '2027-03-01 10:30+00']);

        DB::table('slots')->where('doctor_id', $doctorId)->update([
            'status' => DB::raw("CASE WHEN status IN ('open','blocked') THEN 'void' ELSE status END"), 'release_to' => 'void',
        ]);

        expect(DB::table('slots')->where('doctor_id', $doctorId)->where('release_to', 'void')->pluck('status', 'id')->all())
            ->toEqual([$held => 'held', $booked => 'booked', $free => 'void']);
    });

    it('never becomes free inside a live shift of its doctor', function (): void {
        $doctorId = wp11SchemaDoctor();
        $blocked = wp11SchemaSlot($doctorId, ['status' => 'blocked']);
        $free = wp11SchemaSlot($doctorId, ['starts_at' => '2027-03-01 10:00+00', 'ends_at' => '2027-03-01 10:30+00']);
        $shiftId = wp11SchemaLiveShift($doctorId);
        $inside = ['starts_at' => '2027-03-01 12:45+00', 'ends_at' => '2027-03-01 13:15+00'];

        schemaRefuses(fn () => wp11SchemaSlot($doctorId, $inside), 'the slot cannot be open');
        schemaRefuses(fn () => wp11SchemaHeld($doctorId, $inside), 'the slot cannot be held');
        schemaRefuses(fn () => DB::table('slots')->where('id', $blocked)->update(['status' => 'open']), 'the slot cannot be open');
        schemaRefuses(fn () => DB::table('slots')->where('id', $blocked)->update(['status' => 'held', 'hold_expires_at' => '2027-03-01 08:00+00']), 'the slot cannot be held');
        // A blocked slot is not free; another doctor is not on the shift; right after the shift is outside it.
        schemaAccepts(fn () => wp11SchemaSlot($doctorId, [...$inside, 'status' => 'blocked']));
        schemaAccepts(fn () => wp11SchemaSlot(wp11SchemaDoctor(), $inside));
        schemaAccepts(fn () => wp11SchemaSlot($doctorId, ['starts_at' => '2027-03-01 13:30+00', 'ends_at' => '2027-03-01 14:00+00']));
        // A hold of a row that is free already is the patient's race, judged elsewhere.
        schemaAccepts(fn () => DB::table('slots')->where('id', $free)->update(['status' => 'held', 'hold_expires_at' => '2027-03-01 08:00+00']));

        DB::table('duty_shifts')->where('id', $shiftId)->update(['status' => 'cancelled', 'cancelled_at' => DB::raw('now()')]);
        schemaAccepts(fn () => DB::table('slots')->where('id', $blocked)->update(['status' => 'open']));
    });

    it('never becomes free inside a shift that runs now', function (): void {
        $doctorId = wp11SchemaDoctor();
        DB::table('duty_shifts')->where('id', wp11SchemaLiveShift($doctorId))->update(['status' => 'active']);

        schemaRefuses(fn () => wp11SchemaSlot($doctorId), 'the slot cannot be open');
    });

    it('lets a patient go inside a live shift, and the time does not come back on sale', function (string $taken): void {
        $doctorId = wp11SchemaDoctor();
        $slotId = wp11SchemaSlot($doctorId);
        wp11SchemaLiveShift($doctorId);
        $bookingId = $taken === 'booked' ? Booking::factory()->create(['slot_id' => $slotId, 'status' => 'cancelled'])->id : null;
        DB::table('slots')->where('id', $slotId)->update(['status' => $taken, 'hold_expires_at' => '2027-03-01 08:00+00', 'booking_id' => $bookingId]);

        schemaAccepts(fn () => DB::table('slots')->where('id', $slotId)->update(['status' => 'open']));
        expect(DB::table('slots')->where('id', $slotId)->first(['status', 'booking_id', 'hold_expires_at']))
            ->toEqual((object) ['status' => 'blocked', 'booking_id' => null, 'hold_expires_at' => null]);
    })->with(['held', 'booked']);

    it('is not moved into a live shift of its doctor, free or held', function (): void {
        $doctorId = wp11SchemaDoctor();
        $day = ['starts_at' => '2027-03-02 09:00+00', 'ends_at' => '2027-03-02 09:30+00'];
        $free = wp11SchemaSlot($doctorId, $day);
        $held = wp11SchemaHeld($doctorId, ['starts_at' => '2027-03-02 10:00+00', 'ends_at' => '2027-03-02 10:30+00']);
        $colleague = wp11SchemaSlot(wp11SchemaDoctor());
        wp11SchemaLiveShift($doctorId);
        $inside = ['starts_at' => '2027-03-01 12:45+00', 'ends_at' => '2027-03-01 13:15+00'];

        schemaRefuses(fn () => DB::table('slots')->where('id', $free)->update($inside), 'the slot cannot be open');
        schemaRefuses(fn () => DB::table('slots')->where('id', $held)->update($inside), 'the slot cannot be held');
        schemaRefuses(fn () => DB::table('slots')->where('id', $free)->update(['starts_at' => '2027-03-01 12:45+00']), 'the slot cannot be open');
        schemaRefuses(fn () => DB::table('slots')->where('id', $colleague)->update(['doctor_id' => $doctorId]), 'the slot cannot be open');
        schemaAccepts(fn () => DB::table('slots')->where('id', $free)->update(['ends_at' => '2027-03-02 09:15+00']));
    });

    it('may be free inside a draft shift', function (): void {
        $doctorId = wp11SchemaDoctor();
        wp11SchemaSeat(wp11SchemaShift(), $doctorId);

        schemaAccepts(fn () => wp11SchemaSlot($doctorId));
    });

    it('judges the status the release left: booking, release, shift window', function (): void {
        expect(wp11SchemaBeforeUpdate('slots'))->toBe(['slots_booking_guard', 'slots_release_guard', 'slots_shift_window_guard']);

        // Marked blocked, so the release inside a live shift is no free slot and passes.
        $doctorId = wp11SchemaDoctor();
        $slotId = wp11SchemaSlot($doctorId, ['release_to' => 'blocked']);
        wp11SchemaLiveShift($doctorId);
        DB::table('slots')->where('id', $slotId)->update(['status' => 'held', 'hold_expires_at' => '2027-03-01 08:00+00']);
        schemaAccepts(fn () => DB::table('slots')->where('id', $slotId)->update(['status' => 'open']));
        expect(wp11SchemaSlotStatus($slotId))->toBe('blocked');
    });
});

describe('duty_shifts', function (): void {
    it('refuses values outside its rules', function (array $values, string $constraint): void {
        schemaRefuses(fn () => wp11SchemaShift($values), $constraint);
    })->with([
        'active and never published' => [['status' => 'active'], 'duty_shifts_published_check'],
        'closed and never published' => [['status' => 'closed', 'hourly_rate_taka' => 400], 'duty_shifts_published_check'],
        'cancelled at no time' => [['status' => 'cancelled'], 'duty_shifts_cancelled_check'],
        'a cancel time on a planned shift' => [['cancelled_at' => '2027-01-01 00:00+00'], 'duty_shifts_cancelled_check'],
        'the rate of another kind' => [['rate_setting_key' => 'shifts.rate.chat_review_hour_taka'], 'duty_shifts_rate_key_check'],
        'no such rate' => [['rate_setting_key' => 'shifts.max_hours'], 'duty_shifts_rate_key_check'],
        'closed with no rate' => [['status' => 'closed', 'published_at' => '2027-01-01 00:00+00'], 'duty_shifts_closed_rate_check'],
        'a negative rate' => [['hourly_rate_taka' => -1], 'duty_shifts_hourly_rate_check'],
        'published by nobody' => [['published_at' => '2027-01-01 00:00+00', 'published_by' => null], 'duty_shifts_published_by_check'],
        'cancelled by nobody' => [['status' => 'cancelled', 'cancelled_at' => '2027-01-01 00:00+00', 'cancelled_by' => null], 'duty_shifts_cancelled_by_check'],
        'a speciality shift with no speciality' => [['kind' => 'speciality', 'rate_setting_key' => 'shifts.rate.speciality_hour_taka'], 'duty_shifts_speciality_check'],
    ]);

    it('takes a published, a closed, a cancelled and a speciality shift', function (): void {
        schemaRefuses(fn () => wp11SchemaShift(['speciality_id' => wp11SchemaSpeciality()]), 'duty_shifts_speciality_check');
        schemaRefuses(fn () => wp11SchemaShift(['kind' => 'speciality', 'speciality_id' => wp11SchemaSpeciality()]), 'duty_shifts_rate_key_check');
        schemaAccepts(fn () => wp11SchemaShift(['status' => 'active', 'published_at' => '2027-01-01 00:00+00']));
        schemaAccepts(fn () => wp11SchemaShift(['status' => 'closed', 'published_at' => '2027-01-01 00:00+00', 'hourly_rate_taka' => 0]));
        schemaAccepts(fn () => wp11SchemaShift(['status' => 'cancelled', 'cancelled_at' => '2027-01-01 00:00+00']));
        schemaAccepts(fn () => wp11SchemaShift(['kind' => 'speciality', 'rate_setting_key' => 'shifts.rate.speciality_hour_taka', 'speciality_id' => wp11SchemaSpeciality()]));
        schemaAccepts(fn () => wp11SchemaShift(['kind' => 'chat_review', 'rate_setting_key' => 'shifts.rate.chat_review_hour_taka']));
    });

    it('keeps a doctor on one shift at a time', function (): void {
        $doctorId = wp11SchemaDoctor();
        wp11SchemaSeat(wp11SchemaShift(), $doctorId);
        $overlapping = ['starts_at' => '2027-03-01 12:00+00', 'ends_at' => '2027-03-01 16:00+00'];

        schemaRefuses(fn () => wp11SchemaSeat(wp11SchemaShift($overlapping), $doctorId), 'is already on duty shift');
        // Back to back, and beside a cancelled one.
        $next = wp11SchemaShift(['starts_at' => '2027-03-01 13:00+00', 'ends_at' => '2027-03-01 16:00+00']);
        schemaAccepts(fn () => wp11SchemaSeat($next, $doctorId));
        $cancelled = wp11SchemaShift([...$overlapping, 'status' => 'cancelled', 'cancelled_at' => '2027-01-01 00:00+00']);
        schemaAccepts(fn () => wp11SchemaSeat($cancelled, $doctorId));

        // New times and a cancelled shift brought back meet the same rule; so does a seat given to another doctor.
        schemaRefuses(fn () => DB::table('duty_shifts')->where('id', $next)->update(['starts_at' => '2027-03-01 12:30+00']), 'is already on duty shift');
        schemaRefuses(fn () => DB::table('duty_shifts')->where('id', $cancelled)->update(['status' => 'planned', 'cancelled_at' => null]), 'is already on duty shift');
        $seat = wp11SchemaSeat(wp11SchemaShift($overlapping), wp11SchemaDoctor());
        schemaRefuses(fn () => DB::table('duty_shift_members')->where('id', $seat)->update(['doctor_id' => $doctorId]), 'is already on duty shift');
        schemaAccepts(fn () => DB::table('duty_shifts')->where('id', $next)->update(['ends_at' => '2027-03-01 15:00+00']));

        // The meeting point is there for a doctor who never had a calendar row.
        expect(DB::table('doctor_calendars')->where('doctor_id', $doctorId)->exists())->toBeTrue();
    });

    it('refuses a shift made longer into the next shift of its doctor', function (): void {
        $doctorId = wp11SchemaDoctor();
        $first = wp11SchemaShift();
        wp11SchemaSeat($first, $doctorId);
        wp11SchemaSeat(wp11SchemaShift(['starts_at' => '2027-03-01 13:00+00', 'ends_at' => '2027-03-01 16:00+00']), $doctorId);

        schemaRefuses(fn () => DB::table('duty_shifts')->where('id', $first)->update(['ends_at' => '2027-03-01 14:00+00']), 'is already on duty shift');
    });

    it('is not published over a time a patient has', function (Closure $take): void {
        $doctorId = wp11SchemaDoctor();
        $slotId = wp11SchemaSlot($doctorId);
        $shiftId = wp11SchemaShift();
        wp11SchemaSeat($shiftId, $doctorId);
        $take($slotId);
        $shift = DB::table('duty_shifts')->where('id', $shiftId);

        schemaRefuses(fn () => $shift->clone()->update(['published_at' => DB::raw('now()')]), 'duty shift overlaps held or booked slot');
        DB::table('slots')->where('id', $slotId)->update(['status' => 'open']);
        schemaAccepts(fn () => $shift->clone()->update(['published_at' => DB::raw('now()')]));
    })->with([
        'held' => [fn (string $id) => DB::table('slots')->where('id', $id)->update(['status' => 'held', 'hold_expires_at' => '2027-03-01 08:00+00'])],
        'booked' => [fn (string $id) => DB::table('slots')->where('id', $id)
            ->update(['status' => 'booked', 'booking_id' => Booking::factory()->create(['slot_id' => $id, 'status' => 'cancelled'])->id])],
    ]);

    it('does not come back from cancelled over a time a patient has', function (): void {
        $doctorId = wp11SchemaDoctor();
        $shiftId = wp11SchemaLiveShift($doctorId);
        $shift = DB::table('duty_shifts')->where('id', $shiftId);
        $shift->clone()->update(['status' => 'cancelled', 'cancelled_at' => DB::raw('now()')]);
        $held = wp11SchemaHeld($doctorId);

        schemaRefuses(fn () => $shift->clone()->update(['status' => 'planned', 'cancelled_at' => null]), 'duty shift overlaps held or booked slot');
        DB::table('slots')->where('id', $held)->update(['status' => 'open']);
        schemaAccepts(fn () => $shift->clone()->update(['status' => 'planned', 'cancelled_at' => null]));
    });

    it('is frozen once it is closed', function (): void {
        $shiftId = wp11SchemaShift(['status' => 'closed', 'published_at' => '2027-01-01 00:00+00', 'hourly_rate_taka' => 400]);
        $shift = DB::table('duty_shifts')->where('id', $shiftId);

        foreach ([['hourly_rate_taka' => 900], ['status' => 'planned'], ['ends_at' => '2027-03-01 15:00+00'], ['published_by' => wp11SchemaUser()]] as $values) {
            schemaRefuses(fn () => $shift->clone()->update($values), 'is closed: this UPDATE is refused');
        }
        // The row lock; and closing itself writes the rate.
        schemaAccepts(fn () => $shift->clone()->update(['updated_at' => DB::raw('updated_at')]));
        $running = wp11SchemaShift(['status' => 'active', 'published_at' => '2027-01-01 00:00+00']);
        schemaAccepts(fn () => DB::table('duty_shifts')->where('id', $running)->update(['status' => 'closed', 'hourly_rate_taka' => 400]));
    });

    it('changes the supervisor who was on duty by a second seat: the old seat stays as history (R10 g)', function (): void {
        $shiftId = wp11SchemaLiveShift(wp11SchemaDoctor());
        $seat = DB::table('duty_shift_members')->where('duty_shift_id', $shiftId)->where('role', 'supervisor');
        $seatId = (string) $seat->clone()->value('id');
        DB::table('duty_status_events')->insert(['duty_shift_member_id' => $seatId, 'from_status' => 'off', 'to_status' => 'available', 'changed_at' => DB::raw('now()')]);

        schemaRefuses(fn () => $seat->clone()->delete(), 'duty_status_events_duty_shift_member_id_foreign');
        schemaAccepts(function () use ($shiftId, $seatId): void {
            DB::table('duty_shift_members')->where('id', $seatId)->update(['role' => 'duty_doctor', 'availability' => 'off']);
            wp11SchemaSeat($shiftId, wp11SchemaDoctor(), 'supervisor');
            DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        });
        expect(DB::table('duty_status_events')->where('duty_shift_member_id', $seatId)->count())->toBe(1)
            ->and(DB::table('duty_shift_members')->where('duty_shift_id', $shiftId)->count())->toBe(3);
    });

    it('does not take the calendar of a doctor who only changes availability', function (): void {
        $definition = (string) DB::scalar("SELECT pg_get_triggerdef(oid) FROM pg_trigger WHERE tgname = 'duty_shift_members_one_place_guard'");

        expect($definition)->toContain('UPDATE OF duty_shift_id, doctor_id ');
    });

    it('has a supervisor when a transaction leaves it live', function (): void {
        $check = fn (Closure $write): Closure => function () use ($write): void {
            $write();
            DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        };
        $shiftId = wp11SchemaShift();
        wp11SchemaSeat($shiftId, wp11SchemaDoctor());
        $publish = fn () => DB::table('duty_shifts')->where('id', $shiftId)->update(['published_at' => DB::raw('now()')]);

        schemaRefuses($check($publish), 'has no supervisor');
        schemaRefuses($check(fn () => wp11SchemaShift(['status' => 'active', 'published_at' => '2027-01-01 00:00+00'])), 'has no supervisor');

        $seat = wp11SchemaSeat($shiftId, wp11SchemaDoctor(), 'supervisor');
        schemaAccepts($check($publish));
        DB::statement('SET CONSTRAINTS ALL DEFERRED');
        schemaRefuses($check(fn () => DB::table('duty_shift_members')->where('id', $seat)->delete()), 'has no supervisor');
        schemaRefuses($check(fn () => DB::table('duty_shift_members')->where('id', $seat)->update(['role' => 'duty_doctor'])), 'has no supervisor');
        $draft = wp11SchemaShift(['starts_at' => '2027-03-02 09:00+00', 'ends_at' => '2027-03-02 13:00+00']);
        schemaRefuses($check(fn () => DB::table('duty_shift_members')->where('id', $seat)->update(['duty_shift_id' => $draft])), 'has no supervisor');
        // A swap: delete, then insert, in one transaction.
        schemaAccepts($check(function () use ($seat, $shiftId): void {
            DB::table('duty_shift_members')->where('id', $seat)->delete();
            wp11SchemaSeat($shiftId, wp11SchemaDoctor(), 'supervisor');
        }));
        DB::statement('SET CONSTRAINTS ALL DEFERRED');
        // A draft and a cancelled shift need none.
        schemaAccepts($check(function () use ($shiftId): void {
            DB::table('duty_shifts')->where('id', $shiftId)->update(['status' => 'cancelled', 'cancelled_at' => DB::raw('now()')]);
            DB::table('duty_shift_members')->where('duty_shift_id', $shiftId)->delete();
        }));
    });
});

/*
 * The two roster guards under real concurrency: two connections that commit. Both guards read other rows to decide, so
 * without a common row to write they would let two transactions pass side by side (write skew).
 */
describe('the roster guards when two transactions meet', function (): void {
    beforeEach(function (): void {
        $default = config('database.default');
        foreach (['wp11_a', 'wp11_b'] as $name) {
            config(["database.connections.{$name}" => config("database.connections.{$default}")]);
            DB::connection($name)->statement("SET lock_timeout = '300ms'");
        }
        $a = DB::connection('wp11_a');
        $tag = Str::lower(Str::random(10));
        $this->users = [];
        $this->doctors = [];
        foreach (['one', 'two'] as $who) {
            $this->users[] = $user = (string) $a->table('users')->insertGetId(['account_kind' => 'doctor', 'email' => "roster-{$who}-{$tag}@example.test"]);
            $this->doctors[] = (string) $a->table('doctors')->insertGetId([
                'user_id' => $user, 'full_name' => 'Dr. Roster', 'bmdc_number' => Str::upper("SAMPLE-{$who}-{$tag}"), 'sex' => 'female', 'languages' => '{bn}',
                'status' => 'approved', 'is_sample' => true,
            ]);
        }
        $shift = [
            'kind' => 'instant_gp', 'starts_at' => '2030-03-01 09:00+00', 'ends_at' => '2030-03-01 13:00+00', 'status' => 'planned',
            'rate_setting_key' => 'shifts.rate.instant_gp_hour_taka', 'created_by' => $this->users[0], 'published_by' => $this->users[0],
        ];
        $this->shifts = [(string) $a->table('duty_shifts')->insertGetId($shift), (string) $a->table('duty_shifts')->insertGetId($shift)];
    });

    afterEach(function (): void {
        foreach (['wp11_a', 'wp11_b'] as $name) {
            DB::connection($name)->rollBack(0);
        }
        $a = DB::connection('wp11_a');
        $a->statement('SET session_replication_role = replica');
        $a->table('duty_shift_members')->whereIn('duty_shift_id', $this->shifts)->delete();
        $a->table('duty_shifts')->whereIn('id', $this->shifts)->delete();
        $a->table('doctors')->whereIn('id', $this->doctors)->delete();
        $a->table('users')->whereIn('id', $this->users)->delete();
        $a->table('doctor_calendars')->whereIn('doctor_id', $this->doctors)->delete();
        DB::purge('wp11_a');
        DB::purge('wp11_b');
    });

    /** Begins at $isolation and takes the snapshot, so REPEATABLE READ will not see what commits later. */
    $begin = function (Connection $connection, string $isolation): void {
        $connection->beginTransaction();
        $connection->statement("SET TRANSACTION ISOLATION LEVEL {$isolation}");
        $connection->select('SELECT count(*) FROM duty_shift_members');
    };

    it('gives one doctor one of two overlapping seats', function (string $isolation) use ($begin): void {
        [$a, $b] = [DB::connection('wp11_a'), DB::connection('wp11_b')];
        $sit = fn (Connection $on, int $shift): bool => $on->table('duty_shift_members')
            ->insert(['duty_shift_id' => $this->shifts[$shift], 'doctor_id' => $this->doctors[0], 'role' => 'duty_doctor', 'availability' => 'off']);

        // The second writer waits while the first is open.
        $begin($a, $isolation);
        $sit($a, 0);
        $begin($b, $isolation);
        expect(fn () => $sit($b, 1))->toThrow(QueryException::class, 'lock timeout');
        $b->rollBack();

        // And is refused when the first commits after the second took its snapshot.
        $begin($b, $isolation);
        $a->commit();
        expect(fn () => $sit($b, 1))->toThrow(QueryException::class);
        $b->rollBack();

        expect($a->table('duty_shift_members')->where('doctor_id', $this->doctors[0])->count())->toBe(1);
    })->with(['READ COMMITTED', 'REPEATABLE READ']);

    it('lets a seat given and new times of that shift never pass side by side', function (string $isolation) use ($begin): void {
        [$a, $b] = [DB::connection('wp11_a'), DB::connection('wp11_b')];
        $nextDay = ['starts_at' => '2030-03-02 09:00+00', 'ends_at' => '2030-03-02 13:00+00'];
        $seat = ['doctor_id' => $this->doctors[0], 'role' => 'duty_doctor', 'availability' => 'off'];
        // The doctor sits on the shift of the next day; the first shift is about to be moved onto that day.
        $a->table('duty_shifts')->where('id', $this->shifts[1])->update($nextDay);
        $a->table('duty_shift_members')->insert(['duty_shift_id' => $this->shifts[1], ...$seat]);
        $move = fn (): int => $b->table('duty_shifts')->where('id', $this->shifts[0])->update($nextDay);

        $begin($a, $isolation);
        $a->table('duty_shift_members')->insert(['duty_shift_id' => $this->shifts[0], ...$seat]);
        $begin($b, $isolation);
        expect($move)->toThrow(QueryException::class, 'lock timeout');
        $b->rollBack();

        $begin($b, $isolation);
        $a->commit();
        expect($move)->toThrow(QueryException::class, $isolation === 'READ COMMITTED' ? 'is already on duty shift' : 'could not serialize');
        $b->rollBack();

        expect((string) $a->table('duty_shifts')->where('id', $this->shifts[0])->value('starts_at'))->toBe('2030-03-01 09:00:00+00');
    })->with(['READ COMMITTED', 'REPEATABLE READ']);

    it('never publishes a shift while its supervisor is taken off', function (string $isolation) use ($begin): void {
        [$a, $b] = [DB::connection('wp11_a'), DB::connection('wp11_b')];
        $a->table('duty_shift_members')->insert(['duty_shift_id' => $this->shifts[0], 'doctor_id' => $this->doctors[0], 'role' => 'supervisor', 'availability' => 'off']);

        $begin($b, $isolation);
        $b->table('duty_shift_members')->where('duty_shift_id', $this->shifts[0])->delete();
        $begin($a, $isolation);
        $a->table('duty_shifts')->where('id', $this->shifts[0])->update(['published_at' => DB::raw('now()')]);
        $a->commit();

        expect(fn () => $b->commit())->toThrow(PDOException::class);
        expect($a->table('duty_shift_members')->where('duty_shift_id', $this->shifts[0])->where('role', 'supervisor')->count())->toBe(1);
    })->with(['READ COMMITTED', 'REPEATABLE READ']);
});

describe('duty_shift_swap_requests', function (): void {
    it('refuses values outside its rules', function (array $values, string $constraint): void {
        $shiftId = wp11SchemaShift();
        $seatId = wp11SchemaSeat($shiftId, wp11SchemaDoctor());
        $values = array_map(fn (mixed $value): mixed => $value === 'a doctor' ? wp11SchemaDoctor() : $value, $values);

        schemaRefuses(fn () => wp11SchemaSwap($shiftId, $seatId, $values), $constraint);
    })->with([
        'another kind' => [['kind' => 'sell'], 'duty_shift_swap_requests_kind_check'],
        'an unknown status' => [['status' => 'paused'], 'duty_shift_swap_requests_status_check'],
        'an unknown answer' => [['to_doctor_id' => 'a doctor', 'colleague_answer' => 'maybe'], 'duty_shift_swap_requests_answer_check'],
        'a swap with nobody' => [['kind' => 'swap'], 'duty_shift_swap_requests_colleague_check'],
        'an answer of nobody' => [['colleague_answer' => 'waiting'], 'duty_shift_swap_requests_answer_pair_check'],
        'a colleague with no answer state' => [['to_doctor_id' => 'a doctor'], 'duty_shift_swap_requests_answer_pair_check'],
        'declined with no reason' => [['status' => 'declined', 'decided_by' => SystemActor::ID, 'decided_at' => '2027-01-01 00:00+00'], 'duty_shift_swap_requests_reason_check'],
        'closed with no reason' => [['status' => 'closed', 'decided_by' => SystemActor::ID, 'decided_at' => '2027-01-01 00:00+00'], 'duty_shift_swap_requests_reason_check'],
        'declined by nobody' => [['status' => 'declined', 'decided_reason' => 'x', 'decided_at' => '2027-01-01 00:00+00'], 'duty_shift_swap_requests_decided_check'],
        'closed by nobody' => [['status' => 'closed', 'decided_reason' => 'x', 'decided_at' => '2027-01-01 00:00+00'], 'duty_shift_swap_requests_decided_check'],
        'approved by nobody' => [['status' => 'approved', 'replaced_by_doctor_id' => 'a doctor', 'decided_at' => '2027-01-01 00:00+00'], 'duty_shift_swap_requests_decided_check'],
        'approved for nobody' => [['status' => 'approved', 'decided_by' => SystemActor::ID, 'decided_at' => '2027-01-01 00:00+00'], 'duty_shift_swap_requests_replaced_check'],
        'a replacement on an open request' => [['replaced_by_doctor_id' => 'a doctor'], 'duty_shift_swap_requests_replaced_check'],
        'a note of 501 characters' => [['note' => str_repeat('x', 501)], 'duty_shift_swap_requests_note_check'],
    ]);

    it('takes a swap with a colleague and every honest end', function (): void {
        $shiftId = wp11SchemaShift();
        $seatId = wp11SchemaSeat($shiftId, wp11SchemaDoctor());
        $colleague = wp11SchemaDoctor();
        $decided = ['decided_by' => SystemActor::ID, 'decided_at' => '2027-01-01 00:00+00'];

        schemaAccepts(fn () => wp11SchemaSwap($shiftId, $seatId, ['kind' => 'swap', 'to_doctor_id' => $colleague, 'colleague_answer' => 'waiting']));
        foreach ([
            ['status' => 'approved', 'replaced_by_doctor_id' => $colleague, ...$decided], ['status' => 'declined', 'decided_reason' => 'x', ...$decided],
            ['status' => 'closed', 'decided_reason' => 'shift cancelled', ...$decided], ['status' => 'withdrawn'], ['status' => 'expired'],
            ['status' => 'colleague_declined', 'to_doctor_id' => $colleague, 'colleague_answer' => 'declined'],
        ] as $values) {
            schemaAccepts(fn () => wp11SchemaSwap($shiftId, $seatId, $values));
        }
    });

    it('names a seat of its own shift', function (): void {
        $seatId = wp11SchemaSeat(wp11SchemaShift(), wp11SchemaDoctor());

        schemaRefuses(fn () => wp11SchemaSwap(wp11SchemaShift(), $seatId), 'duty_shift_swap_requests_duty_shift_member_id_foreign');
    });

    it('is approved only after the yes of its colleague and only for that colleague; a no ends it', function (): void {
        $shiftId = wp11SchemaShift();
        $seatId = wp11SchemaSeat($shiftId, wp11SchemaDoctor());
        $colleague = wp11SchemaDoctor();
        $asked = ['kind' => 'swap', 'to_doctor_id' => $colleague];
        $approved = [...$asked, 'status' => 'approved', 'replaced_by_doctor_id' => $colleague, 'decided_by' => SystemActor::ID, 'decided_at' => '2027-01-01 00:00+00'];

        schemaRefuses(fn () => wp11SchemaSwap($shiftId, $seatId, [...$approved, 'colleague_answer' => 'waiting']), 'duty_shift_swap_requests_yes_first_check');
        schemaRefuses(fn () => wp11SchemaSwap($shiftId, $seatId, [...$approved, 'colleague_answer' => 'accepted', 'replaced_by_doctor_id' => wp11SchemaDoctor()]), 'duty_shift_swap_requests_yes_first_check');
        schemaRefuses(fn () => wp11SchemaSwap($shiftId, $seatId, [...$asked, 'colleague_answer' => 'declined']), 'duty_shift_swap_requests_no_ends_it_check');
        schemaRefuses(fn () => wp11SchemaSwap($shiftId, $seatId, ['status' => 'colleague_declined']), 'duty_shift_swap_requests_no_ends_it_check');
        schemaRefuses(fn () => wp11SchemaSwap($shiftId, $seatId, [...$asked, 'status' => 'colleague_declined', 'colleague_answer' => 'waiting']), 'duty_shift_swap_requests_no_ends_it_check');
        // The seat goes to the colleague, the old member row away, the request stays.
        $requestId = wp11SchemaSwap($shiftId, $seatId, [...$approved, 'colleague_answer' => 'accepted']);
        schemaAccepts(fn () => DB::table('duty_shift_members')->where('id', $seatId)->delete());
        expect(DB::table('duty_shift_swap_requests')->where('id', $requestId)->first(['duty_shift_id', 'duty_shift_member_id']))
            ->toEqual((object) ['duty_shift_id' => $shiftId, 'duty_shift_member_id' => null]);
    });

    it('keeps one open request per seat, and the seat while its request is open', function (): void {
        $shiftId = wp11SchemaShift();
        $seatId = wp11SchemaSeat($shiftId, wp11SchemaDoctor());
        $requestId = wp11SchemaSwap($shiftId, $seatId);
        $removeSeat = fn (): int => DB::table('duty_shift_members')->where('id', $seatId)->delete();

        schemaRefuses(fn () => wp11SchemaSwap($shiftId, $seatId), 'duty_shift_swap_requests_one_open_unique');
        schemaRefuses($removeSeat, 'duty_shift_swap_requests_open_seat_check');

        DB::table('duty_shift_swap_requests')->where('id', $requestId)
            ->update(['status' => 'closed', 'decided_by' => SystemActor::ID, 'decided_at' => DB::raw('now()'), 'decided_reason' => 'seat removed']);
        schemaAccepts(fn () => wp11SchemaSwap($shiftId, $seatId, ['status' => 'withdrawn']));
        schemaAccepts($removeSeat);
        expect(DB::table('duty_shift_swap_requests')->where('id', $requestId)->value('duty_shift_member_id'))->toBeNull();
    });
});

describe('row versions held by the database', function (): void {
    it('guards the six tables, and no other BEFORE UPDATE trigger fires after the guard', function (string $table): void {
        $triggers = wp11SchemaBeforeUpdate($table);

        expect(RowVersion::guards($table))->toBeTrue()
            ->and(end($triggers))->toBe('zz_row_version');
    })->with(['departments', 'specialities', 'doctors', 'doctor_credentials', 'duty_shifts', 'doctor_document_types']);

    it('names every column of doctors but the key, the generated one and the two times', function (): void {
        $definition = (string) DB::scalar("SELECT pg_get_triggerdef(oid) FROM pg_trigger WHERE tgrelid = 'doctors'::regclass AND tgname = 'zz_row_version'");
        preg_match_all('/\bold\.(\w+)/i', $definition, $named);

        expect($named[1])->toEqualCanonicalizing(array_values(array_diff(Schema::getColumnListing('doctors'), ['id', 'bmdc_number_key', 'created_at', 'updated_at'])));
    });

    it('moves the version of a doctor for a writer that forgets to', function (): void {
        $doctorId = wp11SchemaDoctor();
        $before = DB::table('doctors')->where('id', $doctorId)->value('updated_at');

        DB::table('doctors')->where('id', $doctorId)->update(['is_hidden' => true]);

        expect(DB::table('doctors')->where('id', $doctorId)->value('updated_at'))->not->toBe($before);
    });
});

describe('the migrations with rows in the tables', function (): void {
    it('fills the new columns from what is stored, and changes no stored value', function (): void {
        $doctorId = wp11SchemaBookable();
        $applicant = wp11SchemaDoctor(['status' => 'applied']);
        $specialityId = wp11SchemaSpeciality();
        DB::table('doctor_specialities')->insert(['doctor_id' => $doctorId, 'speciality_id' => $specialityId, 'is_primary' => true]);
        $slotId = wp11SchemaSlot($doctorId);
        wp11SchemaAllDown();

        expect(Schema::hasColumn('doctors', 'bmdc_number_key'))->toBeFalse()
            ->and(Schema::hasTable('doctor_fee_offers'))->toBeFalse()
            ->and(DB::table('doctors')->where('id', $doctorId)->value('is_bookable'))->toBeTrue();

        // Rows as the older schema takes them.
        $exceptionId = DB::table('schedule_exceptions')->insertGetId(['doctor_id' => $doctorId, 'kind' => 'leave', 'starts_at' => '2027-04-01 00:00+00', 'ends_at' => '2027-04-02 00:00+00']);
        $old = fn (string $status, string $day): string => wp11SchemaShift(['status' => $status, 'starts_at' => "{$day} 09:00+00", 'ends_at' => "{$day} 13:00+00"]);
        [$planned, $active, $closed] = [$old('planned', '2027-05-01'), $old('active', '2027-05-02'), $old('closed', '2027-05-03')];
        wp11SchemaSeat($active, $applicant, 'supervisor');
        $files = array_map(function (string $mime): string {
            $fileId = DoctorCredentialFactory::sampleFileId();
            DB::table('files')->where('id', $fileId)->update(['bucket' => 'vault', 'mime' => $mime]);

            return $fileId;
        }, ['image/png', 'application/pdf']);
        $credentials = array_map(fn (string $fileId): string => wp11SchemaCredential($applicant, ['type' => 'other', 'file_id' => $fileId]), $files);
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        wp11SchemaAllUp();

        $rate = DB::table('duty_shifts')->whereIn('id', [$planned, $active, $closed])->orderBy('starts_at')->get(['published_at', 'hourly_rate_taka', 'starts_at']);
        expect(wp11SchemaBookability($doctorId))->toBe([true, '2030-12-31'])
            ->and(wp11SchemaBookability($applicant))->toBe([false, null])
            ->and(DB::table('doctor_calendars')->whereIn('doctor_id', [$doctorId, $applicant])->count())->toBe(2)
            ->and(DB::table('slots')->where('id', $slotId)->first(['speciality_id', 'release_to']))->toEqual((object) ['speciality_id' => $specialityId, 'release_to' => 'open'])
            ->and(DB::table('schedule_exceptions')->where('id', $exceptionId)->value('created_by'))->toBe(DB::table('doctors')->where('id', $doctorId)->value('user_id'))
            ->and($rate->pluck('hourly_rate_taka')->all())->toBe([null, null, 400])
            ->and($rate[0]->published_at)->toBeNull()
            ->and($rate[1]->published_at)->toBe($rate[1]->starts_at)
            // Page 1 only for the picture in the vault.
            ->and(DB::table('doctor_credential_files')->pluck('file_id', 'credential_id')->all())->toBe([$credentials[0] => $files[0]]);
    });

    it('gives an old slot the speciality of its booking, else of its block, else the primary one', function (): void {
        [$primary, $second] = [wp11SchemaSpeciality(), wp11SchemaSpeciality()];
        $doctorId = wp11SchemaDoctor();
        DB::table('doctor_specialities')->insert(['doctor_id' => $doctorId, 'speciality_id' => $primary, 'is_primary' => true]);
        // A doctor without a primary speciality is no reason to stop when the block names one.
        $other = wp11SchemaDoctor();
        $block = fn (string $doctor): string => (string) DB::table('schedule_templates')->insertGetId([
            'doctor_id' => $doctor, 'weekday' => 1, 'start_time' => '09:00', 'end_time' => '13:00', 'slot_minutes' => 30, 'modes' => '{video}',
            'valid_from' => '2027-01-01', 'speciality_id' => $second,
        ]);
        $template = $block($doctorId);
        $slot = fn (string $doctor, string $hour, ?string $from): string => wp11SchemaSlot($doctor, [
            'speciality_id' => $primary, 'starts_at' => "2027-03-01 {$hour}:00+00", 'ends_at' => "2027-03-01 {$hour}:30+00", 'generated_from_template_id' => $from,
        ]);
        [$booked, $free, $plain, $elsewhere] = [$slot($doctorId, '09', $template), $slot($doctorId, '10', $template), $slot($doctorId, '11', null), $slot($other, '09', $block($other))];
        $booking = Booking::factory()->create(['slot_id' => $booked, 'status' => 'confirmed']);
        DB::table('slots')->where('id', $booked)->update(['status' => 'booked', 'booking_id' => $booking->id]);

        wp11SchemaAllDown();
        wp11SchemaAllUp();

        expect(DB::table('slots')->pluck('speciality_id', 'id')->all())
            ->toEqual([$booked => $booking->speciality_id, $free => $second, $plain => $primary, $elsewhere => $second])
            ->and($booking->speciality_id)->not->toBe($second);
    });

    it('gives a waiting application of the older schema the day its row was made', function (): void {
        $rows = [];
        foreach (['applied', 'under_review', 'approved'] as $status) {
            $rows[$status] = wp11SchemaDoctor(['status' => $status, 'created_at' => '2026-11-05 10:00+00']);
        }
        wp11SchemaAllDown();
        wp11SchemaAllUp();
        $day = fn (string $status): ?string => DB::table('doctors')->where('id', $rows[$status])->value('submitted_at');

        expect([$day('applied'), $day('under_review'), $day('approved')])->toBe(['2026-11-05 10:00:00+00', '2026-11-05 10:00:00+00', null]);
    });

    it('pays an old closed shift by the settings that stand in the database, and names who published it', function (): void {
        [$dear, $cleared] = [wp11SchemaSpeciality(), wp11SchemaSpeciality()];
        $keys = ['instant_gp' => 'shifts.rate.instant_gp_hour_taka', 'speciality' => 'shifts.rate.speciality_hour_taka', 'chat_review' => 'shifts.rate.chat_review_hour_taka'];
        foreach ($keys as $key) {
            DB::table('setting_definitions')->updateOrInsert(['key' => $key], [
                'group' => 'shifts', 'type' => 'money_taka', 'default_value' => '321', 'edit_permission' => 'settings.edit', 'takes_effect' => 'new_records',
                'is_sensitive' => true, 'description_en' => 'x', 'scope_types' => '{global,speciality}',
            ]);
        }
        $change = fn (string $kind, int $version, string $from, ?int $value, ?string $speciality = null): bool => DB::table('setting_changes')->insert([
            'key' => $keys[$kind], 'scope_type' => $speciality === null ? 'global' : 'speciality', 'scope_id' => $speciality,
            'action' => $value === null ? 'clear' : 'set', 'new_value' => $value === null ? 'null' : (string) $value, 'version' => $version,
            'changed_by' => SystemActor::ID, 'effective_from' => DB::raw("now() + interval '{$from}'"), 'changed_at' => DB::raw('now()'),
        ]);
        $change('instant_gp', 1, '-9 days', 450);
        $change('instant_gp', 2, '-2 days', 480);
        $change('instant_gp', 3, '5 days', 999);
        $change('speciality', 1, '-9 days', 500);
        $change('speciality', 1, '-8 days', 750, $dear);
        $change('speciality', 1, '-8 days', 800, $cleared);
        $change('speciality', 2, '-1 day', null, $cleared);
        wp11SchemaAllDown();
        $closed = fn (string $kind, string $day, ?string $speciality = null): string => wp11SchemaShift([
            'kind' => $kind, 'rate_setting_key' => $keys[$kind], 'speciality_id' => $speciality, 'status' => 'closed',
            'starts_at' => "2026-11-{$day} 09:00+00", 'ends_at' => "2026-11-{$day} 13:00+00",
        ]);
        $shifts = [$closed('instant_gp', '01'), $closed('speciality', '02', $dear), $closed('speciality', '03', $cleared), $closed('chat_review', '04')];
        wp11SchemaAllUp();

        expect(DB::table('duty_shifts')->whereIn('id', $shifts)->orderBy('starts_at')->pluck('hourly_rate_taka')->all())->toBe([480, 750, 500, 321])
            ->and(DB::table('duty_shifts')->whereIn('id', $shifts)->pluck('published_by')->unique()->all())->toBe([SystemActor::ID]);
    });

    it('names in the terminal the credentials that got no page, and does not stop for them', function (): void {
        $doctorId = wp11SchemaDoctor();
        $file = function (string $mime, string $bucket = 'vault'): string {
            $fileId = DoctorCredentialFactory::sampleFileId();
            DB::table('files')->where('id', $fileId)->update(['bucket' => $bucket, 'mime' => $mime]);

            return $fileId;
        };
        $shared = $file('image/png');
        $degree = fn (string $fileId): string => wp11SchemaCredential($doctorId, ['type' => 'degree_certificate', 'file_id' => $fileId]);
        $with = [$degree($shared), $degree($file('image/jpeg'))];
        $without = [$degree($shared), $degree($file('application/pdf')), $degree($file('image/jpeg', 'clinical-docs'))];
        $terminal = wp11SchemaAllDown();
        wp11SchemaAllUp();

        expect(DB::table('doctor_credential_files')->pluck('credential_id')->all())->toEqualCanonicalizing($with)
            ->and($terminal->text)->toContain('3 credential(s) got no page', ...$without)
            ->not->toContain($with[0])
            ->not->toContain($with[1]);
    });

    it('says nothing in the terminal when every credential has its page', function (): void {
        $terminal = wp11SchemaAllDown();
        wp11SchemaAllUp();

        expect($terminal->text)->toBe('');
    });

    it('stops for a free slot that still names its booking', function (): void {
        $doctorId = wp11SchemaDoctor();
        DB::table('doctor_specialities')->insert(['doctor_id' => $doctorId, 'speciality_id' => wp11SchemaSpeciality(), 'is_primary' => true]);
        $slotId = wp11SchemaBooked($doctorId);
        wp11SchemaAllDown();
        DB::table('slots')->where('id', $slotId)->update(['status' => 'open']);
        foreach (range(0, 2) as $step) {
            wp11SchemaMigration($step)->up();
        }

        expect(fn () => wp11SchemaMigration(3)->up())->toThrow(RuntimeException::class, 'a free slot still names a booking. 1 row(s): '.$slotId);
    });

    it('stops on the way up with the rows it cannot bring into a rule', function (int $index, Closure $row, string $why): void {
        wp11SchemaAllDown();
        $id = $row();
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        foreach (range(0, $index) as $step) {
            if ($step < $index) {
                wp11SchemaMigration($step)->up();
            }
        }

        expect(fn () => wp11SchemaMigration($index)->up())->toThrow(RuntimeException::class, $why.'. 1 row(s): '.$id);
    })->with([
        'a bookable doctor with no registration' => [0, fn (): string => wp11SchemaDoctor(['is_bookable' => true]), 'a bookable doctor has no verified BMDC registration with an end date'],
        'a registration with no end date' => [1, fn (): string => wp11SchemaCredential(wp11SchemaDoctor(), ['expires_on' => null]), 'a verified BMDC registration has no end date'],
        'slots and no primary speciality' => [3, function (): string {
            $doctorId = wp11SchemaDoctor();
            DB::table('slots')->insert(['doctor_id' => $doctorId, 'starts_at' => '2027-03-01 09:00+00', 'ends_at' => '2027-03-01 09:30+00', 'modes' => '{video}', 'status' => 'open']);

            return $doctorId;
        }, 'a doctor has slots and no primary speciality'],
        'a bookable doctor who is not approved' => [0, function (): string {
            $doctorId = wp11SchemaDoctor(['status' => 'suspended', 'is_bookable' => true]);
            wp11SchemaCredential($doctorId);

            return $doctorId;
        }, 'a bookable doctor is not approved'],
        'a document that ends before its issue' => [1, fn (): string => wp11SchemaCredential(wp11SchemaDoctor(), ['type' => 'other', 'issued_on' => '2025-01-02', 'expires_on' => '2025-01-01']), 'a credential ends before it was issued'],
        'an NID number' => [1, fn (): string => wp11SchemaCredential(wp11SchemaDoctor(), ['type' => 'nid', 'number' => '1234567890']), 'an NID number is stored'],
        'a renewal of another doctor' => [1, fn (): string => wp11SchemaCredential(wp11SchemaDoctor(), ['status' => 'pending', 'replaces_id' => wp11SchemaCredential(wp11SchemaDoctor())]), 'a renewal replaces a credential of another doctor or type'],
        'old extra hours' => [3, fn (): string => (string) DB::table('schedule_exceptions')->insertGetId(['doctor_id' => wp11SchemaDoctor(), 'kind' => 'extra_hours', 'starts_at' => '2027-04-01 00:00+00', 'ends_at' => '2027-04-01 02:00+00']), 'an extra-hours exception has no consult length and no modes'],
        'a number in Bangla digits' => [0, fn (): string => wp11SchemaDoctor(['bmdc_number' => '১২৩৪৫', 'is_sample' => false]), 'a BMDC number is not written in Latin letters and digits'],
        'a credential that replaces itself' => [1, function (): string {
            $id = wp11SchemaCredential(wp11SchemaDoctor(), ['status' => 'pending']);
            DB::table('doctor_credentials')->where('id', $id)->update(['replaces_id' => $id]);

            return $id;
        }, 'a credential replaces itself'],
        'two renewals that wait' => [1, function (): string {
            $doctorId = wp11SchemaDoctor();
            $old = wp11SchemaCredential($doctorId);
            wp11SchemaCredential($doctorId, ['status' => 'pending', 'replaces_id' => $old]);
            wp11SchemaCredential($doctorId, ['status' => 'pending', 'replaces_id' => $old]);

            return $old;
        }, 'a credential has two renewals waiting'],
        'verified by nobody' => [1, fn (): string => wp11SchemaCredential(wp11SchemaDoctor(), ['verified_by' => null]), 'a verified credential does not say who checked it and when'],
        'rejected for no reason' => [1, fn (): string => wp11SchemaCredential(wp11SchemaDoctor(), ['status' => 'rejected', 'check_note' => null]), 'a rejected credential has no reason'],
        'an end that never comes' => [1, fn (): string => wp11SchemaCredential(wp11SchemaDoctor(), ['expires_on' => 'infinity']), 'a credential ends at no real day'],
        'a leave of 367 days' => [3, fn (): string => (string) DB::table('schedule_exceptions')->insertGetId(['doctor_id' => wp11SchemaDoctor(), 'kind' => 'leave', 'starts_at' => '2027-04-01 00:00+00', 'ends_at' => '2028-04-02 00:00+00']), 'an exception is longer than 366 days'],
        'a block at 09:07' => [3, fn (): string => wp11SchemaBlock(wp11SchemaDoctor(), '09:07', '09:37'), 'a working block does not start and end on a 5-minute mark'],
        'a block of two consults and a half' => [3, fn (): string => wp11SchemaBlock(wp11SchemaDoctor(), '09:00', '09:40'), 'a working block is not a whole number of consults'],
        'two blocks over one hour' => [3, function (): string {
            $doctorId = wp11SchemaDoctor();
            wp11SchemaBlock($doctorId, '09:00', '10:00');
            wp11SchemaBlock($doctorId, '09:45', '10:45');

            return $doctorId;
        }, 'a doctor has two working blocks over the same hour'],
        'a rate of another kind' => [4, fn (): string => wp11SchemaShift(['rate_setting_key' => 'shifts.rate.chat_review_hour_taka']), 'the rate setting of a shift does not match its kind'],
        'a GP shift with a speciality' => [4, fn (): string => wp11SchemaShift(['speciality_id' => wp11SchemaSpeciality()]), 'a speciality shift names no speciality, or another kind names one'],
        'a doctor on two shifts at one time' => [4, function (): string {
            $doctorId = wp11SchemaDoctor();
            wp11SchemaSeat(wp11SchemaShift(), $doctorId);
            wp11SchemaSeat(wp11SchemaShift(['starts_at' => '2027-03-01 12:00+00', 'ends_at' => '2027-03-01 15:00+00']), $doctorId);

            return $doctorId;
        }, 'a doctor is on two shifts at one time'],
        'an active shift with no supervisor' => [4, fn (): string => wp11SchemaShift(['status' => 'active']), 'an active shift has no supervisor'],
    ]);

    it('stops on the way down with the rows the older schema refuses', function (int $index, Closure $row, string $why): void {
        $id = $row();

        expect(fn () => wp11SchemaMigration($index)->down())->toThrow(RuntimeException::class, $why)
            ->and(fn () => wp11SchemaMigration($index)->down())->toThrow(RuntimeException::class, $id);
    })->with([
        'a draft doctor' => [0, fn (): string => wp11SchemaDoctor(['status' => 'draft']), 'a doctor has a status the older schema does not know'],
        'one number on two rows' => [0, function (): string {
            wp11SchemaDoctor(['bmdc_number' => 'SAMPLE-TWICE']);

            return wp11SchemaDoctor(['bmdc_number' => 'SAMPLE-TWICE', 'status' => 'applied']);
        }, 'two doctor rows share one BMDC number'],
        'a document type of the new list' => [1, fn (): string => wp11SchemaCredential(wp11SchemaDoctor(), ['type' => 'background']), 'a credential has a document type the older schema does not know'],
        'extra hours' => [3, fn (): string => (string) DB::table('schedule_exceptions')->insertGetId([
            'doctor_id' => wp11SchemaDoctor(), 'kind' => 'extra_hours', 'starts_at' => '2027-04-01 09:00+00', 'ends_at' => '2027-04-01 11:00+00',
            'slot_minutes' => 15, 'modes' => '{video}', 'created_by' => SystemActor::ID,
        ]), 'an extra-hours exception would lose its consult length and modes'],
        'a cancelled shift' => [4, fn (): string => wp11SchemaShift(['status' => 'cancelled', 'cancelled_at' => '2027-01-01 00:00+00']), 'a shift is cancelled'],
    ]);
});
