<?php

declare(strict_types=1);

use App\Core\Files\FileStore;
use App\Core\Files\Models\StoredFile;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Core\Time\TestClock;
use App\Modules\Vault\Actions\Uploads\StoreUploadPage;
use App\Modules\Vault\Models\UploadSession;
use App\Modules\Vault\Support\UploadRefused;
use Database\Seeders\Core\SettingDefinitionSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Support\CmsFixtures;
use Tests\Support\ContentFixtures;
use Tests\Support\FactorsFixtures;
use Tests\Support\UploadPictures;

/*
 * What a page upload refuses, and what is left behind (plan-WP-18 decisions 6, 8, 9 and the threat model). A file that is
 * not what it must be ends the whole upload; a page of the wrong size costs that page only. Either way nothing is stored,
 * and a picture that is taken is a new one: no byte of what the phone sent survives.
 */

beforeEach(function (): void {
    TestClock::install();
    $this->seed(SettingDefinitionSeeder::class);
    $this->session = UploadSession::factory()->create(['target_bytes' => 1024 * 1024, 'page_count' => 3]);
    $this->actingAs($this->session->user);
});

afterEach(fn () => ContentFixtures::removeObjects());

/** The refusal of this page, or null when it was stored. */
function uploadRefusal(UploadSession $session, string $bytes, string $name = 'photo.jpg', int $page = 1): ?UploadRefused
{
    try {
        app(StoreUploadPage::class)->handle($session, $page, UploadPictures::upload($bytes, $name));
    } catch (UploadRefused $refused) {
        return $refused;
    }

    return null;
}

/** @return list<string|null> the reasons of the refusals in the audit log, oldest first */
function uploadRefusalAudits(UploadSession $session): array
{
    return DB::table('audit_logs')->where('action', 'vault.upload.refused')->where('subject_id', $session->id)
        ->orderBy('occurred_at')->orderBy('id')->pluck('reason')->all();
}

it('ends the upload when a file is not the picture its name says', function (Closure $bytes, string $name, string $reason): void {
    $refused = uploadRefusal($this->session, $bytes(), $name);

    $row = UploadSession::query()->findOrFail($this->session->id);
    expect($refused?->reason)->toBe($reason)
        ->and($refused->status)->toBe(422)
        ->and($refused->endsSession)->toBeTrue()
        ->and($row->status)->toBe('refused')
        ->and($row->refuse_reason)->toBe($reason)
        ->and(StoredFile::query()->count())->toBe(0)
        ->and(uploadRefusalAudits($this->session))->toBe([$reason]);
})->with([
    'a text file named .jpg' => [fn (): string => "Dear doctor, this is not a picture.\n", 'report.jpg', 'wrong_type'],
    'the EICAR text' => [fn (): string => UploadPictures::eicar(), 'eicar.png', 'wrong_type'],
    'a web page with a script' => [fn (): string => '<html><script>alert(1)</script></html>', 'scan.jpg', 'wrong_type'],
    'a Windows program' => [fn (): string => "MZ\x90\x00".random_bytes(400), 'scan.jpg', 'wrong_type'],
    'an SVG drawing' => [fn (): string => '<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"/>', 'scan.png', 'wrong_type'],
    'a PDF' => [fn (): string => "%PDF-1.7\n1 0 obj << /Type /Catalog >> endobj\n", 'report.jpg', 'wrong_type'],
    'a HEIC photo' => [fn (): string => pack('N', 24).'ftypheic'.pack('N', 0).'mif1heic'.random_bytes(200), 'photo.heic', 'wrong_type'],
    'a GIF' => [fn (): string => 'GIF89a'.random_bytes(100), 'photo.gif', 'wrong_type'],
    'a picture and a PDF at once' => [fn (): string => UploadPictures::withComment(CmsFixtures::jpeg(), "%PDF-1.7\n1 0 obj"), 'photo.jpg', 'wrong_type'],
    'nothing at all' => [fn (): string => '', 'photo.jpg', 'wrong_type'],
    'a photo cut short in its header' => [fn (): string => substr(CmsFixtures::jpeg(), 0, 120), 'photo.jpg', 'image_unreadable'],
    'a PNG with a broken body' => [fn (): string => substr(ContentFixtures::png(300, 300), 0, 60), 'photo.png', 'image_unreadable'],
]);

it('costs that page only when the size is wrong, and the page can be sent again', function (Closure $bytes, int $target, string $reason): void {
    $this->session->update(['target_bytes' => $target]);

    $refused = uploadRefusal($this->session, $bytes());

    expect($refused?->reason)->toBe($reason)
        ->and($refused->status)->toBe(422)
        ->and($refused->endsSession)->toBeFalse()
        ->and(StoredFile::query()->count())->toBe(0)
        ->and(UploadSession::query()->findOrFail($this->session->id)->only(['status', 'refuse_reason']))
        ->toBe(['status' => 'received', 'refuse_reason' => null])
        ->and(uploadRefusalAudits($this->session))->toBe([$reason])
        ->and(uploadRefusal($this->session, CmsFixtures::jpeg()))->toBeNull()
        ->and(StoredFile::query()->count())->toBe(1);
})->with([
    'a 15 MB photo nobody made small' => [fn (): string => UploadPictures::heavyJpeg(15 * 1048576), 1024 * 1024, 'page_too_large'],
    'one pixel too wide' => [fn (): string => UploadPictures::plainJpeg(2001, 1000), 1024 * 1024, 'page_too_wide'],
    'a photo of 25 megapixels under 1 MB' => [fn (): string => UploadPictures::plainJpeg(6144, 4096), 1024 * 1024, 'page_too_wide'],
    'a PNG of 24 megapixels' => [fn (): string => UploadPictures::plainPng(6000, 4000), 10 * 1048576, 'page_too_wide'],
    'a strip nobody can read' => [fn (): string => UploadPictures::plainJpeg(1000, 199), 1024 * 1024, 'image_too_small'],
    'a page that stays above the target at 900 px' => [fn (): string => UploadPictures::noise(900, 640, 20), 200 * 1024, 'cannot_reach_target'],
]);

it('takes only the types the office still allows', function (): void {
    FactorsFixtures::allowSettings();
    app(SettingsService::class)->set('uploads.allowed_types', ['image/jpeg', 'application/pdf'], SettingScope::global(), 'No PNG for now');

    expect(uploadRefusal($this->session, ContentFixtures::png(300, 300))?->reason)->toBe('wrong_type');
});

it('refuses every picture when the office allows none', function (): void {
    FactorsFixtures::allowSettings();
    app(SettingsService::class)->set('uploads.allowed_types', ['application/pdf'], SettingScope::global(), 'PDF only');

    expect(uploadRefusal($this->session, CmsFixtures::jpeg())?->reason)->toBe('wrong_type');
});

it('writes the end of an upload once, and never over one that is already closed', function (): void {
    // The second caller still holds the row as it was before the first one ended it.
    $stale = UploadSession::query()->findOrFail($this->session->id);

    uploadRefusal($this->session, 'not a picture');
    $second = uploadRefusal($stale, substr(CmsFixtures::jpeg(), 0, 120));
    $abandoned = UploadSession::factory()->create(['status' => 'received']);
    DB::table('upload_sessions')->where('id', $abandoned->id)->update(['status' => 'abandoned']);
    uploadRefusal($abandoned, 'not a picture');

    expect($second?->reason)->toBe('image_unreadable')
        ->and(UploadSession::query()->findOrFail($this->session->id)->refuse_reason)->toBe('wrong_type')
        ->and(uploadRefusalAudits($this->session))->toBe(['wrong_type'])
        ->and(UploadSession::query()->findOrFail($abandoned->id)->status)->toBe('abandoned')
        ->and(uploadRefusalAudits($abandoned))->toBe([]);
});

it('keeps the pixels and nothing else of what the phone sent', function (Closure $bytes, array $gone): void {
    $page = app(StoreUploadPage::class)->handle($this->session, 2, UploadPictures::upload($bytes(), 'rahim-hiv-report.jpg'));

    $file = StoredFile::query()->findOrFail($page->file->id);
    $stored = app(FileStore::class)->read($file);
    expect($stored)->toStartWith("\xFF\xD8\xFF")
        ->and(imagecreatefromstring($stored))->toBeInstanceOf(GdImage::class);
    foreach ($gone as $marker) {
        expect($stored)->not->toContain($marker);
    }
})->with([
    'camera data and the place' => [fn (): string => CmsFixtures::jpeg(400, 300, CmsFixtures::exifWithLocation('GPS 22.1500N 90.1200E')), ['Exif', 'GPS 22.1500N']],
    'a PDF behind the picture' => [fn (): string => UploadPictures::plainJpeg(400, 300)."%PDF-1.7\n1 0 obj << /JS (app.alert) >> endobj\n%%EOF", ['%PDF', 'app.alert', '%%EOF']],
    'a zip behind the picture' => [fn (): string => UploadPictures::plainJpeg(400, 300)."PK\x03\x04evil.exe", ['PK'."\x03\x04", 'evil.exe']],
    'a script in a comment' => [fn (): string => UploadPictures::withComment(UploadPictures::plainJpeg(400, 300), '<script>alert(1)</script>'), ['<script>', 'alert(1)']],
]);

it('stores a page under the pages of its person, encrypted, and forgets the name the file had', function (): void {
    $page = app(StoreUploadPage::class)->handle($this->session, 2, UploadPictures::upload(CmsFixtures::jpeg(400, 300), 'rahim-hiv-report.jpg'));

    $file = StoredFile::query()->findOrFail($page->file->id);
    expect($file->object_key)->toBe("persons/{$this->session->person_id}/pages/2027/01/{$file->id}")
        ->and($file->bucket->value)->toBe('vault')
        ->and($file->encryption->value)->toBe('envelope')
        ->and($file->owner_person_id)->toBe($this->session->person_id)
        ->and($file->uploaded_by)->toBe($this->session->user_id)
        ->and($file->mime)->toBe('image/jpeg')
        ->and(app(FileStore::class)->originalName($file))->toBe('page-02')
        ->and([$page->widthPx, $page->heightPx])->toBe([400, 300]);
});

it('gives every reason its HTTP status and says which ones end the upload', function (): void {
    $table = [];
    foreach (UploadRefused::REASONS as $reason => [$status, $ends]) {
        $table[$reason] = [$status, $ends];
    }

    expect($table)->toBe([
        'page_too_large' => [422, false], 'page_too_wide' => [422, false], 'image_too_small' => [422, false], 'cannot_reach_target' => [422, false],
        'wrong_type' => [422, true], 'image_unreadable' => [422, true],
        'busy_try_again' => [503, false], 'one_upload_at_a_time' => [429, false],
        'upload_closed' => [409, false], 'not_from_pdf' => [409, false], 'pdf_not_kept' => [422, false],
    ]);
});
