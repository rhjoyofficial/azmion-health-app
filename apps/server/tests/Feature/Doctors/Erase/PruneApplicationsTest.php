<?php

declare(strict_types=1);

use App\Core\Database\Partitions;
use App\Core\Files\FileStore;
use App\Core\Files\ObjectPath;
use App\Core\Settings\SettingsService;
use App\Core\Time\DhakaTime;
use App\Modules\Accounts\Models\LegalHold;
use App\Modules\Doctors\Jobs\DeleteApplicationFilesJob;
use App\Modules\Doctors\Jobs\PruneDoctorDraftsJob;
use App\Modules\Doctors\Jobs\PruneRejectedApplicationsJob;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Support\ApplicationWindow;
use App\Modules\Doctors\Support\RejectionDays;
use Database\Seeders\Core\NotificationTemplateSeeder;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Tests\Support\AccessFixtures;
use Tests\Support\ApplicationErasureFixtures as Erasing;
use Tests\Support\ApplyFixtures;
use Tests\Support\ErasureFixtures;

/*
 * The two night jobs that erase applications (plan-WP-11 decision 11, release condition M8): the pictures of a person who is
 * not a doctor here are gone on the day the page names. The job of that morning does it; the day before it does nothing.
 */

beforeEach(function (): void {
    $this->clock = ApplyFixtures::boot();
    ApplyFixtures::templates(Erasing::FILES_LEFT, Erasing::KEPT);
    Erasing::setting('doctors.draft_keep_days', 30);
    Erasing::setting('doctors.reapply_after_days', 30);
    Erasing::setting('retention.doctor_applications.rejected_days', 180);
    Erasing::setting('retention.doctor_applications.max_keep_years', 2);
});

afterEach(function (): void {
    ApplyFixtures::forgetObjects();
});

/** The clock at 03:50 in Dhaka on this day, and both jobs in the order of the night. */
function wp11erase_night(string $day): void
{
    test()->clock->set(DhakaTime::fromDhaka("{$day} 03:50:00"));
    // On the server a scheduled job makes the months of the log tables ahead of time.
    app(Partitions::class)->ensureAll();
    app()->call([new PruneDoctorDraftsJob, 'handle']);
    app()->call([new PruneRejectedApplicationsJob, 'handle']);
}

/** An application nobody touched since this moment. */
function wp11erase_untouched(string $status, string $since): Doctor
{
    $doctor = Erasing::application($status);
    DB::table('doctors')->where('id', $doctor->id)->update(['updated_at' => $since]);

    return $doctor->refresh();
}

/** @return list<string> [rule_key, rule_value, trigger] of the tombstone */
function wp11erase_rule(Doctor $doctor): array
{
    $row = DB::table('deletion_logs')->where('data_type', 'doctors')->where('record_id', $doctor->id)->sole();

    return [$row->rule_key, $row->rule_value, $row->trigger];
}

it('erases a rejected application on the day the page shows, not the day before', function (): void {
    // Rejected at noon on 10 January; 180 days on is 9 July, noon.
    $doctor = Erasing::application('rejected', rejectedAt: '2027-01-10 06:00:00+00');
    $shown = DhakaTime::date(RejectionDays::of($doctor->id, app(SettingsService::class))->eraseAfter);
    expect($shown)->toBe('2027-07-09');

    wp11erase_night('2027-07-08');
    expect(Erasing::isErased($doctor))->toBeFalse();

    wp11erase_night('2027-07-09');
    expect(Erasing::isErased($doctor))->toBeTrue()
        ->and(wp11erase_rule($doctor))->toBe(['retention.doctor_applications.rejected_days', '180', 'retention']);
});

it('erases a draft nobody touched on the day the applicant was told', function (string $status): void {
    $doctor = wp11erase_untouched($status, '2027-01-15 06:00:00+00');
    expect(app(ApplicationWindow::class)->eraseOn($doctor))->toBe('2027-02-14');

    wp11erase_night('2027-02-13');
    expect(Erasing::isErased($doctor))->toBeFalse();

    wp11erase_night('2027-02-14');
    expect(Erasing::isErased($doctor))->toBeTrue()
        ->and(wp11erase_rule($doctor))->toBe(['doctors.draft_keep_days', '30', 'retention']);
})->with(['draft', 'changes_requested']);

it('takes the pictures with it', function (): void {
    ['doctor' => $doctor, 'files' => $files] = Erasing::everywhere();

    wp11erase_night('2027-01-16');

    expect(Erasing::isErased($doctor))->toBeTrue()
        ->and(array_map(ApplyFixtures::objectExists(...), $files))->toBe([false, false, false, false]);
});

it('starts the days of a draft again with every save, an upload too', function (): void {
    $doctor = wp11erase_untouched('draft', '2027-01-15 06:00:00+00');
    $this->clock->set('2027-02-10 06:00:00');
    ApplyFixtures::signIn($doctor);
    ApplyFixtures::send('POST', '/console/application/credentials', ['type' => 'other', 'files' => [ApplyFixtures::upload(ApplyFixtures::picture())]])
        ->assertSessionHasNoErrors();

    wp11erase_night('2027-02-14');
    expect(Erasing::isErased($doctor))->toBeFalse();
    wp11erase_night('2027-03-12');
    expect(Erasing::isErased($doctor))->toBeTrue();
});

it('goes by the day a reviewer chose, earlier or later, and says so in the log', function (string $eraseAfter, string $day, string $before): void {
    $doctor = Erasing::application('rejected', ['erase_after' => $eraseAfter, 'retention_override_by' => AccessFixtures::staff(['ML'])->id, 'retention_override_reason' => 'agreed'],
        '2027-01-10 06:00:00+00');

    wp11erase_night($before);
    expect(Erasing::isErased($doctor))->toBeFalse();

    wp11erase_night($day);
    expect(Erasing::isErased($doctor))->toBeTrue()
        ->and(wp11erase_rule($doctor))->toBe(['doctors.application.retention_override', $day, 'retention']);
})->with([
    // "Keep until 1 March" ends with that day: the first moment of the 2nd in Dhaka.
    'earlier' => ['2027-03-01 18:00:00+00', '2027-03-02', '2027-03-01'],
    'later than the setting' => ['2028-03-01 18:00:00+00', '2028-03-02', '2028-03-01'],
]);

it('keeps nothing beyond the ceiling of years, whatever a reviewer wrote or the setting says', function (?string $eraseAfter): void {
    Erasing::setting('retention.doctor_applications.rejected_days', 3000);
    $values = $eraseAfter === null ? [] : ['erase_after' => $eraseAfter, 'retention_override_by' => AccessFixtures::staff(['ML'])->id, 'retention_override_reason' => 'agreed'];
    $doctor = Erasing::application('rejected', $values, '2027-01-10 06:00:00+00');

    wp11erase_night('2029-01-09');
    expect(Erasing::isErased($doctor))->toBeFalse();
    wp11erase_night('2029-01-10');
    expect(Erasing::isErased($doctor))->toBeTrue();
})->with(['a day of the reviewer' => ['2033-01-01 18:00:00+00'], 'a long setting' => [null]]);

it('counts from the newest rejection', function (): void {
    $doctor = Erasing::application('rejected', rejectedAt: '2026-01-10 06:00:00+00');
    DB::table('doctor_status_history')->insert(['doctor_id' => $doctor->id, 'from_status' => 'applied', 'to_status' => 'rejected', 'changed_at' => '2027-01-10 06:00:00+00']);

    wp11erase_night('2027-07-08');

    expect(Erasing::isErased($doctor))->toBeFalse();
});

it('never touches an application that was sent again, or a doctor who works or worked, however old', function (string $status): void {
    $doctor = wp11erase_untouched($status, '2020-01-01 00:00:00+00');
    if ($status !== 'draft') {
        DB::table('doctor_status_history')->insert(['doctor_id' => $doctor->id, 'from_status' => 'applied', 'to_status' => 'rejected', 'changed_at' => '2020-01-01 00:00:00+00']);
    }

    wp11erase_night('2027-02-14');

    expect(Erasing::isErased($doctor))->toBeFalse();
})->with(['applied', 'under_review', 'approved', 'suspended', 'left']);

it('changes nothing when both jobs run twice', function (): void {
    ['doctor' => $doctor] = Erasing::everywhere();
    wp11erase_night('2027-01-16');
    $state = fn (): array => [DB::table('deletion_logs')->count(), DB::table('audit_logs')->count(), Erasing::rowText('doctors', $doctor->id), Erasing::rowText('users', $doctor->user_id)];
    $once = $state();

    wp11erase_night('2027-01-16');
    wp11erase_night('2027-01-17');

    expect($state())->toBe($once);
});

it('writes one run id for a night', function (): void {
    Erasing::application('rejected');
    Erasing::application('rejected');

    app()->call([new PruneRejectedApplicationsJob, 'handle']);

    $runs = DB::table('deletion_logs')->where('data_type', 'doctors')->pluck('job_run_id');
    expect($runs)->toHaveCount(2)->and($runs->unique())->toHaveCount(1);
});

describe('an application that cannot be erased', function (): void {
    beforeEach(function (): void {
        $this->operations = AccessFixtures::staff(['OPS']);
        $this->told = fn (): int => AccessFixtures::notices($this->operations, Erasing::KEPT);
    });

    it('waits under a legal hold, is asked again every night, and operations hear of it once and not why', function (): void {
        $doctor = Erasing::application('rejected');
        $other = Erasing::application('rejected');
        $patient = Erasing::patientWithTheNumberOf($doctor->user);
        $hold = LegalHold::factory()->create(['person_id' => DB::table('persons')->where('user_id', $patient->id)->value('id')]);
        Log::spy();

        wp11erase_night('2027-01-16');
        wp11erase_night('2027-01-17');
        wp11erase_night('2027-01-18');

        expect([Erasing::isErased($doctor), Erasing::isErased($other), ($this->told)()])->toBe([false, true, 1]);
        $notice = DB::table('notifications')->where('user_id', $this->operations->id)->sole();
        expect(json_decode((string) $notice->data, true))->toBe(['id' => $doctor->id, 'type' => 'doctor_application']);
        Log::shouldNotHaveReceived('info', fn (string $line, array $context = []): bool => str_contains($line.json_encode($context), 'hold'));

        $hold->forceFill(['released_at' => $this->clock->now(), 'release_reason' => 'The case is closed', 'released_by' => AccessFixtures::staff(['ADM'])->id])->save();
        wp11erase_night('2027-01-19');
        expect(Erasing::isErased($doctor))->toBeTrue();
    });

    it('does not stop the others when one row is broken, and is heard', function (): void {
        Exceptions::fake();
        $broken = Erasing::application('rejected');
        $fine = Erasing::application('rejected');
        DB::unprepared("CREATE FUNCTION wp11erase_never() RETURNS trigger LANGUAGE plpgsql AS 'BEGIN IF NEW.id = ''{$broken->id}'' AND NEW.erased_at IS NOT NULL THEN RAISE EXCEPTION ''broken row''; END IF; RETURN NEW; END';
            CREATE TRIGGER wp11erase_never BEFORE UPDATE ON doctors FOR EACH ROW EXECUTE FUNCTION wp11erase_never();");

        wp11erase_night('2027-01-16');
        wp11erase_night('2027-01-17');

        expect([Erasing::isErased($broken), Erasing::isErased($fine), ($this->told)()])->toBe([false, true, 1]);
        Exceptions::assertReported(fn (QueryException $e): bool => str_contains($e->getMessage(), 'broken row'));
    });

    it('has no day because its rejection stands in no history: it stays, and somebody hears of it once', function (): void {
        Exceptions::fake();
        $lost = ApplyFixtures::applicant('rejected');
        $fine = Erasing::application('rejected');

        wp11erase_night('2027-01-16');
        wp11erase_night('2027-01-17');

        expect([Erasing::isErased($lost), Erasing::isErased($fine), ($this->told)()])->toBe([false, true, 1]);
        Exceptions::assertReported(fn (LogicException $e): bool => str_contains($e->getMessage(), $lost->id));
    });

    it('is told to nobody on a quiet night', function (): void {
        Erasing::application('rejected', rejectedAt: '2027-01-10 06:00:00+00');

        wp11erase_night('2027-01-16');

        expect(($this->told)())->toBe(0);
    });
});

describe('a file that outlived its application', function (): void {
    it('goes the next night when its job was lost, with the rule of the erasure in the log', function (): void {
        ['doctor' => $doctor, 'files' => $files] = Erasing::everywhere();
        Exceptions::fake();
        $real = Queue::getFacadeRoot();
        ErasureFixtures::queueWithoutFiles(DeleteApplicationFilesJob::class);
        wp11erase_night('2027-01-16');
        expect(ApplyFixtures::objectExists($files[0]))->toBeTrue();
        Queue::swap($real);

        wp11erase_night('2027-01-17');

        expect(array_map(ApplyFixtures::objectExists(...), $files))->toBe([false, false, false, false]);
        $runs = DB::table('deletion_logs')->whereIn('data_type', ['doctors', 'files'])->get(['job_run_id', 'rule_key', 'rule_value'])->unique();
        expect($runs)->toHaveCount(1);
    });

    it('goes too when an upload was under way in the moment of the erasure', function (): void {
        $doctor = Erasing::application('rejected');
        wp11erase_night('2027-01-16');
        $late = ApplyFixtures::stored($doctor, ObjectPath::doctorCredential($doctor->id), 'a late page', 'image/jpeg');

        wp11erase_night('2027-01-17');

        expect(ApplyFixtures::objectExists($late))->toBeFalse();
    });

    it('is no file of a living application or of another folder', function (): void {
        $erased = Erasing::application('rejected');
        $draft = wp11erase_untouched('draft', '2027-01-15 06:00:00+00');
        $kept = [
            ApplyFixtures::stored($draft, ObjectPath::doctorCredential($draft->id), 'a page', 'image/jpeg'),
            // Uploaded by the erased login, into somebody else's folder: it is not of this application.
            app(FileStore::class)->storeGenerated(ObjectPath::doctorCredential($draft->id), 'a page', 'image/jpeg', createdBy: $erased->user_id),
        ];

        wp11erase_night('2027-01-16');
        wp11erase_night('2027-01-17');

        expect(array_map(ApplyFixtures::objectExists(...), $kept))->toBe([true, true]);
    });
});

it('starts by itself every night in Dhaka, never twice at once', function (string $job, string $when): void {
    $events = collect(app(Schedule::class)->events())->filter(fn (ScheduledEvent $event): bool => $event->description === $job)->values();

    expect($events)->toHaveCount(1)
        ->and($events[0]->expression)->toBe($when)
        ->and((string) $events[0]->timezone)->toBe('Asia/Dhaka')
        ->and($events[0]->withoutOverlapping)->toBeTrue();
})->with([
    'drafts' => [PruneDoctorDraftsJob::class, '45 3 * * *'],
    'rejected' => [PruneRejectedApplicationsJob::class, '50 3 * * *'],
]);

it('has words for operations in both languages that name nobody and give no reason', function (string $locale): void {
    $this->seed(NotificationTemplateSeeder::class);
    $row = DB::table('notification_templates')->where('key', Erasing::KEPT)->where('channel', 'in_app')->where('locale', $locale)->orderByDesc('version')->first();

    expect($row)->not->toBeNull()
        ->and($row->body)->not->toBe('Sample body')
        ->and($row->title.$row->body)->not->toContain('{{')->not->toMatch('/hold|patient|legal|আটক|রোগী/iu');
})->with(['bn', 'en']);
