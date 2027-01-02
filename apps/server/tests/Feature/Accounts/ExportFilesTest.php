<?php

declare(strict_types=1);

use App\Core\DataRights\ErasureContext;
use App\Core\DataRights\ErasureReport;
use App\Core\DataRights\ExportBundle;
use App\Core\DataRights\PersonDataRegistry;
use App\Core\DataRights\PersonDataSection;
use App\Core\Files\Bucket;
use App\Core\Files\FileStore;
use App\Core\Files\Models\StoredFile;
use App\Core\Files\ObjectPath;
use App\Modules\Accounts\Jobs\ExportDataJob;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\Export\FhirShape;
use App\Modules\Accounts\Support\Export\ZipWriter;
use App\Modules\Accounts\Support\Sections\SectionPart;
use App\Modules\Foundation\Models\ExportJob;
use App\Modules\Vault\DataRights\VaultSection;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\AccessFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\RightsFixtures;

/*
 * Files in a copy of the data (plan-WP-18 decision 51): the pictures and PDFs of a person go into the zip byte for byte,
 * never through the memory as a whole; one that may not go in makes the export fail loudly; and whatever step fails, no
 * file of the export stays behind, in the store or in the temp folder.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    Queue::fake([ExportDataJob::class]);
    $this->ops = AccessFixtures::staff(['OPS'], 'Ops One');
    [$this->user, $this->person] = PeopleFixtures::patient('Rahima Begum');
    DB::table('persons')->where('id', $this->person->id)->update(['preferred_language' => 'en']);
});

afterEach(function (): void {
    RightsFixtures::cleanFiles();
});

/** Puts a section in the place of the one of the Vault, which has its own test. @param Closure(ExportBundle): void $give */
function xfiSection(Closure $give): void
{
    app()->instance(VaultSection::class, new class($give) implements PersonDataSection
    {
        public function __construct(private readonly Closure $give) {}

        public function key(): string
        {
            return 'vault.items';
        }

        public function tables(): array
        {
            return ['person_allergies'];
        }

        public function export(string $personId, ExportBundle $bundle): void
        {
            ($this->give)($bundle);
        }

        public function erase(string $personId, ErasureContext $ctx): ErasureReport
        {
            return new ErasureReport;
        }
    });
}

function xfiPage(Person $owner, string $bytes, string $mime = 'image/jpeg'): StoredFile
{
    return app(FileStore::class)->storeGenerated(ObjectPath::vault($owner->id), $bytes, $mime, 'page', $owner->id);
}

function xfiAsk(): ExportJob
{
    return RightsFixtures::export(test()->user, test()->person)[1];
}

/** One try of the export. @return string|null what it failed with */
function xfiRun(ExportJob $job): ?string
{
    app()->forgetScopedInstances();
    try {
        app()->call([new ExportDataJob($job->id), 'handle']);
    } catch (Throwable $problem) {
        return $problem->getMessage();
    }

    return null;
}

/** The entries of the finished zip in its own order. @return array<string, array{stored: bool, text: string}> */
function xfiEntries(ExportJob $job): array
{
    $path = (string) tempnam(sys_get_temp_dir(), 'xfi-');
    file_put_contents($path, app(FileStore::class)->read(StoredFile::query()->findOrFail($job->refresh()->file_id)));
    $zip = new ZipArchive;
    expect($zip->open($path, ZipArchive::CHECKCONS))->toBeTrue();
    $entries = [];
    for ($index = 0; $index < $zip->numFiles; $index++) {
        $entries[(string) $zip->getNameIndex($index)] = ['stored' => $zip->statIndex($index)['comp_method'] === ZipArchive::CM_STORE, 'text' => (string) $zip->getFromIndex($index)];
    }
    $zip->close();
    unlink($path);

    return $entries;
}

/**
 * The temp files this process holds open. The folder itself is no measure: the tests of other processes write there too. In a parallel run
 * the runner (ParaTest) keeps three files of its own open in the folder paratest_*: they are not ours.
 *
 * @return list<string>
 */
function xfiTempFiles(): array
{
    $open = array_map(fn (string $link): string => (string) @readlink($link), glob('/proc/self/fd/*') ?: []);

    return array_values(array_filter($open, fn (string $path): bool => str_starts_with($path, sys_get_temp_dir()) && ! str_starts_with($path, sys_get_temp_dir().'/paratest_')));
}

function xfiExportFiles(): int
{
    return StoredFile::query()->where('bucket', Bucket::Exports)->whereNull('deleted_at')->count();
}

it('puts the files a section names into the zip, byte for byte and in the order given', function (): void {
    $photo = random_bytes(200_000);
    $pdf = "%PDF-1.7\n".random_bytes(90_000);
    $files = [xfiPage($this->person, $photo), xfiPage($this->person, 'a small second page', 'image/png'), xfiPage($this->person, $pdf, 'application/pdf')];
    xfiSection(function (ExportBundle $bundle) use ($files): void {
        $bundle->put('vault.items', (new SectionPart)->line('vault_item', 'Blood test of March', SectionPart::word('vault_kind.report'), SectionPart::word('pages'), '2')->toArray());
        $bundle->addFile('vault.items', $files[0]->id, 'files/2-1.jpg')->addFile('vault.items', $files[1]->id, 'files/2-2.png')->addFile('vault.items', $files[2]->id, 'files/10-original.pdf');
    });
    $job = xfiAsk();

    expect(xfiRun($job))->toBeNull();

    $entries = xfiEntries($job);
    $names = array_keys($entries);
    expect($job->refresh()->status)->toBe('ready')
        ->and(array_slice($names, 0, 3))->toBe(['README.txt', 'data.json', 'summary.html'])
        ->and(array_slice($names, -3))->toBe(['files/2-1.jpg', 'files/2-2.png', 'files/10-original.pdf'])
        ->and($entries['files/2-1.jpg']['text'] === $photo)->toBeTrue()
        ->and($entries['files/2-2.png']['text'])->toBe('a small second page')
        ->and($entries['files/10-original.pdf']['text'] === $pdf)->toBeTrue()
        // A picture is packed already; packing it again costs time and saves nothing.
        ->and([$entries['files/2-1.jpg']['stored'], $entries['summary.html']['stored']])->toBe([true, false])
        ->and($entries['summary.html']['text'])->toContain('Health records')->toContain('Blood test of March · report · pages · 2')
        ->and($entries['README.txt']['text'])->toContain('files:')
        ->and(xfiTempFiles())->toBe([]);
});

it('has the words of the health records in both languages', function (string $locale, string $section, string $kind): void {
    expect(__('accounts_export.section.vault_items', [], $locale))->toBe($section)
        ->and(__('accounts_export.value.vault_kind.prescription', [], $locale))->toBe($kind)
        ->and(__('accounts_export.readme', [], $locale))->toContain('files:');
    foreach (['report', 'image', 'prescription', 'consult_note', 'lab_result', 'discharge', 'other'] as $word) {
        expect(__("accounts_export.value.vault_kind.{$word}", [], $locale))->not->toContain('accounts_export');
    }
    foreach (['upload', 'consult', 'partner_lab', 'ocr', 'system'] as $word) {
        expect(__("accounts_export.value.vault_source.{$word}", [], $locale))->not->toContain('accounts_export');
    }
})->with([['bn', 'স্বাস্থ্য রেকর্ড', 'কাগজের প্রেসক্রিপশন'], ['en', 'Health records', 'paper prescription']]);

it('has a heading in both languages for every part of the copy, whichever module gives it', function (string $locale): void {
    $keys = array_map(static fn (PersonDataSection $section): string => 'accounts_export.section.'.str_replace('.', '_', $section->key()), app(PersonDataRegistry::class)->sections());

    // Without its word the page shows a piece of the English key instead.
    expect(array_values(array_filter($keys, static fn (string $key): bool => ! Lang::has($key, $locale, false))))->toBe([])->and(count($keys))->toBeGreaterThan(7);
})->with(['en', 'bn']);

it('fails the whole export for a file that may not go in, and leaves none out in silence', function (Closure $file, string $says): void {
    $good = xfiPage($this->person, 'a good page');
    $bad = $file->call($this);
    xfiSection(fn (ExportBundle $bundle) => $bundle->addFile('vault.items', $good->id, 'files/1-1.jpg')->addFile('vault.items', $bad, 'files/private-title.jpg'));
    $job = xfiAsk();

    $problem = xfiRun($job);
    (new ExportDataJob($job->id))->failed(null);

    expect($problem)->toContain('vault.items')->toContain($says)
        ->and($problem)->not->toContain('private-title')
        ->and(xfiExportFiles())->toBe(0)
        ->and($job->refresh()->status)->toBe('failed')
        ->and($job->file_id)->toBeNull()
        ->and(AccessFixtures::notices($this->ops, 'accounts.export_failed'))->toBe(1)
        ->and(AccessFixtures::notices($this->user, 'accounts.export_ready'))->toBe(0);
})->with([
    'a file of another person' => [fn (): string => xfiPage(PeopleFixtures::patient('Other One')[1], 'their page')->id, 'another person'],
    'a file nobody owns' => [fn (): string => app(FileStore::class)->storeGenerated(ObjectPath::identityEvidence((string) Str::uuid7()), 'an id photo', 'image/jpeg')->id, 'another person'],
    'a file of another bucket' => [fn (): string => app(FileStore::class)->storeGenerated(ObjectPath::invoice(), '%PDF-1.7', 'application/pdf', ownerPersonId: $this->person->id)->id, 'bucket'],
    'a deleted file' => [function (): string {
        $file = xfiPage($this->person, 'gone');
        app(FileStore::class)->delete($file);

        return $file->id;
    }, 'deleted'],
    'a file that is not there' => [fn (): string => strtolower((string) Str::uuid7()), 'unknown'],
]);

it('leaves nothing behind when a file cannot be read half way, and the next try succeeds', function (): void {
    $first = xfiPage($this->person, random_bytes(300_000));
    $second = xfiPage($this->person, random_bytes(300_000));
    $bucket = Storage::build(['bucket' => $second->bucket->s3Name(), 'throw' => true] + config('filesystems.disks.s3'));
    $sealed = (string) $bucket->get($second->object_key);
    $bucket->put($second->object_key, substr($sealed, 0, 200_000));
    xfiSection(fn (ExportBundle $bundle) => $bundle->addFile('vault.items', $first->id, 'files/1-1.jpg')->addFile('vault.items', $second->id, 'files/1-2.jpg'));
    $job = xfiAsk();

    expect(xfiRun($job))->not->toBeNull()
        ->and($job->refresh()->status)->toBe('queued')
        ->and(xfiExportFiles())->toBe(0)
        ->and(xfiTempFiles())->toBe([]);

    $bucket->put($second->object_key, $sealed);
    expect(xfiRun($job))->toBeNull()
        ->and($job->refresh()->status)->toBe('ready')
        ->and(xfiExportFiles())->toBe(1);
});

it('refuses a copy that is too big for one zip before it reads a single file', function (Closure $give): void {
    // The rows are there, the objects are not: reading one would fail with other words.
    $give->call($this);
    $job = xfiAsk();

    expect(xfiRun($job))->toContain('too big for one zip')
        ->and(xfiExportFiles())->toBe(0);
})->with([
    'too many bytes' => [function (): void {
        $files = array_map(fn (string $text): StoredFile => xfiPage($this->person, $text), ['one', 'two']);
        RightsFixtures::cleanFiles();
        DB::table('files')->whereIn('id', array_column($files, 'id'))->update(['size_bytes' => 1_750_000_001]);
        xfiSection(fn (ExportBundle $bundle) => $bundle->addFile('vault.items', $files[0]->id, 'files/1-1.jpg')->addFile('vault.items', $files[1]->id, 'files/1-2.jpg'));
    }],
    'too many files' => [function (): void {
        xfiSection(function (ExportBundle $bundle): void {
            foreach (range(1, 60_001) as $number) {
                $bundle->addFile('vault.items', '01900000-0000-7000-8000-000000000001', "files/{$number}-1.jpg");
            }
        });
    }],
]);

it('takes only a plain relative name, once', function (string $name): void {
    $bundle = (new ExportBundle)->addFile('vault.items', '01900000-0000-7000-8000-000000000001', 'files/1-1.jpg');

    expect(fn () => $bundle->addFile('vault.items', '01900000-0000-7000-8000-000000000002', $name))->toThrow(LogicException::class)
        ->and($bundle->files())->toBe([['section' => 'vault.items', 'fileId' => '01900000-0000-7000-8000-000000000001', 'name' => 'files/1-1.jpg']]);
})->with([
    'empty' => [''], 'from the root' => ['/etc/passwd'], 'out of the folder' => ['files/../../run.sh'], 'a dot folder' => ['./1.jpg'], 'a drive' => ['C:/1.jpg'],
    'a back slash' => ['files\\1.jpg'], 'an empty folder' => ['files//1.jpg'], 'a folder' => ['files/'], 'a line break' => ["files/1.jpg\n"], 'a hidden file' => ['files/.bashrc'],
    'a typed title' => ['files/রিপোর্ট.jpg'], 'used already' => ['files/1-1.jpg'], 'used already, for Windows' => ['FILES/1-1.JPG'],
]);

it('fails when a file takes the name of a text of the export', function (string $name): void {
    $page = xfiPage($this->person, 'a page');
    xfiSection(function (ExportBundle $bundle) use ($page, $name): void {
        $bundle->put('vault.items', ['files' => ['notes/one.txt' => 'A text']]);
        $bundle->addFile('vault.items', $page->id, $name);
    });

    expect(xfiRun(xfiAsk()))->toContain('vault.items')->toContain('files');
})->with(['data.json', 'Summary.html', 'notes/one.txt']);

it('writes its zip to a file without a name, so a worker that is killed leaves nothing in the temp folder', function (): void {
    $zip = new ZipWriter(CarbonImmutable::parse('2027-01-15 06:00:00'));
    $zip->add('a.txt', str_repeat('health ', 100))->addStored('b.bin', ['one', 'two'], 6);

    expect(xfiTempFiles())->toHaveCount(1)
        ->and(xfiTempFiles()[0])->toEndWith('(deleted)');
    $files = RightsFixtures::unzip((string) stream_get_contents($zip->finish()));
    $zip->close();
    expect(xfiTempFiles())->toBe([])
        ->and($files)->toBe(['a.txt' => str_repeat('health ', 100), 'b.bin' => 'onetwo'])
        ->and(fn () => (new ZipWriter(CarbonImmutable::parse('2027-01-15')))->addStored('c.bin', ['one'], 6))->toThrow(RuntimeException::class, 'size');
});

it('makes a copy with 100 pages in less than 64 MB of memory and far below the time of the job', function (): void {
    $page = random_bytes(700_000);
    $files = array_map(fn (int $number): StoredFile => xfiPage($this->person, $page), range(1, 100));
    xfiSection(function (ExportBundle $bundle) use ($files): void {
        foreach ($files as $index => $file) {
            $bundle->addFile('vault.items', $file->id, "files/1-{$index}.jpg");
        }
    });
    $job = xfiAsk();
    gc_collect_cycles();
    memory_reset_peak_usage();
    $before = memory_get_usage();
    $began = hrtime(true);

    expect(xfiRun($job))->toBeNull();

    expect(memory_get_peak_usage() - $before)->toBeLessThan(64 * 1024 * 1024)
        ->and((hrtime(true) - $began) / 1e9)->toBeLessThan(60)
        ->and($job->refresh()->status)->toBe('ready')
        ->and(StoredFile::query()->findOrFail($job->file_id)->size_bytes)->toBeGreaterThan(70_000_000);
});

it('knows the shape of a document, of a value and of a referral', function (array $resource, array $errors): void {
    $patient = ['resourceType' => 'Patient', 'id' => 'p1', 'name' => [['text' => 'Rahima']]];
    $bundle = fn (array $resource): array => ['resourceType' => 'Bundle', 'type' => 'collection', 'entry' => [['resource' => $patient], ['resource' => ['id' => 'x', ...$resource]]]];

    $shape = FhirShape::check($bundle($resource));

    expect($shape['errors'])->toBe(array_map(fn (string $field): string => $resource['resourceType'].'/x: '.$field, $errors))
        ->and($shape['valid'])->toBe($errors === []);
})->with(function (): array {
    $document = ['resourceType' => 'DocumentReference', 'status' => 'current', 'subject' => ['reference' => 'Patient/p1'], 'type' => ['text' => 'report'], 'date' => '2027-01-15T06:00:00Z',
        'content' => [['attachment' => ['contentType' => 'image/jpeg', 'url' => 'files/1-1.jpg']]]];
    $value = ['resourceType' => 'Observation', 'status' => 'final', 'subject' => ['reference' => 'Patient/p1'], 'code' => ['text' => 'Glucose'], 'effectiveDateTime' => '2027-01-15',
        'valueQuantity' => ['value' => 5.4, 'unit' => 'mmol/L']];
    $asked = ['resourceType' => 'ServiceRequest', 'status' => 'draft', 'intent' => 'proposal', 'subject' => ['reference' => 'Patient/p1']];

    return [
        'a document' => [$document, []],
        'a value' => [$value, []],
        'a value with its moment, as a text' => [['effectiveDateTime' => '2027-01-15T06:00:00Z', 'valueString' => 'positive'] + array_diff_key($value, ['valueQuantity' => 1]), []],
        'a document of somebody else' => [['subject' => ['reference' => 'Patient/p2']] + $document, ['subject.reference']],
        'a document with an unknown status' => [['status' => 'active'] + $document, ['status']],
        'a document without content' => [['content' => []] + $document, ['content']],
        'a document whose content has no file' => [['content' => [['format' => 'x']]] + $document, ['content']],
        'a document with an empty type' => [['type' => []] + $document, ['type']],
        'a document with a day for its moment' => [['date' => '2027-01-15'] + $document, ['date']],
        'a value of somebody else' => [['subject' => []] + $value, ['subject.reference']],
        'a value with an unknown status' => [['status' => 'current'] + $value, ['status']],
        'a value without a code' => [['code' => []] + $value, ['code']],
        'a value that is no number' => [['valueQuantity' => ['value' => '5.4', 'unit' => 'mmol/L']] + $value, ['valueQuantity']],
        'a value without a unit' => [['valueQuantity' => ['value' => 5.4]] + $value, ['valueQuantity']],
        'a referral' => [$asked, []],
        'a referral of somebody else' => [['subject' => ['reference' => 'Patient/p2']] + $asked, ['subject.reference']],
        'a referral with an unknown status' => [['status' => 'proposed'] + $asked, ['status']],
        'a referral without an intent' => [array_diff_key($asked, ['intent' => 1]), ['intent']],
        'a value with a broken day' => [['effectiveDateTime' => 'yesterday'] + $value, ['effectiveDateTime']],
    ];
});
