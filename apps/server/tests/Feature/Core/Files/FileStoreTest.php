<?php

declare(strict_types=1);

use App\Core\Files\Bucket;
use App\Core\Files\Encryption;
use App\Core\Files\FileRefused;
use App\Core\Files\FileStore;
use App\Core\Files\FileUnavailable;
use App\Core\Files\Models\StoredFile;
use App\Core\Files\ObjectPath;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Accounts\Models\Person;
use Database\Seeders\Core\SettingDefinitionSeeder;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\FactorsFixtures;

/*
 * Runs against the real Garage S3 store, test buckets only (phpunit.xml FILES_BUCKET_*). Every object a test
 * writes is removed in afterEach.
 */

/** The raw bucket, to see what S3 really holds. */
function rawBucket(Bucket $bucket): Filesystem
{
    return Storage::build(['bucket' => $bucket->s3Name(), 'throw' => true] + config('filesystems.disks.s3'));
}

const REPORT_TEXT = 'Dhaka Lab: HbA1c 8.1 percent, patient Rahima Khatun';

/** A catalog whose page tree is object 9, which storePdf() adds. */
const STORE_CATALOG = "1 0 obj << /Type /Catalog /Pages 9 0 R >> endobj\n";

/**
 * A small PDF with a correct xref table, as the PDF check requires, and an empty page tree (object 9). Each object
 * starts "N 0 obj"; $padding (a comment line, say) goes right after the header.
 *
 * @param  list<string>  $objects
 */
function storePdf(array $objects, string $padding = ''): string
{
    $body = "%PDF-1.7\n".$padding;
    $offsets = [];
    foreach ([...$objects, "9 0 obj << /Type /Pages /Kids [] /Count 0 >> endobj\n"] as $object) {
        preg_match('/^(\d+) 0 obj/', $object, $match);
        $offsets[(int) $match[1]] = strlen($body);
        $body .= $object;
    }
    ksort($offsets);
    $xref = "xref\n0 1\n0000000000 65535 f \n";
    foreach ($offsets as $number => $offset) {
        $xref .= "{$number} 1\n".sprintf('%010d 00000 n ', $offset)."\n";
    }
    $size = max(array_keys($offsets)) + 1;

    return $body.$xref."trailer\n<< /Size {$size} /Root 1 0 R >>\nstartxref\n".strlen($body)."\n%%EOF\n";
}

function pdfReport(): string
{
    return storePdf([STORE_CATALOG, '2 0 obj ('.REPORT_TEXT.") endobj\n"]);
}

beforeEach(function (): void {
    $this->cacheDir = storage_path('framework/cache/test-files-'.bin2hex(random_bytes(4)));
    config(['cache.default' => 'file', 'cache.stores.file.path' => $this->cacheDir]);

    $this->clock = TestClock::install('2027-01-15 06:00:00');
    $this->seed(SettingDefinitionSeeder::class);
    $this->user = User::factory()->create();
    $this->actingAs($this->user);
    // WP-07 group B: set() now checks the edit permission and the step-up itself; these tests are about other things.
    FactorsFixtures::allowSettings();
    // files.owner_person_id points at a real person since WP-03.
    $this->personId = Person::factory()->create()->id;
    $this->files = app(FileStore::class);

    // A module's route: it loads the row, then lets FileStore check the link and stream.
    Route::get('/_kit/files/{file}', fn (Request $request, string $file) => app(FileStore::class)
        ->serve($request, StoredFile::query()->findOrFail($file), fn (StoredFile $f): bool => true))
        ->name('kit.files.show');
    Route::get('/_kit/denied-files/{file}', fn (Request $request, string $file) => app(FileStore::class)
        ->serve($request, StoredFile::query()->findOrFail($file), fn (StoredFile $f): bool => false))
        ->name('kit.files.denied');
    Route::getRoutes()->refreshNameLookups();
});

afterEach(function (): void {
    foreach (StoredFile::query()->get() as $file) {
        rawBucket($file->bucket)->delete($file->object_key);
    }
    File::deleteDirectory($this->cacheDir);
});

it('keeps a vault upload as ciphertext in S3 and reads back the original', function (): void {
    $file = $this->files->store(ObjectPath::vault($this->personId), pdfReport(), 'HbA1c Jan.pdf', uploadedBy: $this->user->id);

    $raw = rawBucket(Bucket::Vault)->get($file->object_key);
    expect($file->encryption)->toBe(Encryption::Envelope)
        ->and($file->mime)->toBe('application/pdf')
        ->and($file->object_key)->toBe("persons/{$this->personId}/2027/01/{$file->id}")
        ->and($file->owner_person_id)->toBe($this->personId)
        ->and($raw)->not->toBe(pdfReport())
        ->and($raw)->not->toContain('HbA1c')
        ->and($raw)->not->toContain('%PDF')
        ->and($this->files->read(StoredFile::query()->findOrFail($file->id)))->toBe(pdfReport());
});

it('gives every file its own data key, wrapped by the app key, and keeps the name encrypted', function (): void {
    $first = $this->files->store(ObjectPath::vault($this->personId), pdfReport(), 'Blood test.pdf');
    $second = $this->files->store(ObjectPath::vault($this->personId), pdfReport(), 'Blood test.pdf');

    $row = DB::table('files')->where('id', $first->id)->first();
    expect($first->wrapped_data_key)->not->toBe($second->wrapped_data_key)
        ->and(strlen((string) base64_decode((string) decrypt($first->wrapped_data_key, false), true)))->toBe(32)
        ->and($row->original_name_enc)->not->toContain('Blood')
        ->and($this->files->originalName(StoredFile::query()->findOrFail($first->id)))->toBe('Blood test.pdf')
        ->and(StoredFile::query()->findOrFail($first->id)->toArray())->not->toHaveKeys(['wrapped_data_key', 'original_name_enc']);
});

it('stores public media plain and staging under bucket encryption only', function (): void {
    $png = "\x89PNG\r\n\x1A\n".random_bytes(64);
    $logo = $this->files->store(ObjectPath::brand(), $png, 'logo.png');
    $staged = $this->files->store(ObjectPath::staging($this->user->id, (string) Str::uuid7()), pdfReport());

    expect($logo->encryption)->toBe(Encryption::None)
        ->and($logo->wrapped_data_key)->toBeNull()
        ->and(rawBucket(Bucket::PublicMedia)->get($logo->object_key))->toBe($png)
        ->and($staged->encryption)->toBe(Encryption::Bucket)
        ->and($this->files->read($staged))->toBe(pdfReport());
});

// plan-WP-10 T9 (P2): this id stands in a public address for ever; a version 7 id would tell the millisecond of the upload.
it('gives a public file a random id, which does not tell when it was uploaded', function (ObjectPath $path): void {
    $png = "\x89PNG\r\n\x1A\n".random_bytes(64);

    foreach ([$this->files->store($path, $png, 'picture.png'), $this->files->storeGenerated($path, $png, 'image/png')] as $file) {
        expect($file->id)->toMatch('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/')
            ->and($file->object_key)->toEndWith('/'.$file->id)
            ->and($this->files->read(StoredFile::query()->findOrFail($file->id)))->toBe($png);
    }
})->with([
    'the logo' => [ObjectPath::brand()],
    'a website picture' => [ObjectPath::cmsImage()],
    'a picture of one entry' => [ObjectPath::cms('0195b3c6-7f00-7000-8000-000000000001')],
]);

it('keeps an id made from the time of the Clock for a file of a private bucket', function (): void {
    $id = fn (): string => (string) Str::uuid7();
    $made = [
        'vault' => $this->files->store(ObjectPath::vault($this->personId), pdfReport()),
        'staging' => $this->files->store(ObjectPath::staging($this->user->id, $id()), pdfReport()),
        'prescription' => $this->files->storeGenerated(ObjectPath::prescription($id(), 1), 'a pdf', 'application/pdf'),
        'invoice' => $this->files->storeGenerated(ObjectPath::invoice(), 'a pdf', 'application/pdf'),
        'export' => $this->files->storeGenerated(ObjectPath::export($id()), 'a zip', 'application/zip'),
        'recording' => $this->files->storeGenerated(ObjectPath::recordingTrack($id(), $id(), $id(), 'audio', 'EG_test2', 'ogg'), 'OggS', 'audio/ogg'),
    ];
    // Version 7: the first 48 bits are the milliseconds since 1970, then the version.
    $start = sprintf('%012x', $this->clock->now()->getTimestamp() * 1000).'7';

    foreach ($made as $what => $file) {
        expect(str_replace('-', '', $file->id))->toStartWith($start, "the id of a private file ({$what}) keeps its time");
    }
});

it('records the SHA-256 of the plain content and finds duplicates by it', function (): void {
    $content = pdfReport();
    $sha = hash('sha256', $content);
    $first = $this->files->store(ObjectPath::vault($this->personId), $content);
    $second = $this->files->store(ObjectPath::vault($this->personId), $content);
    $elsewhere = $this->files->store(ObjectPath::staging($this->user->id, (string) Str::uuid7()), $content);
    $this->files->store(ObjectPath::vault($this->personId), $content.' other');

    expect($first->sha256)->toBe($sha)
        ->and(StoredFile::query()->findOrFail($first->id)->sha256)->toBe($sha)
        ->and(DB::selectOne("SELECT encode(sha256, 'hex') AS h FROM files WHERE id = ?", [$first->id])->h)->toBe($sha)
        ->and($this->files->duplicates($sha)->pluck('id')->all())->toBe([$first->id, $second->id, $elsewhere->id])
        ->and($this->files->duplicates($sha, Bucket::Vault, $this->personId)->pluck('id')->all())->toBe([$first->id, $second->id]);

    $this->files->delete($second);
    expect($this->files->duplicates($sha, Bucket::Vault)->pluck('id')->all())->toBe([$first->id]);
});

it('reads a SHA-256 back whole when its bytes begin like the hex text form of the database', function (): void {
    $sha = '5c78'.str_repeat('fe', 30);
    $file = $this->files->store(ObjectPath::vault($this->personId), pdfReport());
    DB::statement("UPDATE files SET sha256 = decode(?, 'hex') WHERE id = ?", [$sha, $file->id]);

    expect(StoredFile::query()->findOrFail($file->id)->sha256)->toBe($sha);
});

it('takes the type from the bytes, not from the name or the client', function (): void {
    $png = "\x89PNG\r\n\x1A\n".random_bytes(32);
    $file = $this->files->store(ObjectPath::vault($this->personId), UploadedFile::fake()->createWithContent('scan.pdf', $png));

    expect($file->mime)->toBe('image/png')
        ->and($this->files->originalName($file))->toBe('scan.pdf');
});

it('refuses a program renamed to .pdf and writes nothing', function (): void {
    $exe = "MZ\x90\x00\x03\x00\x00\x00\x04\x00\x00\x00\xFF\xFF".random_bytes(200);
    $upload = UploadedFile::fake()->createWithContent('report.pdf', $exe);

    expect(fn () => $this->files->store(ObjectPath::vault($this->personId), $upload))
        ->toThrow(fn (FileRefused $e) => expect($e->reason)->toBe('type')->and($e->getMessage())->not->toContain('report.pdf'));
    expect(StoredFile::query()->count())->toBe(0)
        ->and(rawBucket(Bucket::Vault)->allFiles("persons/{$this->personId}"))->toBe([]);
});

it('follows the uploads.allowed_types setting', function (): void {
    app(SettingsService::class)->set('uploads.allowed_types', ['application/pdf'], SettingScope::global(), 'PDF only for the pilot');

    expect(fn () => $this->files->store(ObjectPath::vault($this->personId), "\xFF\xD8\xFF\xE0".random_bytes(32)))
        ->toThrow(FileRefused::class, 'image/jpeg is not allowed');
});

it('refuses a PDF with JavaScript in it', function (): void {
    $pdf = "%PDF-1.7\n1 0 obj << /OpenAction << /S /JavaScript /JS (app.alert(1)) >> >> endobj\n%%EOF";

    expect(fn () => $this->files->store(ObjectPath::vault($this->personId), $pdf))
        ->toThrow(fn (FileRefused $e) => expect($e->reason)->toBe('active_content'));
    expect(StoredFile::query()->count())->toBe(0);
});

it('refuses a password-protected PDF with its own reason', function (): void {
    $pdf = "%PDF-1.7\n1 0 obj << /Type /Catalog >> endobj\ntrailer\n<< /Root 1 0 R /Encrypt 2 0 R >>\n%%EOF\n";

    expect(fn () => $this->files->store(ObjectPath::vault($this->personId), $pdf))
        ->toThrow(fn (FileRefused $e) => expect($e->reason)->toBe('pdf_encrypted'));
    expect(StoredFile::query()->count())->toBe(0);
});

it('refuses a PDF whose JavaScript hides in a compressed object stream', function (): void {
    $js = (string) gzcompress('5 0 << /S /JavaScript /JS (app.alert(1)) >>');
    $pdf = "%PDF-1.7\n4 0 obj\n<< /Type /ObjStm /N 1 /First 4 /Filter /FlateDecode /Length ".strlen($js)." >>\nstream\n{$js}\nendstream\nendobj\n%%EOF\n";

    expect(fn () => $this->files->store(ObjectPath::vault($this->personId), $pdf))
        ->toThrow(fn (FileRefused $e) => expect($e->reason)->toBe('active_content'));
    expect(StoredFile::query()->count())->toBe(0);
});

it('keeps a normal compressed PDF', function (): void {
    $content = (string) gzcompress('BT /F1 12 Tf 72 712 Td ('.REPORT_TEXT.') Tj ET');
    $pdf = storePdf([STORE_CATALOG,
        "4 0 obj\n<< /Filter /FlateDecode /Length ".strlen($content)." >>\nstream\n{$content}\nendstream\nendobj\n"]);

    $file = $this->files->store(ObjectPath::vault($this->personId), $pdf);

    expect($file->mime)->toBe('application/pdf')
        ->and($this->files->read($file))->toBe($pdf);
});

it('serves the file under the extension of its real type', function (string $clientName, string $bytes, string $servedName): void {
    $file = $this->files->store(ObjectPath::vault($this->personId), UploadedFile::fake()->createWithContent($clientName, $bytes));

    $response = $this->get($this->files->link($file, 'kit.files.show'));

    expect($response->headers->get('Content-Disposition'))->toBe('attachment; filename='.$servedName);
})->with([
    'html name, png bytes' => ['report.html', "\x89PNG\r\n\x1A\n".str_repeat('p', 32), 'report.png'],
    'no extension, jpeg bytes' => ['scan', "\xFF\xD8\xFF\xE0".str_repeat('j', 32), 'scan.jpg'],
    'two extensions' => ['lab.pdf.exe', storePdf([STORE_CATALOG]), 'lab.pdf.pdf'],
    'only an extension' => ['.htaccess', 'OggS'.str_repeat('o', 32), 'file.ogg'],
    'm4a' => ['voice.mp3', "\x00\x00\x00\x20ftypM4A \x00\x00\x02\x00M4A isommp42isom", 'voice.m4a'],
]);

it('refuses an upload one byte over uploads.max_original_mb and keeps one exactly at it', function (): void {
    app(SettingsService::class)->set('uploads.max_original_mb', 2, SettingScope::global(), 'Small pilot limit');
    $catalog = [STORE_CATALOG];
    // A comment line fills the file to exactly the limit; the offsets in the xref follow it.
    $fill = fn (int $bytes): string => storePdf($catalog, '%'.str_repeat('x', $bytes)."\n");
    $bytes = 2 * 1048576 - strlen($fill(0));
    // The startxref offset gains digits as the file grows: one more step makes the size exact.
    $atLimit = $fill($bytes - (strlen($fill($bytes)) - 2 * 1048576));

    expect(fn () => $this->files->store(ObjectPath::vault($this->personId), $atLimit.'x'))
        ->toThrow(fn (FileRefused $e) => expect($e->reason)->toBe('size')->and($e->getMessage())->toBe('File is larger than 2 MB.'))
        ->and(fn () => $this->files->store(ObjectPath::vault($this->personId), UploadedFile::fake()->create('big.pdf', 3 * 1024)))
        ->toThrow(FileRefused::class, 'larger than 2 MB');

    $kept = $this->files->store(ObjectPath::vault($this->personId), $atLimit);
    expect($kept->size_bytes)->toBe(2 * 1048576)
        ->and($this->files->read($kept))->toBe($atLimit);
});

it('audits store and delete without the name or the hash in clear', function (): void {
    $file = $this->files->store(ObjectPath::vault($this->personId), pdfReport(), 'Rahima HbA1c.pdf', uploadedBy: $this->user->id);
    $this->files->delete($file, 'Patient removed it');

    $rows = DB::table('audit_logs')->where('subject_id', $file->id)->orderBy('occurred_at')->orderBy('id')->get();
    $stored = json_decode((string) $rows[0]->after, true);

    expect($rows->pluck('action')->all())->toBe(['file.stored', 'file.deleted'])
        ->and($rows[0]->subject_type)->toBe('files')
        ->and($stored['bucket'])->toBe('vault')
        ->and($stored['size_bytes'])->toBe($file->size_bytes)
        ->and($stored['original_name'])->toStartWith('hmac-sha256:')
        ->and($stored['sha256'])->toStartWith('hmac-sha256:')
        ->and((string) $rows[0]->after)->not->toContain('Rahima')
        ->and((string) $rows[0]->after)->not->toContain($file->sha256)
        ->and($rows[1]->reason)->toBe('Patient removed it');
});

it('serves a signed link until files.url_minutes have passed, by the Clock', function (): void {
    $file = $this->files->store(ObjectPath::vault($this->personId), pdfReport(), 'HbA1c Jan.pdf');
    $url = $this->files->link($file, 'kit.files.show');

    $this->clock->advance('5 minutes');
    $response = $this->get($url);
    $response->assertOk()
        ->assertHeader('Content-Type', 'application/pdf')
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('Content-Length', (string) strlen(pdfReport()));
    expect($response->streamedContent())->toBe(pdfReport())
        ->and($response->headers->get('Content-Disposition'))->toBe('attachment; filename="HbA1c Jan.pdf"')
        ->and($response->headers->get('Cache-Control'))->toContain('no-store');

    $this->clock->advance('1 second');
    $this->get($url)->assertForbidden();
});

it('takes the link life from the setting', function (): void {
    app(SettingsService::class)->set('files.url_minutes', 1, SettingScope::global(), 'Shorter links');
    $file = $this->files->store(ObjectPath::vault($this->personId), pdfReport());
    $url = $this->files->link($file, 'kit.files.show');

    $this->clock->advance('61 seconds');
    $this->get($url)->assertForbidden();
});

it('refuses a link whose signature, expiry or file was changed', function (): void {
    $file = $this->files->store(ObjectPath::vault($this->personId), pdfReport());
    $other = $this->files->store(ObjectPath::vault($this->personId), pdfReport().'2');
    $url = $this->files->link($file, 'kit.files.show');
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

    $badSignature = preg_replace('/signature=([0-9a-f])/', 'signature='.($query['signature'][0] === 'a' ? 'b' : 'a'), $url);
    $laterExpiry = str_replace('expires='.$query['expires'], 'expires='.((int) $query['expires'] + 3600), $url);
    $otherFile = str_replace($file->id, $other->id, $url);
    $unsigned = strtok($url, '?');

    $this->get($url)->assertOk();
    foreach ([$badSignature, $laterExpiry, $otherFile, $unsigned] as $tampered) {
        $this->get($tampered)->assertForbidden();
    }
});

it('serves nothing when the module says no', function (): void {
    $file = $this->files->store(ObjectPath::vault($this->personId), pdfReport());

    $this->get($this->files->link($file, 'kit.files.denied'))->assertForbidden();
});

it('deletes the object, keeps the row, and serves the file no more', function (): void {
    $file = $this->files->store(ObjectPath::vault($this->personId), pdfReport());
    $url = $this->files->link($file, 'kit.files.show');

    $this->files->delete($file);
    $this->files->delete($file);

    $row = StoredFile::query()->findOrFail($file->id);
    expect($row->deleted_at?->toIso8601String())->toBe('2027-01-15T06:00:00+00:00')
        ->and($file->isDeleted())->toBeTrue()
        ->and(rawBucket(Bucket::Vault)->exists($file->object_key))->toBeFalse()
        ->and(fn () => $this->files->read($row))->toThrow(FileUnavailable::class, 'deleted')
        ->and(fn () => $this->files->link($row, 'kit.files.show'))->toThrow(FileUnavailable::class)
        ->and(DB::table('audit_logs')->where('subject_id', $file->id)->where('action', 'file.deleted')->count())->toBe(1);
    $this->get($url)->assertNotFound();
});

it('refuses to read an object someone changed in the bucket', function (): void {
    $file = $this->files->store(ObjectPath::vault($this->personId), pdfReport());
    $raw = rawBucket(Bucket::Vault)->get($file->object_key);
    rawBucket(Bucket::Vault)->put($file->object_key, substr_replace((string) $raw, chr(ord($raw[40]) ^ 1), 40, 1));

    expect(fn () => $this->files->read($file))->toThrow(FileUnavailable::class, 'authentication');
});

it('plays a recording inline, never as a download', function (): void {
    $ogg = 'OggS'.random_bytes(500);
    $path = ObjectPath::recordingTrack((string) Str::uuid7(), (string) Str::uuid7(), (string) Str::uuid7(), 'audio', 'EG_test1', 'ogg');
    $track = $this->files->storeGenerated($path, $ogg, 'audio/ogg');

    $response = $this->get($this->files->link($track, 'kit.files.show'));

    $response->assertOk()->assertHeader('Content-Disposition', 'inline');
    expect($track->encryption)->toBe(Encryption::Pieces)
        ->and($response->streamedContent())->toBe($ogg);
});

it('refuses an owner that differs from the person in a vault path', function (): void {
    expect(fn () => $this->files->store(ObjectPath::vault($this->personId), pdfReport(), ownerPersonId: (string) Str::uuid7()))
        ->toThrow(InvalidArgumentException::class, 'owner person differs');
});

it('lets the database refuse rows that break the files rules', function (string $column, mixed $value): void {
    $file = $this->files->store(ObjectPath::brand(), "\x89PNG\r\n\x1A\n".random_bytes(16));

    // In a savepoint, so the test transaction stays usable for the cleanup.
    expect(fn () => DB::transaction(fn () => DB::table('files')->where('id', $file->id)->update([$column => $value])))
        ->toThrow(QueryException::class);
})->with([
    'unknown bucket' => ['bucket', 'tmp'],
    'negative size' => ['size_bytes', -1],
    'unknown encryption' => ['encryption', 'rot13'],
    'none outside public media' => ['bucket', 'vault'],
    'key on a plain object' => ['wrapped_data_key', 'not-a-key'],
]);
