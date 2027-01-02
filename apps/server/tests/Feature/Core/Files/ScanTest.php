<?php

declare(strict_types=1);

use App\Core\Files\Bucket;
use App\Core\Files\Events\FileScanned;
use App\Core\Files\FileNotChecked;
use App\Core\Files\FileStore;
use App\Core\Files\Jobs\EndRefusedFilesJob;
use App\Core\Files\Jobs\ScanFileJob;
use App\Core\Files\Jobs\ScanWaitingFilesJob;
use App\Core\Files\Models\StoredFile;
use App\Core\Files\ObjectPath;
use App\Core\Files\Scan\FileScans;
use App\Core\Files\Scan\ScanState;
use App\Core\Health\Checks\ScannerCheck;
use App\Core\Queues\QueueName;
use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Accounts\Models\Person;
use Carbon\CarbonImmutable;
use Database\Seeders\Core\SettingDefinitionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Tests\Support\AsSmallAccount;
use Tests\Support\FakeClamd;
use Tests\Support\TestScanner;
use Tests\Support\UploadPictures;

/*
 * plan-WP-25 decision 25 (CR-22): a file that is kept as it came goes to nobody before the scanner found it clean. The store and its doors,
 * with the scanner of the tests; the client of the real one is in ClamdScannerTest.
 */

// What the scanner writes is written by the account of a server, which owns no table.
uses(RefreshDatabase::class, AsSmallAccount::class);

beforeEach(function (): void {
    $this->seed(SettingDefinitionSeeder::class);
    $this->clock = TestClock::install('2027-01-15 06:00:00');
    $this->files = app(FileStore::class);
    $this->user = User::factory()->create();
    $this->person = Person::factory()->create();
});

afterEach(function (): void {
    foreach (StoredFile::query()->get() as $file) {
        Storage::build(['bucket' => $file->bucket->s3Name()] + config('filesystems.disks.s3'))->delete($file->object_key);
    }
});

/** A sound the store takes as it is, with these words in it. */
function scanSound(string $words = 'the knee hurts'): string
{
    return "OggS\0".str_repeat("\0", 23)."OpusHead{$words}";
}

/** Kept as it came, while nobody looks at it. */
function scanWaiting(string $words = 'the knee hurts'): StoredFile
{
    TestScanner::get()->isThere = false;
    $file = test()->files->store(ObjectPath::vault(test()->person->id), scanSound($words), uploadedBy: test()->user->id);
    TestScanner::get()->isThere = true;

    return $file->refresh();
}

/** @return array<string, Closure(StoredFile): mixed> every way the content leaves the store */
function scanWaysOut(): array
{
    Route::get('/scan-test/{file}', fn () => null)->name('scan.test');

    return [
        'read' => fn (StoredFile $file): string => test()->files->read($file),
        'chunks' => fn (StoredFile $file): mixed => test()->files->chunks($file),
        'link' => fn (StoredFile $file): string => test()->files->link($file, 'scan.test'),
    ];
}

it('keeps a file waiting until the scanner said clean, and hands it out by no way before that', function (): void {
    $file = scanWaiting();
    expect($file->scan_state)->toBe(ScanState::Waiting)->and($file->scanned_at)->toBeNull();
    foreach (scanWaysOut() as $out) {
        expect(fn () => $out($file))->toThrow(FileNotChecked::class);
    }

    $this->clock->advance('2 minutes');
    (new ScanWaitingFilesJob)->handle(app(FileScans::class));

    $file->refresh();
    expect($file->scan_state)->toBe(ScanState::Clean)
        ->and($file->scanned_at?->equalTo($this->clock->now()))->toBeTrue()
        ->and($file->scan_signatures)->toBe('1.5.5/27885')
        ->and($file->scan_signatures_at)->not->toBeNull()
        ->and($this->files->read($file))->toBe(scanSound());
});

it('asks the database and not the copy of the row in the hand', function (): void {
    $file = $this->files->store(ObjectPath::vault($this->person->id), scanSound(), uploadedBy: $this->user->id)->refresh();
    expect($this->files->read($file))->toBe(scanSound());
    DB::table('files')->where('id', $file->id)->update(['scan_state' => 'refused', 'scan_found' => 'Found-Later']);

    expect(fn () => $this->files->read($file))->toThrow(FileNotChecked::class);
});

it('stops a signed link that was given out before the file was refused', function (): void {
    $file = $this->files->store(ObjectPath::vault($this->person->id), scanSound(), uploadedBy: $this->user->id)->refresh();
    Route::get('/scan-test/{file}', fn (Request $request, string $file) => test()->files->serve($request, StoredFile::query()->findOrFail($file), fn () => true))->name('scan.test');
    Route::getRoutes()->refreshNameLookups();
    $link = $this->files->link($file, 'scan.test');
    $this->get($link)->assertOk();
    DB::table('files')->where('id', $file->id)->update(['scan_state' => 'refused', 'scan_found' => 'Found-Later']);

    $this->get($link)->assertStatus(409);
    expect(is_subclass_of(FileNotChecked::class, ConflictHttpException::class))->toBeTrue();
});

it('scans in a job of its own queue, never in the request', function (): void {
    Queue::fake();
    $file = $this->files->store(ObjectPath::vault($this->person->id), scanSound(), uploadedBy: $this->user->id);

    Queue::assertPushedOn(QueueName::Scans->value, ScanFileJob::class, fn (ScanFileJob $job): bool => $job->fileId === $file->id);
    expect(TestScanner::get()->seen)->toBe(0)->and($file->refresh()->scan_state)->toBe(ScanState::Waiting);
});

it('takes what we made ourselves as it is, and scans a kept file from outside', function (): void {
    Queue::fake();
    $own = $this->files->storeGenerated(ObjectPath::invoice(), 'a pdf of ours', 'application/pdf');
    $foreign = $this->files->storeGenerated(ObjectPath::bankFile(), 'from the bank', 'application/octet-stream', isAsItCame: true);

    expect($own->refresh()->scan_state)->toBe(ScanState::NotNeeded)->and($this->files->read($own))->toBe('a pdf of ours')
        ->and($foreign->refresh()->scan_state)->toBe(ScanState::Waiting);
    Queue::assertPushed(ScanFileJob::class, 1);
});

it('refuses a file with something in it for good, tells it once, and never opens it again', function (): void {
    Event::fake([FileScanned::class]);
    $file = $this->files->store(ObjectPath::vault($this->person->id), scanSound(UploadPictures::eicar()), uploadedBy: $this->user->id)->refresh();

    expect($file->scan_state)->toBe(ScanState::Refused)->and($file->scan_found)->toBe('Eicar-Signature')
        ->and($this->files->stateOf($file))->toBe(ScanState::Refused);
    foreach (scanWaysOut() as $out) {
        expect(fn () => $out($file))->toThrow(FileNotChecked::class);
    }
    Event::assertDispatchedTimes(FileScanned::class, 1);
    Event::assertDispatched(FileScanned::class, fn (FileScanned $told): bool => $told->fileId === $file->id && $told->state === ScanState::Refused && $told->isFirst);
    expect(DB::table('audit_logs')->where('action', 'file.refused')->where('subject_id', $file->id)->count())->toBe(1);

    $this->clock->advance('100 days');
    app(FileScans::class)->look($file->id);
    expect(TestScanner::get()->seen)->toBe(1);
});

it('hands out nothing that the scanner could not read to the end, and calls it that and not refused', function (): void {
    Event::fake([FileScanned::class]);
    $file = $this->files->store(ObjectPath::vault($this->person->id), scanSound(TestScanner::TOO_DEEP), uploadedBy: $this->user->id)->refresh();

    expect($file->scan_state)->toBe(ScanState::Unchecked)->and($file->scan_found)->toBe('Heuristics.Limits.Exceeded.MaxRecursion')
        ->and($this->files->stateOf($file))->toBe(ScanState::Unchecked);
    foreach (scanWaysOut() as $out) {
        expect(fn () => $out($file))->toThrow(FileNotChecked::class);
    }
    Event::assertDispatched(FileScanned::class, fn (FileScanned $told): bool => $told->state === ScanState::Unchecked);
    expect(DB::table('audit_logs')->where('subject_id', $file->id)->where('action', 'file.unchecked')->count())->toBe(1);
});

it('asks the scanner for a proof first, then every ten minutes and for new signatures, not for every file', function (): void {
    foreach (range(1, 3) as $number) {
        $this->files->store(ObjectPath::vault($this->person->id), scanSound("number {$number}"), uploadedBy: $this->user->id);
    }
    expect(TestScanner::get()->proofs)->toBe(1)->and(TestScanner::get()->seen)->toBe(3);

    $this->clock->advance('11 minutes');
    (new ScanWaitingFilesJob)->handle(app(FileScans::class));
    expect(TestScanner::get()->proofs)->toBe(2);

    TestScanner::get()->version = '1.5.5/27886';
    (new ScanWaitingFilesJob)->handle(app(FileScans::class));
    (new ScanWaitingFilesJob)->handle(app(FileScans::class));
    expect(TestScanner::get()->proofs)->toBe(3);
});

it('believes no scanner that passes files over, and the health page says so at once', function (): void {
    $file = scanWaiting();
    TestScanner::get()->isSound = false;
    $this->clock->advance('2 minutes');
    (new ScanWaitingFilesJob)->handle(app(FileScans::class));
    app(FileScans::class)->look($file->id);

    expect($file->refresh()->scan_state)->toBe(ScanState::Waiting)->and($file->scan_tries)->toBe(0)->and(TestScanner::get()->seen)->toBe(0)
        ->and(fn () => app(ScannerCheck::class)->run())->toThrow(RuntimeException::class, 'did not read to the end');

    TestScanner::get()->isSound = true;
    $this->clock->advance('2 minutes');
    (new ScanWaitingFilesJob)->handle(app(FileScans::class));
    app(ScannerCheck::class)->run();
    expect($file->refresh()->scan_state)->toBe(ScanState::Clean);
});

it('deletes a refused file after the days of the setting, and keeps the line that says so', function (string $words, string $state): void {
    $file = $this->files->store(ObjectPath::vault($this->person->id), scanSound($words), uploadedBy: $this->user->id);
    $this->clock->advance('6 days');
    app()->call([new EndRefusedFilesJob, 'handle']);
    expect($file->refresh()->isDeleted())->toBeFalse();

    $this->clock->advance('25 hours');
    app()->call([new EndRefusedFilesJob, 'handle']);
    $file->refresh();
    expect($file->isDeleted())->toBeTrue()->and($file->scan_state->value)->toBe($state)
        ->and(Storage::build(['bucket' => Bucket::Vault->s3Name()] + config('filesystems.disks.s3'))->exists($file->object_key))->toBeFalse();
})->with([[fn (): string => UploadPictures::eicar(), 'refused'], [TestScanner::TOO_DEEP, 'unchecked']]);

it('keeps a refused file of somebody under a legal hold', function (): void {
    $file = $this->files->store(ObjectPath::vault($this->person->id), scanSound(UploadPictures::eicar()), uploadedBy: $this->user->id);
    DB::table('legal_holds')->insert(['person_id' => $this->person->id, 'reason' => 'a court asked for these files', 'placed_by' => $this->user->id, 'placed_at' => $this->clock->now()->format('Y-m-d H:i:s.uP')]);
    $this->clock->advance('30 days');
    app()->call([new EndRefusedFilesJob, 'handle']);

    expect($file->refresh()->isDeleted())->toBeFalse();
});

it('lets files wait while the scanner is away, and takes them up when it is back', function (): void {
    $file = scanWaiting();
    TestScanner::get()->isThere = false;
    foreach (range(1, 3) as $minute) {
        $this->clock->advance('1 minute');
        (new ScanWaitingFilesJob)->handle(app(FileScans::class));
    }
    expect($file->refresh()->scan_state)->toBe(ScanState::Waiting)
        // The scanner was away: that is no failure of the file.
        ->and($file->scan_tries)->toBe(0);

    TestScanner::get()->isThere = true;
    $this->clock->advance('2 minutes');
    (new ScanWaitingFilesJob)->handle(app(FileScans::class));
    expect($file->refresh()->scan_state)->toBe(ScanState::Clean);
});

it('believes no scanner whose signatures are too old', function (): void {
    TestScanner::get()->madeAt = CarbonImmutable::parse('2027-01-09 00:00:00');
    $file = $this->files->store(ObjectPath::vault($this->person->id), scanSound(), uploadedBy: $this->user->id);
    expect($file->refresh()->scan_state)->toBe(ScanState::Waiting)->and(TestScanner::get()->seen)->toBe(0);

    TestScanner::get()->madeAt = CarbonImmutable::parse('2027-01-11 00:00:00');
    $this->clock->advance('2 minutes');
    (new ScanWaitingFilesJob)->handle(app(FileScans::class));
    expect($file->refresh()->scan_state)->toBe(ScanState::Clean);
});

it('scans a clean file again when it is asked for long after its signatures, and not before', function (): void {
    $file = $this->files->store(ObjectPath::vault($this->person->id), scanSound(), uploadedBy: $this->user->id)->refresh();
    $this->clock->advance('29 days');
    $this->files->read($file);
    expect(TestScanner::get()->seen)->toBe(1);

    $this->clock->advance('2 days');
    Queue::fake();
    expect($this->files->stateOf($file))->toBe(ScanState::Waiting)
        ->and(fn () => $this->files->read($file))->toThrow(FileNotChecked::class);
    Queue::assertPushed(ScanFileJob::class);

    Event::fake([FileScanned::class]);
    app(FileScans::class)->look($file->id);
    expect(TestScanner::get()->seen)->toBe(2)->and($this->files->read($file->refresh()))->toBe(scanSound());
    Event::assertDispatched(FileScanned::class, fn (FileScanned $told): bool => ! $told->isFirst);
});

it('gives a file that was clean back to the line when it has to be scanned again and the scanner is away', function (): void {
    $file = $this->files->store(ObjectPath::vault($this->person->id), scanSound(), uploadedBy: $this->user->id)->refresh();
    $this->clock->advance('40 days');
    TestScanner::get()->isThere = false;
    app(FileScans::class)->look($file->id);

    expect($file->refresh()->scan_state)->toBe(ScanState::Waiting)->and($file->scan_next_at)->not->toBeNull();
});

it('scans a file once although two workers ask', function (): void {
    $file = scanWaiting();
    $this->clock->advance('2 minutes');
    DB::table('files')->where('id', $file->id)->update(['scan_next_at' => $this->clock->now()->addMinutes(5)->format('Y-m-d H:i:s.uP')]);
    app(FileScans::class)->look($file->id);

    expect(TestScanner::get()->seen)->toBe(0);
});

it('waits longer and longer for a file that cannot be read, and goes on with the others', function (): void {
    $broken = scanWaiting('gone');
    $good = scanWaiting('good');
    Storage::build(['bucket' => Bucket::Vault->s3Name()] + config('filesystems.disks.s3'))->delete($broken->object_key);
    $this->clock->advance('2 minutes');
    (new ScanWaitingFilesJob)->handle(app(FileScans::class));

    $broken->refresh();
    expect($good->refresh()->scan_state)->toBe(ScanState::Clean)
        ->and($broken->scan_state)->toBe(ScanState::Waiting)->and($broken->scan_tries)->toBe(1)
        ->and($broken->scan_next_at?->greaterThan($this->clock->now()))->toBeTrue();
});

it('asks less and less often about a file that the scanner dies of, so that it cannot hold up the others', function (): void {
    $bad = scanWaiting('too much for it');
    TestScanner::get()->diesOf = 'too much for it';

    $waits = [];
    foreach (range(1, 8) as $ignored) {
        $this->clock->advance('61 minutes');
        app(FileScans::class)->look($bad->id);
        $waits[] = (int) $this->clock->now()->diffInMinutes($bad->refresh()->scan_next_at);
    }

    expect($waits)->toBe([2, 4, 8, 16, 32, 60, 60, 60])->and($bad->scan_state)->toBe(ScanState::Waiting);
});

it('takes the longest waiting first and at most so many in one run', function (): void {
    $ids = [];
    foreach (range(1, 4) as $number) {
        $ids[] = scanWaiting("number {$number}")->id;
        $this->clock->advance('1 second');
    }
    $this->clock->advance('2 minutes');
    (new ScanWaitingFilesJob(batch: 2))->handle(app(FileScans::class));

    expect(DB::table('files')->where('scan_state', 'clean')->orderBy('id')->pluck('id')->all())->toBe(array_slice($ids, 0, 2));
});

it('leaves a deleted file alone', function (): void {
    $file = scanWaiting();
    $this->files->delete($file, 'test');
    $this->clock->advance('2 minutes');
    (new ScanWaitingFilesJob)->handle(app(FileScans::class));

    expect(TestScanner::get()->seen)->toBe(0)->and($file->refresh()->scan_state)->toBe(ScanState::Waiting);
});

it('has a green line on the health page only after the scanner answered with fresh signatures', function (): void {
    Cache::forget(ScannerCheck::SEEN);
    $check = app(ScannerCheck::class);
    expect(fn () => $check->run())->toThrow(RuntimeException::class, 'has not answered');

    (new ScanWaitingFilesJob)->handle(app(FileScans::class));
    $check->run();

    $this->clock->advance('4 minutes');
    expect(fn () => $check->run())->toThrow(RuntimeException::class, 'has not answered');

    TestScanner::get()->madeAt = $this->clock->now()->subDays(6);
    (new ScanWaitingFilesJob)->handle(app(FileScans::class));
    expect(fn () => $check->run())->toThrow(RuntimeException::class, 'signatures');
});

it('finds EICAR through the real client, and nothing in a good file', function (): void {
    $clamd = FakeClamd::start($this->clock->now()->subHours(3));
    $bad = $this->files->store(ObjectPath::vault($this->person->id), scanSound(UploadPictures::eicar()), uploadedBy: $this->user->id)->refresh();
    $good = $this->files->store(ObjectPath::vault($this->person->id), scanSound(), uploadedBy: $this->user->id)->refresh();
    $clamd->stop();
    $later = $this->files->store(ObjectPath::vault($this->person->id), scanSound(), uploadedBy: $this->user->id)->refresh();

    expect($bad->scan_state)->toBe(ScanState::Refused)->and($bad->scan_found)->toBe('Eicar-Signature')
        ->and($good->scan_state)->toBe(ScanState::Clean)
        ->and($later->scan_state)->toBe(ScanState::Waiting);
});
