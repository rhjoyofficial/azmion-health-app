<?php

declare(strict_types=1);

use App\Core\Ids\SystemActor;
use App\Core\Sample\SampleAction;
use App\Core\Sample\SampleData;
use App\Core\Sample\SampleMode;
use App\Core\Sample\SampleRunFailed;
use App\Core\Sample\SampleRunner;
use App\Core\Sample\SampleTally;
use App\Core\Time\TestClock;
use App\Modules\Accounts\Models\ConsentDocument;
use Database\Factories\Doctors\DoctorCredentialFactory;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\ReviewPages;

/*
 * The sample doctors under the rules of WP-11 (plan-WP-11 decisions 15, 24, 31, 40, 49; order of work 1S): what a seed
 * writes, and that `sample:reset` takes a doctor's frozen rows away through its door and shuts the door after itself.
 */

beforeEach(function (): void {
    TestClock::install('2027-01-15 06:00:00');
    Storage::fake('local');
    $this->seed(DatabaseSeeder::class);
    $this->artisan('sample:seed')->assertExitCode(0);
});

// A sample seed stores a real picture for every document.
afterEach(fn () => ReviewPages::sweep());

/** Tables whose rows hang on a doctor, the frozen ones among them. */
const WP11_SAMPLE_TABLES = [
    'duty_shift_swap_requests', 'duty_status_events', 'duty_shift_members', 'duty_shifts', 'doctor_fee_offers', 'fee_schedules', 'doctor_credential_files',
    'doctor_credentials', 'doctor_approval_reviews', 'doctor_status_history', 'doctor_consent_records', 'slots', 'schedule_exceptions',
    'schedule_templates', 'doctor_calendars', 'doctor_specialities', 'doctor_qualifications', 'doctors',
];

function wp11SampleReset(): void
{
    test()->artisan('sample:reset')
        ->expectsQuestion('This removes every sample row. Type RESET to continue', 'RESET')
        ->assertExitCode(0);
}

/** One row in every table that hangs on this sample doctor and that no sample part writes. */
function wp11SampleHistory(string $doctorId): void
{
    $speciality = DB::table('doctor_specialities')->where('doctor_id', $doctorId)->where('is_primary', true)->value('speciality_id');
    $by = SystemActor::ID;
    $now = DB::raw('now()');
    DB::table('doctor_qualifications')->insert(['doctor_id' => $doctorId, 'degree' => 'MBBS', 'sort' => 1]);
    DB::table('doctor_approval_reviews')->insert(['doctor_id' => $doctorId, 'reviewer_id' => $by, 'checklist' => '{}', 'decision' => 'approve', 'decided_at' => $now]);
    DB::table('doctor_status_history')->insert(['doctor_id' => $doctorId, 'to_status' => 'approved', 'changed_by' => $by, 'changed_at' => $now]);
    DB::table('doctor_consent_records')->insert([
        'doctor_id' => $doctorId, 'consent_document_id' => ConsentDocument::factory()->create()->id, 'action' => 'given', 'method' => 'in_app_tick',
        'given_by_user_id' => $by, 'recorded_at' => $now,
    ]);
    $credential = DB::table('doctor_credentials')->where('doctor_id', $doctorId)->value('id');
    DB::table('doctor_credential_files')->insert(['credential_id' => $credential, 'file_id' => DoctorCredentialFactory::sampleFileId(), 'sort' => 2]);
    // A fee that has started, and the offer that made it.
    $fee = DB::table('fee_schedules')->insertGetId([
        'speciality_id' => $speciality, 'doctor_id' => $doctorId, 'booking_kind' => 'scheduled', 'mode' => 'video', 'fee_taka' => 700,
        'valid_from' => '2026-01-01 00:00+00', 'created_by' => $by,
    ]);
    $offer = (string) Str::uuid7();
    DB::table('doctor_fee_offers')->insert([
        'id' => $offer, 'doctor_id' => $doctorId, 'speciality_id' => $speciality, 'mode' => 'video', 'thread_id' => $offer, 'made_by_side' => 'doctor',
        'made_by' => DB::table('doctors')->where('id', $doctorId)->value('user_id'), 'fee_taka' => 700, 'applies_from' => '2026-01-01', 'status' => 'accepted', 'answered_by' => $by, 'answered_at' => $now, 'fee_schedule_id' => $fee,
    ]);
    DB::table('schedule_templates')->insert(['doctor_id' => $doctorId, 'weekday' => 1, 'start_time' => '09:00', 'end_time' => '10:00', 'slot_minutes' => 15, 'modes' => '{video}', 'valid_from' => '2027-01-01']);
    DB::table('schedule_exceptions')->insert(['doctor_id' => $doctorId, 'kind' => 'leave', 'starts_at' => '2027-03-01 00:00+00', 'ends_at' => '2027-03-02 00:00+00', 'created_by' => $by]);
    DB::table('slots')->insert(['doctor_id' => $doctorId, 'speciality_id' => $speciality, 'starts_at' => '2027-04-01 09:00+00', 'ends_at' => '2027-04-01 09:15+00', 'modes' => '{video}', 'status' => 'open']);
    // The seat of the seed day: the seats of the coming shifts may carry a swap request already.
    $seat = DB::table('duty_shift_members')->where('doctor_id', $doctorId)->whereIn('duty_shift_id', DB::table('duty_shifts')->where('status', 'active')->select('id'))->sole();
    DB::table('duty_status_events')->insert(['duty_shift_member_id' => $seat->id, 'from_status' => 'off', 'to_status' => 'available', 'changed_by' => $by, 'changed_at' => $now]);
    DB::table('duty_shift_swap_requests')->insert(['duty_shift_id' => $seat->duty_shift_id, 'duty_shift_member_id' => $seat->id, 'requested_by' => $by, 'kind' => 'give_up', 'status' => 'open']);
}

it('makes 20 doctors the way the database allows: a picture in the vault, a dated registration, then bookable', function (): void {
    $doctors = DB::table('doctors')->where('is_sample', true)->pluck('id')->all();
    $credentials = DB::table('doctor_credentials')->whereIn('doctor_id', $doctors);

    // The 20 who work, and the five of DoctorsSample: four applications and an ended registration.
    expect($doctors)->toHaveCount(25)
        ->and(DB::table('doctors')->where('is_bookable', true)->count())->toBe(20)
        ->and(DB::table('doctors')->join('doctor_credentials', 'doctor_credentials.doctor_id', '=', 'doctors.id')
            ->whereColumn('doctors.credentials_valid_until', 'doctor_credentials.expires_on')->count())->toBe(20)
        ->and(DB::table('doctor_calendars')->whereIn('doctor_id', $doctors)->count())->toBe(25)
        ->and($credentials->clone()->join('files', 'files.id', '=', 'doctor_credentials.file_id')
            ->where('files.bucket', 'vault')->where('files.mime', 'image/jpeg')->count())->toBe(20 + 1 + 5 * 4)
        ->and(DB::table('doctor_credential_files')->join('doctor_credentials', fn ($join) => $join->on('doctor_credentials.id', '=', 'doctor_credential_files.credential_id')
            ->on('doctor_credentials.file_id', '=', 'doctor_credential_files.file_id'))->where('doctor_credential_files.sort', 1)->count())->toBe(20 + 1 + 5 * 4);
});

it('publishes the shift of the seed day, with its supervisor', function (): void {
    $shift = DB::table('duty_shifts')->where('status', 'active')->sole();

    // The deferred "a live shift has a supervisor" runs now.
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
    expect($shift->status)->toBe('active')
        ->and($shift->published_at)->toBe($shift->starts_at)
        ->and($shift->published_by)->toBe(SystemActor::ID);
});

it('leaves on a second seed the bookability a person changed', function (): void {
    $doctorId = DB::table('doctors')->where('bmdc_number', 'SAMPLE-0004')->value('id');
    DB::table('doctors')->where('id', $doctorId)->update(['is_bookable' => false, 'is_hidden' => true]);
    $before = array_map(fn (string $table): int => DB::table($table)->count(), WP11_SAMPLE_TABLES);

    $this->artisan('sample:seed')->assertExitCode(0);

    expect(DB::table('doctors')->where('id', $doctorId)->value('is_bookable'))->toBeFalse()
        ->and(array_map(fn (string $table): int => DB::table($table)->count(), WP11_SAMPLE_TABLES))->toBe($before);
});

it('takes every row of a sample doctor away on a reset, the frozen ones through the door, and shuts it', function (): void {
    wp11SampleHistory((string) DB::table('doctors')->where('bmdc_number', 'SAMPLE-0002')->value('id'));
    foreach (WP11_SAMPLE_TABLES as $table) {
        expect(DB::table($table)->count())->toBeGreaterThan(0, "{$table} before the reset");
    }

    wp11SampleReset();

    foreach (WP11_SAMPLE_TABLES as $table) {
        expect(DB::table($table)->count())->toBe(0, "{$table} after the reset");
    }
    expect(DB::table('files')->count())->toBe(0)
        ->and((string) DB::scalar("SELECT current_setting('dorodi.sample_reset', true)"))->toBe('');
});

it('opens the door for a reset only, for the time of its deletes, and also shuts it when a part fails', function (): void {
    $probe = new class implements SampleData
    {
        /** @var list<string> */
        public array $seen = [];

        public bool $fail = false;

        public function seed(SampleTally $tally): void
        {
            $this->look();
        }

        public function reset(SampleTally $tally): void
        {
            $this->look();
            if ($this->fail) {
                throw new RuntimeException('probe');
            }
        }

        private function look(): void
        {
            $this->seen[] = (string) DB::scalar("SELECT coalesce(current_setting('dorodi.sample_reset', true), '')");
        }
    };
    (fn () => $this->tags[SampleMode::DATA] = [])->call(app());
    app()->instance('test.sample.door', $probe);
    app()->tag(['test.sample.door'], SampleMode::DATA);
    $door = fn (): string => (string) DB::scalar("SELECT coalesce(current_setting('dorodi.sample_reset', true), '')");

    app(SampleRunner::class)->run(SampleAction::Seed);
    app(SampleRunner::class)->run(SampleAction::Reset);
    expect($probe->seen)->toBe(['', 'on'])->and($door())->toBe('');

    $probe->fail = true;
    expect(fn () => app(SampleRunner::class)->run(SampleAction::Reset))->toThrow(SampleRunFailed::class)
        ->and($door())->toBe('');
});
