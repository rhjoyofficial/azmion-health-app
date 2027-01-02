<?php

declare(strict_types=1);

use App\Core\Ids\SystemActor;
use App\Core\Ledger\Book;
use App\Core\Ledger\EntryKind;
use App\Core\Ledger\JournalLine;
use App\Core\Ledger\LedgerAccounts;
use App\Core\Ledger\LedgerPoster;
use App\Core\Time\DhakaTime;
use App\Modules\Accounts\Models\LegalHold;
use App\Modules\DoctorPortal\Models\DoctorFavourite;
use App\Modules\DoctorPortal\Models\DoctorTemplate;
use App\Modules\Doctors\Enums\ErasureOutcome;
use App\Modules\Doctors\Jobs\DeleteApplicationFilesJob;
use App\Modules\Doctors\Jobs\PruneRejectedApplicationsJob;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\DutyShiftSwapRequest;
use App\Modules\Doctors\Models\ScheduleException;
use App\Modules\Doctors\Models\ScheduleTemplate;
use App\Modules\Doctors\Support\LeftDoctorData;
use App\Modules\Payments\Models\WithdrawalRequest;
use Database\Factories\Payments\FeeScheduleFactory;
use Database\Seeders\Core\ChartOfAccountsSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\AccessFixtures;
use Tests\Support\ApplicationErasureFixtures as Erasing;
use Tests\Support\ApplyFixtures;

/*
 * What goes when a doctor leaves (plan-WP-11 decision 19, class (b), and decision 23): everything that was needed to work
 * here. Who signed the prescriptions stays: name, title, number, degrees, specialities, the reviews.
 */

beforeEach(function (): void {
    $this->clock = ApplyFixtures::boot();
    ApplyFixtures::templates(Erasing::FILES_LEFT, Erasing::KEPT);
    (new ChartOfAccountsSeeder)->run();
});

afterEach(function (): void {
    ApplyFixtures::forgetObjects();
});

function wp11left_remove(Doctor $doctor): ErasureOutcome
{
    return app(LeftDoctorData::class)->handle($doctor->id);
}

/** @return array{own: string, declined: string, closed: string, other: string} swap requests: three of this doctor, one of another */
function wp11left_requests(Doctor $doctor): array
{
    $other = Doctor::factory()->create();
    $make = fn (Doctor $by, array $values): string => DutyShiftSwapRequest::factory()->create([
        'requested_by' => $by->user_id, 'note' => 'My mother is in hospital', 'decided_by' => SystemActor::ID, 'decided_at' => Erasing::NOW, ...$values,
    ])->id;

    return [
        'own' => $make($doctor, ['status' => 'withdrawn', 'decided_reason' => 'Told us by phone']),
        'declined' => $make($doctor, ['status' => 'declined', 'decided_reason' => 'Ill too often']),
        'closed' => $make($doctor, ['status' => 'closed', 'decided_reason' => 'doctor left']),
        'other' => $make($other, ['status' => 'declined', 'decided_reason' => 'Nobody is free']),
    ];
}

it('removes what was needed to work here and keeps who signed', function (): void {
    ['doctor' => $doctor] = Erasing::everywhere('left');
    ScheduleTemplate::factory()->create(['doctor_id' => $doctor->id]);
    ScheduleException::factory()->create(['doctor_id' => $doctor->id, 'starts_at' => '2026-05-01 03:00:00+00', 'ends_at' => '2026-05-02 03:00:00+00', 'note' => 'An operation']);
    DoctorTemplate::factory()->create(['doctor_id' => $doctor->id]);
    DoctorFavourite::factory()->create(['doctor_id' => $doctor->id]);
    $other = DoctorTemplate::factory()->create();

    expect(wp11left_remove($doctor))->toBe(ErasureOutcome::Erased)
        ->and(DB::table('doctor_templates')->pluck('id')->all())->toBe([$other->id])
        ->and(DB::table('doctor_favourites')->count())->toBe(0);

    $row = DB::table('doctors')->where('id', $doctor->id)->first();
    foreach (['bio_en', 'bio_bn', 'contact_phone', 'photo_file_id', 'pending_bio_en', 'pending_bio_bn', 'pending_photo_file_id', 'pending_submitted_at', 'payout_account_enc'] as $column) {
        expect($row->{$column})->toBeNull($column);
    }
    expect([$row->full_name, $row->title, $row->bmdc_number, $row->status, $row->erased_at])
        ->toBe([Erasing::NAME, 'Prof.', $doctor->bmdc_number, 'left', null]);
    foreach (['doctor_credentials', 'doctor_fee_offers', 'schedule_templates', 'schedule_exceptions'] as $gone) {
        expect(DB::table($gone)->where('doctor_id', $doctor->id)->count())->toBe(0, $gone);
    }
    foreach (['doctor_qualifications', 'doctor_specialities', 'doctor_calendars', 'doctor_consent_records'] as $kept) {
        expect(DB::table($kept)->where('doctor_id', $doctor->id)->count())->toBe(1, $kept);
    }
    // The login stays: only its roles go, and that is the work of "mark as left".
    expect(DB::table('users')->where('id', $doctor->user_id)->value('status'))->toBe('active');
});

it('takes the documents and the photo out of the storage', function (): void {
    ['doctor' => $doctor, 'files' => $files] = Erasing::everywhere('left');

    wp11left_remove($doctor);

    expect($files)->toHaveCount(4);
    foreach ($files as $file) {
        expect(ApplyFixtures::objectExists($file))->toBeFalse()->and($file->refresh()->isDeleted())->toBeTrue();
    }
});

it('empties what was typed about the doctor in a swap request, and keeps the request', function (): void {
    $doctor = Erasing::application('left');
    $requests = wp11left_requests($doctor);

    wp11left_remove($doctor);

    $texts = DB::table('duty_shift_swap_requests')->get(['id', 'note', 'decided_reason'])->keyBy('id')->map(fn (object $row): array => [$row->note, $row->decided_reason]);
    expect($texts[$requests['own']])->toBe([null, null])
        // The database asks for a reason here, so a word stands in its place; the reason of a close is a word of ours.
        ->and($texts[$requests['declined']])->toBe([null, 'erased'])
        ->and($texts[$requests['closed']])->toBe([null, 'doctor left'])
        ->and($texts[$requests['other']])->toBe(['My mother is in hospital', 'Nobody is free']);
});

it('keeps the fees: they are the history of prices', function (): void {
    $doctor = Erasing::application('left');
    FeeScheduleFactory::new()->create(['doctor_id' => $doctor->id]);

    wp11left_remove($doctor);

    expect(DB::table('fee_schedules')->where('doctor_id', $doctor->id)->count())->toBe(1);
});

it('logs each row and each file once, with the day, and audits it without a name', function (): void {
    ['doctor' => $doctor, 'files' => $files] = Erasing::everywhere('left');
    $requests = wp11left_requests($doctor);

    wp11left_remove($doctor);

    $own = DB::table('deletion_logs')->where('data_type', 'doctors')->where('record_id', $doctor->id)->sole();
    expect([$own->method, $own->trigger, $own->rule_key, $own->rule_value, $own->person_id])->toBe(['anonymised', 'retention', 'doctors.doctor.left', '2027-01-15', null]);
    $log = DB::table('deletion_logs')->where('job_run_id', $own->job_run_id)->get()->groupBy('data_type')->map->count();
    expect($log->all())->toMatchArray(['files' => count($files), 'doctor_credentials' => 1, 'doctor_credential_files' => 2, 'doctor_fee_offers' => 1, 'duty_shift_swap_requests' => 3]);
    expect(DB::table('deletion_logs')->where('record_id', $requests['other'])->exists())->toBeFalse();
    $lines = DB::table('audit_logs')->where('action', 'doctor.working_data_removed')->selectRaw('audit_logs::text as line')->pluck('line');
    expect($lines)->toHaveCount(1)->and((string) $lines[0])->not->toContain(Erasing::NAME);
});

it('waits while we owe the doctor money: without the account nobody can be paid', function (string $account): void {
    ['doctor' => $doctor] = Erasing::everywhere('left');
    $accounts = app(LedgerAccounts::class);
    [$bank, $owed] = [$accounts->shared('1000-bank'), $accounts->forOwner($account, 'doctor', $doctor->id)];
    $book = static fn (JournalLine ...$lines) => app(LedgerPoster::class)->post(Book::MoneyBdt, EntryKind::GatewaySettlement, 'opening', (string) Str::uuid7(), $lines);
    $book(JournalLine::debit($bank, 400), JournalLine::credit($owed, 400));

    expect(wp11left_remove($doctor))->toBe(ErasureOutcome::Kept)->and($doctor->refresh()->payout_account_enc)->not->toBeNull()
        ->and(DB::table('deletion_logs')->where('record_id', $doctor->id)->exists())->toBeFalse()->and(LeftDoctorData::waiting())->toBe([$doctor->id]);

    $book(JournalLine::debit($owed, 400), JournalLine::credit($bank, 400));
    app()->forgetScopedInstances();
    expect(wp11left_remove($doctor))->toBe(ErasureOutcome::Erased);
})->with(['2100-doctor-payable-pending', '2110-doctor-payable-available', '2120-doctor-payable-in-payout']);

it('waits for a withdrawal that is still open', function (): void {
    ['doctor' => $doctor] = Erasing::everywhere('left');
    WithdrawalRequest::factory()->create(['doctor_id' => $doctor->id]);

    expect(wp11left_remove($doctor))->toBe(ErasureOutcome::Kept);
});

it('does it once', function (): void {
    ['doctor' => $doctor] = Erasing::everywhere('left');
    wp11left_remove($doctor);
    $rows = DB::table('deletion_logs')->count();

    expect(wp11left_remove($doctor))->toBe(ErasureOutcome::NotDue)->and(DB::table('deletion_logs')->count())->toBe($rows);
});

it('never touches a doctor who has not left', function (string $status): void {
    ['doctor' => $doctor] = Erasing::everywhere($status);
    $before = Erasing::rowText('doctors', $doctor->id);

    expect(fn () => wp11left_remove($doctor))->toThrow(LogicException::class);

    expect(Erasing::rowText('doctors', $doctor->id))->toBe($before);
})->with(['draft', 'approved', 'suspended', 'rejected']);

it('waits while a patient with this number is on hold; the night does it later, and operations hear once', function (): void {
    ['doctor' => $doctor] = Erasing::everywhere('left');
    $patient = Erasing::patientWithTheNumberOf($doctor->user);
    $hold = LegalHold::factory()->create(['person_id' => DB::table('persons')->where('user_id', $patient->id)->value('id')]);
    $operations = AccessFixtures::staff(['OPS']);

    expect(wp11left_remove($doctor))->toBe(ErasureOutcome::Kept)
        ->and($doctor->refresh()->bio_en)->not->toBeNull();
    app()->call([new PruneRejectedApplicationsJob, 'handle']);
    $this->clock->set(DhakaTime::fromDhaka('2027-01-17 03:50:00'));
    app()->call([new PruneRejectedApplicationsJob, 'handle']);
    expect($doctor->refresh()->bio_en)->not->toBeNull()
        ->and(AccessFixtures::notices($operations, Erasing::KEPT))->toBe(1);

    DB::table('legal_holds')->where('id', $hold->id)->update(['released_at' => '2027-01-17 00:00:00+00', 'released_by' => SystemActor::ID, 'release_reason' => 'The matter is closed']);
    app()->call([new PruneRejectedApplicationsJob, 'handle']);

    expect($doctor->refresh()->bio_en)->toBeNull();
});

it('rolls back with the transaction of the caller, files included', function (): void {
    ['doctor' => $doctor, 'files' => $files] = Erasing::everywhere('left');
    Queue::fake([DeleteApplicationFilesJob::class]);

    try {
        DB::transaction(function () use ($doctor): void {
            wp11left_remove($doctor);
            throw new RuntimeException('the caller failed');
        });
    } catch (RuntimeException) {
    }

    expect($doctor->refresh()->bio_en)->not->toBeNull()->and(ApplyFixtures::objectExists($files[0]))->toBeTrue();
    Queue::assertNothingPushed();
});
