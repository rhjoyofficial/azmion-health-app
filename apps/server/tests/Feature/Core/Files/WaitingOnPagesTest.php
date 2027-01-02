<?php

declare(strict_types=1);

use App\Core\DataRights\ExportBundle;
use App\Core\Files\Events\FileScanned;
use App\Core\Files\FileStore;
use App\Core\Files\Models\StoredFile;
use App\Core\Files\ObjectPath;
use App\Core\Files\Scan\FileScans;
use App\Core\Files\Scan\ScanState;
use App\Core\Notify\Models\Notification;
use App\Models\User;
use App\Modules\Accounts\Jobs\ExportDataJob;
use App\Modules\Booking\Events\VisitWordsChanged;
use App\Modules\Booking\Models\VoiceNote;
use App\Modules\Booking\Support\VisitFacts;
use App\Modules\Doctors\Http\Support\CredentialFileAnswer;
use App\Modules\Doctors\Http\Support\OwnDocuments;
use App\Modules\Doctors\Http\Support\Review\CredentialRows;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\DoctorCredential;
use App\Modules\Doctors\Models\DoctorCredentialFile;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Vault\DataRights\VaultSection;
use Database\Seeders\Core\NotificationTemplateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Tests\Support\AccessFixtures;
use Tests\Support\AsSmallAccount;
use Tests\Support\BookingFixtures;
use Tests\Support\BookingPagesContract;
use Tests\Support\CalendarFixtures;
use Tests\Support\ContentFixtures;
use Tests\Support\FactorsFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\MyBookingFixtures;
use Tests\Support\OfficeFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\RightsFixtures;
use Tests\Support\RosterFixtures;
use Tests\Support\StandInSection;
use Tests\Support\TestScanner;
use Tests\Support\UploadPictures;
use Tests\Support\VaultFixtures;
use Tests\Support\VaultPapers;

/*
 * plan-WP-25 decision 25, seen from the pages: a file that is still being checked says so, a refused one says that, and neither has a link.
 * What a file leads to (the summary for the doctor, a copy of the data, the notices) waits for the scanner as well.
 */

// What the scanner writes is written by the account of a server, which owns no table.
uses(RefreshDatabase::class, AsSmallAccount::class);

afterEach(fn () => ContentFixtures::removeObjects());

/** A file as somebody sent it, in this state. */
function waitingFile(ObjectPath $path, string $state, string $mime = 'application/pdf', ?User $by = null, ?string $person = null): StoredFile
{
    TestScanner::get()->isThere = false;
    $file = app(FileStore::class)->storeGenerated($path, match ($state) {
        'refused' => UploadPictures::eicar(), 'unchecked' => TestScanner::TOO_DEEP, default => 'bytes as they came'
    }, $mime, 'scan.pdf', $person, $by?->id, isAsItCame: true);
    TestScanner::get()->isThere = true;
    if ($state !== 'waiting') {
        DB::table('files')->where('id', $file->id)->update(['scan_next_at' => '2026-12-01 00:00:00+00']);
        app(FileScans::class)->look($file->id);
    }

    return $file->refresh();
}

it('says on a paper of the vault that the original is being checked, was refused, or could not be checked', function (string $state): void {
    VaultFixtures::boot();
    [$user, $person] = PeopleFixtures::patient();
    $item = VaultPapers::paper($person, 1, ['original_file_id' => waitingFile(ObjectPath::vault($person->id), $state, by: $user, person: $person->id)->id], withBytes: true);
    PeopleFixtures::web($user);
    $props = PeopleFixtures::page("/app/people/{$person->id}/vault/items/{$item->id}")[1];

    expect($props['own']['original'])->toBe(['url' => null, 'check' => $state])
        ->and($props['pages'][0]['url'])->toContain('signature=');
})->with(['waiting', 'refused', 'unchecked']);

it('says it of a PDF of a doctor, to the doctor and to the reviewer, and gives neither a link nor a way to ask for one', function (string $state): void {
    AccessFixtures::boot();
    $login = FactorsFixtures::user(['DOC'], kind: 'doctor');
    $doctor = Doctor::factory()->create(['user_id' => $login->id]);
    $reviewer = AccessFixtures::staff(['ML']);
    $file = waitingFile(ObjectPath::doctorCredential($doctor->id), $state, by: $login);
    $paper = DoctorCredential::factory()->create(['doctor_id' => $doctor->id, 'type' => 'degree_certificate', 'number' => null, 'status' => 'pending', 'file_id' => $file->id]);
    DoctorCredentialFile::factory()->create(['credential_id' => $paper->id, 'file_id' => $file->id]);

    expect(app(OwnDocuments::class)->credentials($login, $doctor, true)[0]['files'][0])->toMatchArray(['link' => null, 'openUntil' => null, 'check' => $state])
        ->and(app(CredentialRows::class)->of($reviewer, $doctor, false)[0]['files'][0])->toMatchArray(['link' => null, 'askLink' => null, 'check' => $state])
        ->and(app(CredentialFileAnswer::class)->link($reviewer, $file))->toBeNull();
})->with(['waiting', 'refused', 'unchecked']);

it('says it of a recording, to the doctor and to the patient, and the app gets the word too', function (string $state): void {
    FlowsFixtures::boot();
    BookingFixtures::shop();
    [$user, $person] = BookingFixtures::signedUp();
    $doctor = RosterFixtures::doctor(['DUT'], 'Farhana Haque');
    $login = RosterFixtures::login($doctor);
    $booking = MyBookingFixtures::paid($user, $person->id, BookingFixtures::slot($doctor->id, '2027-01-17 09:00'));
    $file = waitingFile(ObjectPath::vault($person->id), $state, 'audio/ogg', $user, $person->id);
    $note = VoiceNote::factory()->create(['booking_id' => $booking->id, 'file_id' => $file->id, 'duration_s' => 42]);

    OfficeFixtures::signIn($login, Surface::Console);
    $props = OfficeFixtures::props("/console/bookings/{$booking->id}");
    expect($props['voice'])->toMatchArray(['url' => null, 'check' => $state, 'seconds' => 42])
        ->and(BookingPagesContract::mismatchesFor('console/bookings/show', $props))->toBe([])
        // The helper of the doctor listens to nothing that is not clean.
        ->and(app(VisitFacts::class)->voice($booking->id))->toBeNull();

    $app = PeopleFixtures::app($user);
    app()->forgetScopedInstances();
    app('auth')->forgetGuards();
    $path = "/api/v1/bookings/{$booking->id}/voice-notes/{$note->id}";
    $this->getJson($path, $app)->assertOk()->assertJsonPath('data.check', $state);
    app()->forgetScopedInstances();
    app('auth')->forgetGuards();
    $this->getJson("{$path}/sound", $app)->assertStatus(409);
})->with(['waiting', 'refused', 'unchecked']);

it('tells the helper of the doctor once the recording is clean, the first time only', function (): void {
    FlowsFixtures::boot();
    BookingFixtures::shop();
    [$user, $person] = BookingFixtures::signedUp();
    $booking = MyBookingFixtures::paid($user, $person->id, BookingFixtures::slot(CalendarFixtures::doctor(), '2027-01-17 09:00'));
    $file = waitingFile(ObjectPath::vault($person->id), 'waiting', 'audio/ogg', $user, $person->id);
    VoiceNote::factory()->create(['booking_id' => $booking->id, 'file_id' => $file->id]);
    Event::fake([VisitWordsChanged::class]);

    FileScanned::dispatch($file->id, ScanState::Refused, true);
    FileScanned::dispatch($file->id, ScanState::Clean, false);
    Event::assertNotDispatched(VisitWordsChanged::class);
    FileScanned::dispatch($file->id, ScanState::Clean, true);
    Event::assertDispatched(VisitWordsChanged::class, fn (VisitWordsChanged $told): bool => $told->bookingId === $booking->id);
});

it('scans what a copy of the data carries, and puts a note in the place of what it cannot give', function (): void {
    AccessFixtures::boot();
    Queue::fake([ExportDataJob::class]);
    [$user, $person] = PeopleFixtures::patient('Rahima Begum');
    $files = array_map(fn (string $state): StoredFile => waitingFile(ObjectPath::vault($person->id), $state, by: $user, person: $person->id), ['waiting', 'refused', 'clean']);
    // The first one was never looked at: the export has it looked at itself. Then the scanner goes away for one more.
    DB::table('files')->where('id', $files[0]->id)->update(['scan_next_at' => '2026-12-01 00:00:00+00']);
    $held = waitingFile(ObjectPath::vault($person->id), 'waiting', by: $user, person: $person->id);
    DB::table('files')->where('id', $held->id)->update(['scan_next_at' => '2028-01-01 00:00:00+00']);
    app()->instance(VaultSection::class, new StandInSection('vault.items', function (ExportBundle $bundle) use ($files, $held): void {
        foreach ([...$files, $held] as $at => $file) {
            $bundle->addFile('vault.items', $file->id, "files/{$at}-original.pdf");
        }
    }));
    $job = RightsFixtures::export($user, $person)[1];
    app()->forgetScopedInstances();
    app()->call([new ExportDataJob($job->id), 'handle']);

    $zip = new ZipArchive;
    $path = (string) tempnam(sys_get_temp_dir(), 'wop-');
    file_put_contents($path, app(FileStore::class)->read(StoredFile::query()->findOrFail($job->refresh()->file_id)));
    $zip->open($path);
    $names = array_map(fn (int $at): string => (string) $zip->getNameIndex($at), range(0, $zip->numFiles - 1));
    $refused = (string) $zip->getFromName('files/1-original.pdf.not-included.txt');
    $waits = (string) $zip->getFromName('files/3-original.pdf.not-included.txt');
    $zip->close();
    unlink($path);
    expect(array_slice($names, -4))->toBe(['files/0-original.pdf', 'files/1-original.pdf.not-included.txt', 'files/2-original.pdf', 'files/3-original.pdf.not-included.txt'])
        ->and($refused)->toContain(__('accounts_export.file_refused', [], 'bn'))->toContain(__('accounts_export.file_refused', [], 'en'))
        ->and($waits)->toContain(__('accounts_export.file_waits', [], 'bn'))->toContain(__('accounts_export.file_waits', [], 'en'));
    RightsFixtures::cleanFiles();
});

it('tells whoever sent a refused file what to do, and the admins once a day for each sender, and names no file', function (): void {
    $clock = AccessFixtures::boot();
    (new NotificationTemplateSeeder)->run();
    $admin = AccessFixtures::staff(['ADM'], 'Admin One');
    AccessFixtures::staff(['FIN'], 'Finance One');
    [$user, $person] = PeopleFixtures::patient('Rahima Begum');
    waitingFile(ObjectPath::vault($person->id), 'clean', by: $user, person: $person->id);
    waitingFile(ObjectPath::vault($person->id), 'refused', by: $user, person: $person->id);
    waitingFile(ObjectPath::vault($person->id), 'refused', by: $user, person: $person->id);

    $told = Notification::query()->whereIn('template_key', ['files.refused', 'security.file_refused'])->get();
    expect($told->where('user_id', $user->id)->pluck('template_key')->all())->toBe(['files.refused', 'files.refused'])
        ->and($told->where('user_id', $admin->id)->pluck('template_key')->all())->toBe(['security.file_refused'])
        ->and($told)->toHaveCount(3)
        ->and($told->first()->body_enc)->not->toContain('Eicar')->not->toContain('scan.pdf')->not->toContain('{{');

    waitingFile(ObjectPath::vault($person->id), 'unchecked', by: $user, person: $person->id);
    $unchecked = Notification::query()->whereIn('template_key', ['files.unchecked', 'security.file_unchecked'])->get();
    expect($unchecked->pluck('template_key', 'user_id')->all())->toEqualCanonicalizing([$user->id => 'files.unchecked', $admin->id => 'security.file_unchecked'])
        ->and(mb_strtolower($unchecked->pluck('body_enc')->implode(' ')))->not->toContain('virus')->not->toContain('ভাইরাস');

    $clock->advance('25 hours');
    waitingFile(ObjectPath::vault($person->id), 'refused', by: $user, person: $person->id);
    expect(Notification::query()->where('user_id', $admin->id)->where('template_key', 'security.file_refused')->count())->toBe(2);
});
