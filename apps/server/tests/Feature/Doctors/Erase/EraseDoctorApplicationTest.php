<?php

declare(strict_types=1);

use App\Core\Database\Casts\Bytea;
use App\Core\Files\Models\StoredFile;
use App\Core\Notify\Models\MessageLog;
use App\Core\Notify\Models\ScheduledNotification;
use App\Modules\Accounts\Models\LegalHold;
use App\Modules\Doctors\Actions\Review\EraseDoctorApplication;
use App\Modules\Doctors\Enums\ErasureOutcome;
use App\Modules\Doctors\Jobs\DeleteApplicationFilesJob;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Foundation\SignIn\Surface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Tests\Support\AccessFixtures;
use Tests\Support\ApplicationErasureFixtures as Erasing;
use Tests\Support\ApplyFixtures;
use Tests\Support\ErasureFixtures;
use Tests\Support\FactorsFixtures;
use Tests\Support\FlowsFixtures;

/*
 * Erasing one application (plan-WP-11 decision 58): a tombstone, never a deleted doctor or login. The files are real objects
 * in the test storage, because "the NID picture is gone" is a promise about the object, not about a row.
 */

beforeEach(function (): void {
    $this->clock = ApplyFixtures::boot();
    ApplyFixtures::templates(Erasing::FILES_LEFT, Erasing::KEPT);
});

afterEach(function (): void {
    ApplyFixtures::forgetObjects();
});

it('empties the application and leaves a tombstone', function (string $status): void {
    ['doctor' => $doctor, 'records' => $records] = Erasing::everywhere($status);

    expect(Erasing::erase($doctor))->toBe(ErasureOutcome::Erased);

    $row = DB::table('doctors')->where('id', $doctor->id)->first();
    expect($row->full_name)->toBe('Erased applicant')
        ->and($row->bmdc_number)->toBe("SAMPLE-ERASED-{$doctor->id}")
        ->and($row->erased_at)->not->toBeNull()
        ->and($row->status)->toBe($status)
        ->and($row->sex)->toBe($doctor->sex)
        ->and($row->is_bookable)->toBeFalse();
    foreach (['title', 'bio_en', 'bio_bn', 'contact_phone', 'photo_file_id', 'pending_bio_en', 'pending_bio_bn', 'pending_photo_file_id', 'pending_submitted_at',
        'payout_account_enc', 'reapply_allowed_from', 'erase_after', 'retention_override_by', 'retention_override_reason'] as $column) {
        expect($row->{$column})->toBeNull($column);
    }
    foreach ($records as $table => $ids) {
        $left = DB::table($table)->when($table === 'notifications', fn ($rows) => $rows->where('user_id', $doctor->user_id))
            ->when($table === 'doctor_credential_files', fn ($rows) => $rows->whereIn('id', $ids))
            ->when(! in_array($table, ['notifications', 'doctor_credential_files'], true), fn ($rows) => $rows->where('doctor_id', $doctor->id))->count();
        expect($left)->toBe(0, $table);
    }
})->with(['draft', 'changes_requested', 'rejected']);

it('names a real applicant without the mark of a sample', function (): void {
    $doctor = Erasing::application('draft', ['is_sample' => false, 'bmdc_number' => 'A-54321']);

    Erasing::erase($doctor);

    expect($doctor->refresh()->bmdc_number)->toBe("ERASED-{$doctor->id}");
});

it('leaves no text, no login and no open message of the applicant in the message log', function (): void {
    ['doctor' => $doctor] = Erasing::everywhere();
    $theirs = ['user_id' => $doctor->user_id, 'template_key' => 'test.message', 'body_enc' => 'Your application', 'provider' => null, 'status' => 'queued', 'due_at' => now()];
    MessageLog::factory()->create(['to_hash' => null, 'to_masked' => null] + $theirs);
    $kept = MessageLog::factory()->create(['circle' => 'number', 'to_enc' => (string) $doctor->user->phone_enc, 'to_hash' => $doctor->user->phone_hash, 'to_masked' => '01XXXXXX123'] + $theirs);

    Erasing::erase($doctor);

    expect(MessageLog::query()->where('user_id', $doctor->user_id)->count())->toBe(0)
        ->and(MessageLog::query()->whereNotNull('body_enc')->count())->toBe(0)
        ->and(MessageLog::query()->whereNotNull('to_enc')->count())->toBe(0)
        ->and($kept->refresh()->status)->toBe('skipped');
});

it('takes the planned reminders of the applicant along, each with its line in the log, and nobody else\'s', function (): void {
    ['doctor' => $doctor] = Erasing::everywhere();
    $first = ScheduledNotification::factory()->create(['user_id' => $doctor->user_id]);
    $again = ScheduledNotification::factory()->snoozeOf($first)->create();
    $other = ScheduledNotification::factory()->create();
    $run = Erasing::run('retention', 'retention.doctor_applications.rejected_days', '180');

    Erasing::erase($doctor, $run);

    $lines = collect(Erasing::log($run))->where('data_type', 'scheduled_notifications');
    expect(ScheduledNotification::query()->pluck('id')->all())->toBe([$other->id])
        ->and($lines->pluck('record_id')->all())->toEqualCanonicalizing([$first->id, $again->id])
        ->and($lines->pluck('method')->unique()->values()->all())->toBe(['deleted']);
});

it('keeps the evidence, which holds ids and no name', function (): void {
    ['doctor' => $doctor] = Erasing::everywhere();

    Erasing::erase($doctor);

    foreach (['doctor_approval_reviews', 'doctor_status_history', 'doctor_consent_records'] as $table) {
        $ids = DB::table($table)->where('doctor_id', $doctor->id)->pluck('id');
        expect($ids)->toHaveCount(1, $table)
            ->and(Erasing::rowText($table, (string) $ids[0]))->not->toContain(Erasing::NAME);
    }
});

it('takes every file out of the storage: each page, the photo and its small copy', function (): void {
    ['doctor' => $doctor, 'files' => $files] = Erasing::everywhere();
    expect($files)->toHaveCount(4);

    Erasing::erase($doctor);

    foreach ($files as $file) {
        expect(ApplyFixtures::objectExists($file))->toBeFalse()
            ->and($file->refresh()->isDeleted())->toBeTrue();
    }
});

it('finds a picture that was taken out of the application earlier and is still in the storage', function (): void {
    ['doctor' => $doctor, 'files' => $files] = Erasing::everywhere();
    DB::table('doctor_credential_files')->where('file_id', $files[1]->id)->delete();

    Erasing::erase($doctor);

    expect(ApplyFixtures::objectExists($files[1]))->toBeFalse();
});

it('writes one log row for each record and each file, all with the values of the run', function (): void {
    ['doctor' => $doctor, 'files' => $files, 'records' => $records] = Erasing::everywhere();
    $run = Erasing::run('retention', 'retention.doctor_applications.rejected_days', '180');

    Erasing::erase($doctor, $run);

    $log = collect(Erasing::log($run));
    $deleted = $log->where('method', 'deleted')->groupBy('data_type')->map(fn ($rows) => $rows->pluck('record_id')->all());
    foreach ([...$records, 'files' => array_map(fn (StoredFile $file): string => $file->id, $files)] as $table => $ids) {
        expect($deleted[$table] ?? [])->toEqualCanonicalizing($ids, $table);
    }
    expect($log->where('method', 'tombstoned')->map(fn (object $row): array => [$row->data_type, $row->record_id])->values()->all())
        ->toBe([['doctors', $doctor->id], ['users', $doctor->user_id]])
        ->and($log->map(fn (object $row): array => [$row->trigger, $row->rule_key, $row->rule_value, $row->person_id])->unique()->values()->all())
        ->toBe([['retention', 'retention.doctor_applications.rejected_days', '180', null]])
        ->and($log->where('files_deleted', 1)->pluck('data_type')->unique()->values()->all())->toBe(['files']);
});

it('puts one line in the audit log, with who had moved the day and no word of the applicant', function (): void {
    $reviewer = AccessFixtures::staff(['ML']);
    $doctor = Erasing::application('rejected', ['erase_after' => '2027-01-14 18:00:00+00', 'retention_override_by' => $reviewer->id, 'retention_override_reason' => 'Farida called us']);

    Erasing::erase($doctor);

    $lines = AccessFixtures::audits('doctor.application_erased');
    $text = ApplyFixtures::logText('doctor.application_erased');
    expect($lines)->toHaveCount(1)
        ->and($lines[0]->subject_id)->toBe($doctor->id)
        ->and($text)->toContain($reviewer->id)->toContain('2027-01-14')->toContain('doctors.application.withdrawn')
        ->and($text)->not->toContain('Farida')->not->toContain('1700000123');
});

it('ends the login and frees its number for a new one', function (): void {
    ['doctor' => $doctor] = Erasing::everywhere();
    $user = $doctor->user;
    $phone = (string) $user->phone_enc;
    $hash = (string) $user->phone_hash;

    Erasing::erase($doctor);

    $row = DB::table('users')->where('id', $user->id)->first();
    expect($row->status)->toBe('erased')
        ->and([$row->phone_enc, $row->phone_hash, $row->pin_hash])->toBe([null, null, null])
        ->and(DB::table('device_sessions')->where('user_id', $user->id)->count())->toBe(0);
    $again = FactorsFixtures::user([], kind: 'doctor');
    DB::table('users')->where('id', $again->id)->update(['phone_enc' => $phone, 'phone_hash' => Bytea::literal($hash)]);
    expect(Doctor::factory()->create(['user_id' => $again->id, 'status' => 'draft', 'is_bookable' => false])->exists)->toBeTrue();
});

it('shows the erased login nothing any more', function (): void {
    ['doctor' => $doctor] = Erasing::everywhere('draft');
    ApplyFixtures::signIn($doctor);
    ApplyFixtures::page(ApplyFixtures::FORM)->assertOk();

    Erasing::erase($doctor);
    app('auth')->forgetGuards();

    expect(ApplyFixtures::page(ApplyFixtures::FORM)->getStatusCode())->not->toBe(200);
});

it('touches nothing of the patient login with the same number', function (): void {
    ['doctor' => $doctor] = Erasing::everywhere();
    $patient = Erasing::patientWithTheNumberOf($doctor->user);
    FactorsFixtures::device($patient, current: false);
    $web = FlowsFixtures::webSession($patient, Surface::PatientWeb);
    $of = fn (): array => [
        'login' => Erasing::rowText('users', $patient->id),
        'person' => DB::table('persons')->where('user_id', $patient->id)->get()->all(),
        'roles' => DB::table('user_roles')->where('user_id', $patient->id)->orderBy('id')->get()->all(),
        'devices' => DB::table('device_sessions')->where('user_id', $patient->id)->orderBy('id')->pluck('id')->all(),
        'secrets' => DB::table('user_two_factor')->where('user_id', $patient->id)->count(),
    ];
    $before = $of();

    expect($web)->not->toBe([])
        ->and(Erasing::erase($doctor))->toBe(ErasureOutcome::Erased)
        ->and($of())->toEqual($before);
});

it('never erases an application that is with the reviewers, or a doctor who works or worked', function (string $status): void {
    $doctor = Erasing::application($status);

    expect(fn () => Erasing::erase($doctor))->toThrow(LogicException::class)
        ->and(Erasing::isErased($doctor))->toBeFalse()
        ->and(DB::table('users')->where('id', $doctor->user_id)->value('status'))->not->toBe('erased');
})->with(['applied', 'under_review', 'approved', 'suspended', 'left']);

it('never erases somebody who was approved once, whatever the status says now', function (string $by): void {
    $doctor = Erasing::application('rejected', $by === 'mark' ? ['approved_at' => '2026-01-01 00:00:00+00', 'approved_by' => AccessFixtures::staff(['ML'])->id] : []);
    if ($by === 'history') {
        DB::table('doctor_status_history')->insert(['doctor_id' => $doctor->id, 'from_status' => 'applied', 'to_status' => 'approved', 'changed_at' => '2026-01-01 00:00:00+00']);
    }

    expect(fn () => Erasing::erase($doctor))->toThrow(LogicException::class)
        ->and(Erasing::isErased($doctor))->toBeFalse();
})->with(['mark', 'history']);

it('does nothing when the rule says no under the lock, and nothing the second time', function (): void {
    ['doctor' => $doctor, 'files' => $files] = Erasing::everywhere();

    expect(app(EraseDoctorApplication::class)->handle($doctor->id, fn (): null => null))->toBe(ErasureOutcome::NotDue)
        ->and(DB::table('deletion_logs')->count())->toBe(0)
        ->and(ApplyFixtures::objectExists($files[0]))->toBeTrue();

    Erasing::erase($doctor);
    $rows = DB::table('deletion_logs')->count();
    expect(Erasing::erase($doctor))->toBe(ErasureOutcome::NotDue)
        ->and(DB::table('deletion_logs')->count())->toBe($rows)
        ->and(AccessFixtures::audits('doctor.application_erased'))->toHaveCount(1);
});

describe('a legal hold on a patient with the same number', function (): void {
    beforeEach(function (): void {
        ['doctor' => $this->doctor, 'files' => $this->files] = Erasing::everywhere();
        $this->patient = Erasing::patientWithTheNumberOf($this->doctor->user);
        $this->hold = LegalHold::factory()->create(['person_id' => DB::table('persons')->where('user_id', $this->patient->id)->value('id')]);
    });

    it('stops the erasure: nothing is changed and nothing is written that tells why', function (): void {
        $before = Erasing::rowText('doctors', $this->doctor->id);

        expect(Erasing::erase($this->doctor))->toBe(ErasureOutcome::Kept)
            ->and(Erasing::rowText('doctors', $this->doctor->id))->toBe($before)
            ->and(ApplyFixtures::objectExists($this->files[0]))->toBeTrue()
            ->and(DB::table('deletion_logs')->count())->toBe(0)
            ->and(DB::table('audit_logs')->where('subject_id', $this->doctor->id)->count())->toBe(0);
    });

    it('lets go when the hold is released', function (): void {
        $this->hold->forceFill(['released_at' => $this->clock->now(), 'release_reason' => 'The case is closed', 'released_by' => AccessFixtures::staff(['ADM'])->id])->save();

        expect(Erasing::erase($this->doctor))->toBe(ErasureOutcome::Erased);
    });

    it('does not stop the application of somebody with another number', function (): void {
        expect(Erasing::erase(Erasing::application('draft')))->toBe(ErasureOutcome::Erased);
    });
});

describe('the files after the commit', function (): void {
    beforeEach(function (): void {
        ['doctor' => $this->doctor, 'files' => $this->files] = Erasing::everywhere();
        Queue::fake([DeleteApplicationFilesJob::class]);
        $this->job = function (): DeleteApplicationFilesJob {
            Erasing::erase($this->doctor);

            return Queue::pushed(DeleteApplicationFilesJob::class)->sole();
        };
    });

    it('deletes the others when the storage refuses one, and only the refused one on the next try', function (): void {
        $job = ($this->job)();
        $storage = ErasureFixtures::storageRefuses($this->files[0]->id);

        expect(fn () => app()->call([$job, 'handle']))->toThrow(RuntimeException::class, 'the storage is down')
            ->and(array_map(ApplyFixtures::objectExists(...), $this->files))->toBe([true, false, false, false])
            ->and(DB::table('deletion_logs')->where('data_type', 'files')->pluck('record_id')->all())->not->toContain($this->files[0]->id);

        $storage->down = false;
        app()->call([$job, 'handle']);
        expect(ApplyFixtures::objectExists($this->files[0]))->toBeFalse()
            ->and(DB::table('deletion_logs')->where('data_type', 'files')->count())->toBe(4);
    });

    it('tells operations and the admins when every try failed, and nobody else', function (): void {
        $job = ($this->job)();
        [$operations, $admin, $finance] = [AccessFixtures::staff(['OPS']), AccessFixtures::staff(['ADM']), AccessFixtures::staff(['FIN'])];

        $job->failed(new RuntimeException('the storage is down'));

        expect([$job->tries, AccessFixtures::notices($operations, Erasing::FILES_LEFT), AccessFixtures::notices($admin, Erasing::FILES_LEFT), AccessFixtures::notices($finance, Erasing::FILES_LEFT)])
            ->toBe([3, 1, 1, 0]);
    });

    it('leaves a file alone that another document still points at', function (): void {
        $other = ApplyFixtures::applicant('applied');
        ApplyFixtures::paper($other, 'nid');
        DB::table('doctor_credentials')->where('doctor_id', $other->id)->update(['file_id' => $this->files[0]->id]);

        app()->call([($this->job)(), 'handle']);

        expect(array_map(ApplyFixtures::objectExists(...), $this->files))->toBe([true, false, false, false]);
    });

    it('touches no file while the application is not erased', function (): void {
        $job = new DeleteApplicationFilesJob($this->doctor->id, [$this->files[0]->id]);

        app()->call([$job, 'handle']);

        expect(ApplyFixtures::objectExists($this->files[0]))->toBeTrue();
    });

    it('stands when the queue is away: the application is erased and the error is reported', function (): void {
        Exceptions::fake();
        ErasureFixtures::queueWithoutFiles(DeleteApplicationFilesJob::class);

        expect(Erasing::erase($this->doctor))->toBe(ErasureOutcome::Erased)
            ->and(Erasing::isErased($this->doctor))->toBeTrue();
        Exceptions::assertReported(fn (RuntimeException $away): bool => $away->getMessage() === 'the queue is away');
    });
});

it('writes the name, the number and the bytes of nobody into the job', function (): void {
    ['doctor' => $doctor] = Erasing::everywhere();
    Queue::fake([DeleteApplicationFilesJob::class]);
    Erasing::erase($doctor);

    $payload = serialize(Queue::pushed(DeleteApplicationFilesJob::class)->sole());
    expect($payload)->not->toContain(Erasing::NAME)->not->toContain((string) $doctor->user->phone_enc);
});
