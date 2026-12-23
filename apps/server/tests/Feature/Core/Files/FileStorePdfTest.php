<?php

declare(strict_types=1);

use App\Core\Files\FileRefused;
use App\Core\Files\FileStore;
use App\Core\Files\Models\StoredFile;
use App\Core\Files\ObjectPath;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Modules\Doctors\Actions\Application\UploadCredential;
use App\Modules\Doctors\Models\Doctor;
use Tests\Support\ApplyFixtures;
use Tests\Support\HostilePdf;

/*
 * FileStore::storePdf() (W11-A2): the pages are counted in the store's own check, so a PDF is read through once and no
 * caller tells the store that a file is clean. store() keeps its check for everybody. Runs against the test buckets.
 */

beforeEach(function (): void {
    ApplyFixtures::boot();
    $this->path = ObjectPath::doctorCredential(Doctor::factory()->create()->id);
    /** @return string the reason of the refusal, or 'kept' */
    $this->reason = function (Closure $store): string {
        try {
            $store(app(FileStore::class));
        } catch (FileRefused $refused) {
            return $refused->reason;
        }

        return 'kept';
    };
});

afterEach(fn () => ApplyFixtures::forgetObjects());

function wp11a2_forty(): string
{
    return (new HostilePdf)->object(1, HostilePdf::CATALOG)->object(2, HostilePdf::fortyPages())->pages(HostilePdf::PAGE, listed: true)->end();
}

it('keeps a clean PDF as it was sent and says how many pages it has', function (): void {
    $kept = app(FileStore::class)->storePdf($this->path, ApplyFixtures::upload(wp11a2_forty(), 'my degree.pdf'), maxPages: 40);

    expect($kept->pages)->toBe(40)
        ->and($kept->file->mime)->toBe('application/pdf')
        ->and(app(FileStore::class)->originalName($kept->file))->toBe('my degree.pdf')
        ->and(ApplyFixtures::objectBytes($kept->file))->toBe(wp11a2_forty());
});

it('refuses by itself what the check refuses, whichever way the file comes in', function (string $pdf, string $reason): void {
    expect(($this->reason)(fn (FileStore $files) => $files->storePdf($this->path, $pdf, maxPages: 1000)))->toBe($reason)
        ->and(($this->reason)(fn (FileStore $files) => $files->store($this->path, $pdf)))->toBe($reason)
        ->and(StoredFile::query()->count())->toBe(0);
})->with([
    'a script' => [fn (): string => HostilePdf::onePage()->object(4, '<< /S /JavaScript /JS (app.alert(1)) >>')->end(), 'active_content'],
    'a program' => [fn (): string => HostilePdf::onePage()->object(4, '<< /S /Launch /F (cmd.exe) >>')->end(), 'active_content'],
    'a lock' => [fn (): string => HostilePdf::onePage()->object(4, '<< /Filter /Standard /V 1 >>')->end(' /Encrypt 4 0 R'), 'pdf_encrypted'],
    'nothing to read' => [fn (): string => "%PDF-1.7\nnothing here\n%%EOF\n", 'pdf_unreadable'],
    'no PDF at all' => [fn (): string => '<html><script>alert(1)</script></html>', 'type'],
]);

it('refuses one page too many, another type and a file above the limit', function (): void {
    app(SettingsService::class)->asSystem()->set('uploads.max_original_mb', 2, SettingScope::global(), 'Small for the test');
    $big = HostilePdf::onePage()->raw('%'.str_repeat('x', 2 * 1048576)."\n")->end();

    expect(($this->reason)(fn (FileStore $files) => $files->storePdf($this->path, wp11a2_forty(), maxPages: 39)))->toBe('pdf_pages')
        ->and(($this->reason)(fn (FileStore $files) => $files->storePdf($this->path, ApplyFixtures::picture(), maxPages: 39)))->toBe('type')
        ->and(($this->reason)(fn (FileStore $files) => $files->storePdf($this->path, $big, maxPages: 39)))->toBe('size')
        ->and(StoredFile::query()->count())->toBe(0);
});

it('is the only reader of a PDF that a doctor sends', function (): void {
    $source = (string) file_get_contents((string) (new ReflectionClass(UploadCredential::class))->getFileName());

    expect($source)->toContain('storePdf(')->not->toContain('PdfPageCount')->not->toContain('PdfActiveContent');
});
