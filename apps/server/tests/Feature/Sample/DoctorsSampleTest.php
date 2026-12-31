<?php

declare(strict_types=1);

use App\Core\Files\FileStore;
use App\Core\Files\Models\StoredFile;
use App\Core\Files\ObjectPath;
use App\Core\Sample\SampleAction;
use App\Core\Sample\SampleMode;
use App\Core\Sample\SampleRunner;
use App\Core\Sample\SampleRunStatus;
use App\Core\Time\DhakaTime;
use App\Models\User;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Support\DoctorConsentStatus;
use Database\Sample\DoctorsSample;
use Database\Sample\LoginsSample;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ApplyFixtures;
use Tests\Support\JourneyFixtures as Journey;
use Tests\Support\ReviewPages;

/*
 * The sample doctors at work (plan-WP-11 decision 49): enough of every page of WP-11 to try it with the sample logins, and a
 * reset that takes every row and every stored picture away again.
 */

/** Tables this part writes or fills through others: a second seed adds nothing to them, a reset empties them. */
const WP11JS_SAMPLE_TABLES = [
    'doctors', 'doctor_calendars', 'doctor_specialities', 'doctor_qualifications', 'schedule_templates', 'slots', 'doctor_credentials',
    'doctor_credential_files', 'files', 'doctor_approval_reviews', 'doctor_status_history', 'doctor_consent_records', 'doctor_fee_offers',
    'duty_shifts', 'duty_shift_members', 'duty_shift_swap_requests', 'device_sessions', 'notifications',
];

beforeEach(function (): void {
    $this->clock = Journey::boot();
    Storage::fake('local');
    $this->seed(DatabaseSeeder::class);
    $this->login = fn (string $code): User => User::query()->where('email', LoginsSample::email($code))->sole();
    $this->number = fn (string $number): Doctor => Doctor::query()->where('bmdc_number', $number)->sole();
    wp11js_sample(SampleAction::Seed);
});

afterEach(fn () => ReviewPages::sweep());

function wp11js_sample(SampleAction $action): void
{
    expect(app(SampleRunner::class)->run($action)->status)->toBe(SampleRunStatus::Ok);
    // What the COMMIT of a real run asks, and the start of the next one.
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
    DB::statement('SET CONSTRAINTS ALL DEFERRED');
}

/** @return array<string, int> */
function wp11js_counts(): array
{
    return array_combine(WP11JS_SAMPLE_TABLES, array_map(fn (string $table): int => DB::table($table)->count(), WP11JS_SAMPLE_TABLES));
}

it('stands after the people whose doctors it fills in', function (): void {
    $parts = array_map(fn (object $part): string => class_basename($part), iterator_to_array(app()->tagged(SampleMode::DATA), false));

    expect(array_search('DoctorsSample', $parts, true))->toBe(array_search('PeopleSample', $parts, true) + 1);
});

it('gives each of the 20 working doctors a weekly plan, free times and the agreed text', function (): void {
    $working = Doctor::query()->where('is_sample', true)->where('is_bookable', true)->get();
    $consent = app(DoctorConsentStatus::class);

    expect($working)->toHaveCount(20);
    foreach ($working as $doctor) {
        expect(DB::table('schedule_templates')->where('doctor_id', $doctor->id)->count())->toBeGreaterThan(0, "plan of {$doctor->bmdc_number}")
            ->and(DB::table('slots')->where('doctor_id', $doctor->id)->where('status', 'open')->count())->toBeGreaterThan(0, "times of {$doctor->bmdc_number}")
            ->and(DB::table('doctor_calendars')->where('doctor_id', $doctor->id)->value('reconciled_at'))->not->toBeNull()
            ->and($consent->isCurrent($doctor->id))->toBeTrue("consent of {$doctor->bmdc_number}")
            ->and(Journey::card($doctor)['next_free_at'] ?? null)->not->toBeNull("the public list of {$doctor->bmdc_number}");
    }
});

it('publishes two shifts on every day of the seed week, each with its supervisor and a duty doctor who may sit there', function (): void {
    foreach (range(0, 6) as $day) {
        $from = DhakaTime::dayStart('2027-01-15')->addDays($day);
        $shifts = DB::table('duty_shifts')->where('starts_at', '>=', $from)->where('starts_at', '<', $from->addDay())->get();
        expect($shifts)->toHaveCount(2, "day {$day}");
        foreach ($shifts as $shift) {
            $seats = DB::table('duty_shift_members')->where('duty_shift_id', $shift->id)->pluck('role')->sort()->values()->all();
            expect($shift->published_at)->not->toBeNull()->and($seats)->toBe(['duty_doctor', 'supervisor']);
        }
    }

    // A seat goes with the role, and a speciality shift with the speciality.
    $wrong = DB::table('duty_shift_members as m')->join('doctors as d', 'd.id', '=', 'm.doctor_id')
        ->whereNotExists(fn (Builder $q) => $q->from('user_roles as g')->join('roles as r', 'r.id', '=', 'g.role_id')
            ->whereColumn('g.user_id', 'd.user_id')->whereNull('g.revoked_at')
            ->whereRaw("r.code = CASE m.role WHEN 'supervisor' THEN 'SUP' ELSE 'DUT' END"))->count();
    $stranger = DB::table('duty_shift_members as m')->join('duty_shifts as s', 's.id', '=', 'm.duty_shift_id')
        ->where('m.role', 'duty_doctor')->whereNotNull('s.speciality_id')
        ->whereNotExists(fn (Builder $q) => $q->from('doctor_specialities as l')->whereColumn('l.doctor_id', 'm.doctor_id')->whereColumn('l.speciality_id', 's.speciality_id'))->count();
    expect([$wrong, $stranger])->toBe([0, 0]);

    Journey::asStaff(($this->login)('OPS'));
    $roster = Journey::open('/admin/roster?week=2027-01-18&tab=swap_requests', 'admin/roster/index');
    expect($roster['shifts'])->not->toBeEmpty()->and($roster['swapRequests'])->toHaveCount(2);
});

it('gives the duty roles through the page\'s own steps, and leaves no trace of the borrowed session', function (): void {
    $given = DB::table('audit_logs')->where('action', 'doctor.duty_roles_changed')->get();

    expect($given)->not->toBeEmpty()
        ->and($given->every(fn (object $row): bool => $row->actor_user_id === ($this->login)('ADM')->id))->toBeTrue()
        ->and(DB::table('device_sessions')->count())->toBe(0)
        ->and(auth()->guard()->user())->toBeNull();
});

it('lets the sample duty doctor leave the queue and come back', function (): void {
    ApplyFixtures::signIn(($this->login)('DUT'));

    foreach (['break' => 'away', 'available' => 'available'] as $word => $status) {
        Journey::press('POST', Journey::open('/console/shifts?week=2027-01-11', 'console/shifts/index')['duty']['setUrl'], ['status' => $word]);
        expect(DB::table('duty_shift_members as m')->join('duty_shifts as s', 's.id', '=', 'm.duty_shift_id')->where('s.status', 'active')
            ->where('m.role', 'duty_doctor')->value('m.availability'))->toBe($status);
    }
});

it('puts a price of one doctor and a counter-offer that waits for the doctor in place', function (): void {
    $own = DB::table('fee_schedules')->whereNotNull('doctor_id')->sole();
    $doctor = Doctor::query()->findOrFail($own->doctor_id);
    expect(Journey::publicFees($doctor)[$own->mode])->toBe((int) $own->fee_taka);

    $thread = DB::table('doctor_fee_offers')->orderBy('created_at')->orderBy('id')->get();
    expect($thread->map(fn (object $offer): array => [$offer->made_by_side, $offer->status])->all())->toBe([['doctor', 'countered'], ['admin', 'open']])
        ->and($thread->pluck('thread_id')->unique()->all())->toBe([$thread[0]->id])
        ->and($thread->pluck('doctor_id')->unique()->all())->toHaveCount(1);

    Journey::asStaff(($this->login)('ADM'));
    expect(Journey::open("/admin/doctors/{$thread[0]->doctor_id}?tab=fees", 'admin/doctors/show')['fees'])->not->toBeEmpty();
});

it('fills the desk of the reviewer: two waiting, one with a number of another doctor, one asked for more, one refused', function (): void {
    $by = fn (string $status) => Doctor::query()->where('is_sample', true)->where('status', $status)->orderBy('submitted_at')->get();
    expect([$by('applied')->count(), $by('changes_requested')->count(), $by('rejected')->count()])->toBe([2, 1, 1]);

    $clash = $by('applied')->filter(fn (Doctor $doctor): bool => Doctor::query()->where('bmdc_number_key', $doctor->bmdc_number_key)->count() > 1);
    expect($clash)->toHaveCount(1);

    Journey::asStaff(($this->login)('ML'));
    $desk = Journey::open('/admin/doctor-applications', 'admin/doctor-applications/index');
    expect($desk['applications']['data'])->toHaveCount(2);
    foreach ($by('applied') as $doctor) {
        expect(Journey::open("/admin/doctor-applications/{$doctor->id}", 'admin/doctor-applications/show'))->not->toBeEmpty();
    }
    // A refusal is written the way a real one is: with a reason, a line in the history and the day it is erased.
    $refused = Journey::open("/admin/doctor-applications/{$by('rejected')->sole()->id}", 'admin/doctor-applications/show');
    expect($refused['retention']['eraseAfter'])->not->toBeNull();
});

it('has a doctor whose registration ended, a renewal and a profile change that wait', function (): void {
    $ended = Doctor::query()->where('is_sample', true)->where('status', 'approved')->where('is_bookable', false)->sole();
    expect($ended->credentials_valid_until)->toBeNull()
        ->and(DB::table('doctor_credentials')->where('doctor_id', $ended->id)->where('type', 'bmdc_registration')->value('status'))->toBe('expired')
        ->and(Journey::card($ended))->toBeNull();

    $renewal = DB::table('doctor_credentials')->whereNotNull('replaces_id')->sole();
    expect($renewal->status)->toBe('pending')
        ->and(DB::table('doctor_credentials')->where('id', $renewal->replaces_id)->value('status'))->toBe('verified')
        ->and(Doctor::query()->whereNotNull('pending_submitted_at')->count())->toBe(1);
});

it('keeps a real picture in the vault for every document', function (): void {
    // The papers of the doctors and the pages of the patients' records: no file of the vault belongs to neither. The pictures of the
    // sample website are no papers and stand in the public bucket.
    $papers = DB::table('doctor_credential_files')->pluck('file_id')->merge(DB::table('vault_item_pages')->pluck('file_id'))->all();
    $files = StoredFile::query()->where('bucket', 'vault')->get();

    expect($files->pluck('id')->sort()->values()->all())->toBe(collect($papers)->sort()->values()->all());
    foreach ($files as $file) {
        $size = getimagesizefromstring(app(FileStore::class)->read($file));
        expect([$file->bucket->value, $file->mime, $size['mime'] ?? null])->toBe(['vault', 'image/jpeg', 'image/jpeg']);
    }
});

it('uses invented people and numbers only', function (): void {
    foreach (Doctor::query()->get() as $doctor) {
        expect($doctor->bmdc_number)->toStartWith('SAMPLE-')
            ->and($doctor->is_sample)->toBeTrue()
            ->and(User::query()->findOrFail($doctor->user_id)->email)->toEndWith('@sample.dorodi.invalid');
    }
});

it('adds nothing on a second seed of the same day, and goes on from the day of a later one', function (): void {
    $before = wp11js_counts();
    wp11js_sample(SampleAction::Seed);
    expect(wp11js_counts())->toBe($before);

    foreach (['2027-01-16 12:00', '2027-01-18 23:30'] as $later) {
        Journey::at($later);
        wp11js_sample(SampleAction::Seed);
        expect(Doctor::query()->count())->toBe($before['doctors'])
            ->and(DB::table('doctor_fee_offers')->count())->toBe(2)
            ->and(DB::table('files')->count())->toBe($before['files']);
    }
});

it('leaves what a person decided since as it is', function (): void {
    $waiting = Doctor::query()->where('status', 'applied')->orderBy('submitted_at')->firstOrFail();
    DB::table('doctors')->where('id', $waiting->id)->update(['status' => 'under_review']);
    $plan = ($this->number)('SAMPLE-0006');
    DB::table('schedule_templates')->where('doctor_id', $plan->id)->update(['valid_to' => '2027-01-20']);

    wp11js_sample(SampleAction::Seed);

    expect($waiting->refresh()->status)->toBe('under_review')
        ->and(DB::table('schedule_templates')->where('doctor_id', $plan->id)->whereNull('valid_to')->count())->toBe(0);
});

it('takes every row and every stored file away on a reset, also what a sample doctor sent in afterwards', function (): void {
    $doctor = ($this->number)('SAMPLE-0001');
    $photo = ApplyFixtures::stored($doctor, ObjectPath::doctorPhoto($doctor->id), ApplyFixtures::picture(), 'image/jpeg');
    $next = ApplyFixtures::stored($doctor, ObjectPath::doctorPhoto($doctor->id), ApplyFixtures::picture(seed: 2), 'image/jpeg');
    DB::table('doctors')->where('id', $doctor->id)->update(['photo_file_id' => $photo->id, 'pending_photo_file_id' => $next->id]);
    $files = StoredFile::query()->get();
    expect($files->filter(fn (StoredFile $file): bool => ApplyFixtures::objectExists($file)))->toHaveCount($files->count());

    wp11js_sample(SampleAction::Reset);

    expect(array_filter(wp11js_counts()))->toBe([])
        ->and($files->filter(fn (StoredFile $file): bool => ApplyFixtures::objectExists($file))->count())->toBe(0)
        ->and(User::query()->where('email', 'like', DoctorsSample::EMAIL_LIKE)->count())->toBe(0);

    wp11js_sample(SampleAction::Seed);
    expect(Doctor::query()->where('is_bookable', true)->count())->toBe(20);
});
