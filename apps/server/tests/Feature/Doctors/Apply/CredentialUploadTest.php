<?php

declare(strict_types=1);

use App\Core\Files\Bucket;
use App\Core\Files\Models\StoredFile;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Modules\Doctors\Actions\Application\UploadCredential;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\DoctorCredential;
use App\Modules\Doctors\Models\DoctorCredentialFile;
use App\Modules\Doctors\Models\DoctorDocumentType;
use App\Modules\Doctors\Support\CredentialUpload;
use App\Modules\Doctors\Support\DoctorProblem;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AccessFixtures;
use Tests\Support\ApplyFixtures;
use Tests\Support\HostilePdf;

/*
 * The documents of an application (plan-WP-11 decisions 12 to 16, 59, R1): one PDF or 1 to 4 pictures, what a file is read
 * from its bytes, a picture drawn again, a PDF kept as sent or refused. Runs against the test buckets, every object is
 * removed afterwards.
 */

beforeEach(function (): void {
    $this->clock = ApplyFixtures::boot();
    $this->doctor = ApplyFixtures::applicant();
    ApplyFixtures::signIn($this->doctor);
});

afterEach(fn () => ApplyFixtures::forgetObjects());

/**
 * @param  list<string|UploadedFile>  $files
 * @param  array<string, mixed>  $data
 * @return array<string, string> the words on each field; none when it was kept
 */
function wp11a_send(array $files, array $data = []): array
{
    $files = array_map(fn (string|UploadedFile $file): UploadedFile => is_string($file) ? ApplyFixtures::upload($file) : $file, $files);
    ApplyFixtures::send('POST', '/console/application/credentials', ['type' => 'degree_certificate', 'files' => $files, ...$data])->assertStatus(303);

    return ApplyFixtures::errors();
}

function wp11a_live(): int
{
    return StoredFile::query()->whereNull('deleted_at')->count();
}

it('keeps a clean PDF exactly as it was sent, with its pages, and opens it to its owner', function (): void {
    $pdf = (new HostilePdf)->object(1, HostilePdf::CATALOG)->object(2, HostilePdf::fortyPages())->pages(HostilePdf::PAGE, listed: true)->end();
    app(SettingsService::class)->asSystem()->set('doctors.document_max_pages', 40, SettingScope::global(), 'Forty pages in the test');

    expect(wp11a_send([ApplyFixtures::upload($pdf, 'my degree.pdf')], ['type' => 'bmdc_registration', 'number' => 'A-12345', 'issued_on' => '2020-02-01']))->toBe([]);

    $paper = DoctorCredential::query()->sole();
    $page = DoctorCredentialFile::query()->sole();
    $file = StoredFile::query()->findOrFail($page->file_id);
    expect($paper->only(['doctor_id', 'type', 'status', 'number', 'file_id', 'expires_on']))
        ->toBe(['doctor_id' => $this->doctor->id, 'type' => 'bmdc_registration', 'status' => 'pending', 'number' => 'A-12345', 'file_id' => $file->id, 'expires_on' => null])
        ->and($paper->issued_on?->toDateString())->toBe('2020-02-01')
        ->and([$page->sort, $page->page_count])->toBe([1, 40])
        ->and($file->bucket)->toBe(Bucket::Vault)
        ->and(ApplyFixtures::objectBytes($file))->toBe($pdf);

    DB::table('files')->update(['created_at' => '2027-01-15 06:00:00+00']);
    $shown = ApplyFixtures::props('/console/application', 'console/application/form')['credentials'][0]['files'][0];
    expect($shown)->toMatchArray(['kind' => 'pdf', 'name' => 'my degree.pdf', 'pageCount' => 40, 'openUntil' => '2027-01-16T06:00:00Z']);
    expect($this->get($shown['link'])->assertOk()->streamedContent())->toBe($pdf);
});

it('draws every picture again: nothing the camera wrote is kept', function (): void {
    expect(wp11a_send([ApplyFixtures::pictureWithExif('GPS-HOME-ADDRESS'), ApplyFixtures::picture(format: 'png')]))->toBe([]);

    $pages = DoctorCredentialFile::query()->orderBy('sort')->get();
    expect($pages->pluck('sort')->all())->toBe([1, 2])->and($pages->pluck('page_count')->all())->toBe([null, null]);
    foreach ($pages as $page) {
        expect(ApplyFixtures::objectBytes(StoredFile::query()->findOrFail($page->file_id)))->not->toContain('GPS-HOME-ADDRESS');
    }
});

it('refuses what it cannot use, says what to do, and keeps nothing', function (Closure $files, string $code): void {
    expect(wp11a_send($files()))->toBe(['files' => ApplyFixtures::words($code)])
        ->and(DoctorCredential::query()->count())->toBe(0)
        ->and(wp11a_live())->toBe(0)
        ->and(ApplyFixtures::words($code))->not->toBe("doctors.problem.{$code}");
})->with([
    'a photo of an iPhone' => [fn (): array => [ApplyFixtures::heic()], 'file_heic'],
    'a web page called .jpg' => [fn (): array => ['<html><script>alert(1)</script></html>'], 'file_type'],
    'a sound' => [fn (): array => ['OggS'.str_repeat('x', 900)], 'file_type'],
    'a picture that is a PDF as well' => [fn (): array => [substr(ApplyFixtures::picture(), 0, 400).HostilePdf::onePage()->end()], 'file_type'],
    'a PDF with another file before it' => [fn (): array => ["PK\x03\x04".HostilePdf::onePage()->end()], 'file_type'],
    'a locked PDF' => [fn (): array => [HostilePdf::onePage()->object(4, '<< /Filter /Standard /V 1 >>')->end(' /Encrypt 4 0 R')], 'pdf_locked'],
    'a PDF with a script' => [fn (): array => [HostilePdf::onePage()->object(4, '<< /S /JavaScript /JS (app.alert(1)) >>')->end()], 'pdf_not_plain'],
    'a PDF that opens a program' => [fn (): array => [HostilePdf::onePage()->object(4, '<< /S /Launch /F (cmd.exe) >>')->end()], 'pdf_not_plain'],
    'a PDF whose pages cannot be counted' => [fn (): array => ["%PDF-1.7\nnothing here\n%%EOF\n"], 'pdf_not_plain'],
    'a PDF with too many pages' => [fn (): array => [(new HostilePdf)->object(1, HostilePdf::CATALOG)->object(2, HostilePdf::fortyPages())->pages(HostilePdf::PAGE, listed: true)->end()], 'pdf_too_many_pages'],
    'a picture too small to read' => [fn (): array => [ApplyFixtures::picture(400, 300)], 'picture_too_small'],
    'a broken picture' => [fn (): array => ["\xFF\xD8\xFF\xE0".str_repeat('x', 900)], 'picture_unreadable'],
    'a PDF and a picture' => [fn (): array => [ApplyFixtures::pdf(), ApplyFixtures::picture()], 'files_mixed'],
    'two PDFs' => [fn (): array => [ApplyFixtures::pdf(), ApplyFixtures::pdf()], 'files_mixed'],
    'five pictures' => [fn (): array => array_fill(0, 5, ApplyFixtures::picture()), 'too_many_pictures'],
    'no file' => [fn (): array => [], 'file_missing'],
]);

it('holds the size of a PDF against the setting', function (): void {
    app(SettingsService::class)->asSystem()->set('doctors.document_max_mb', 1, SettingScope::global(), 'Small for the test');
    $pdf = HostilePdf::onePage()->raw('%'.str_repeat('x', 1048576)."\n")->end();

    expect(wp11a_send([$pdf]))->toBe(['files' => ApplyFixtures::words('pdf_too_big')])->and(wp11a_live())->toBe(0);
});

it('takes a format only when the document type does', function (): void {
    DoctorDocumentType::query()->where('code', 'degree_certificate')->sole()->update(['accepts' => ['application/pdf']]);

    expect(wp11a_send([ApplyFixtures::picture()]))->toBe(['files' => ApplyFixtures::words('format_not_accepted')])
        ->and(wp11a_send([ApplyFixtures::pdf()]))->toBe([]);
});

it('takes no document of a type that is switched off or does not exist', function (): void {
    DoctorDocumentType::query()->where('code', 'other')->sole()->update(['is_active' => false]);

    expect(wp11a_send([ApplyFixtures::pdf()], ['type' => 'other']))->toBe(['type' => ApplyFixtures::words('document_type_inactive')])
        ->and(wp11a_send([ApplyFixtures::pdf()], ['type' => 'passport']))->toBe(['type' => ApplyFixtures::words('document_type_inactive')])
        ->and(wp11a_live())->toBe(0);
});

it('never keeps the number of an NID, and says so instead of dropping it', function (): void {
    expect(wp11a_send([ApplyFixtures::pdf()], ['type' => 'nid', 'number' => '1990123456789']))->toBe(['number' => ApplyFixtures::words('number_not_asked')])
        ->and(DoctorCredential::query()->count())->toBe(0)
        ->and(json_encode([session()->all(), DB::table('audit_logs')->get()->all()]))->not->toContain('1990123456789')
        ->and(wp11a_send([ApplyFixtures::pdf()], ['type' => 'nid']))->toBe([]);
});

it('checks the number and the date', function (array $data, string $field): void {
    expect(array_keys(wp11a_send([ApplyFixtures::pdf()], ['type' => 'bmdc_registration', ...$data])))->toBe([$field])
        ->and(session()->has('_old_input'))->toBeFalse()
        ->and(wp11a_live())->toBe(0);
})->with([
    'a number with a sign' => [['number' => '<A1>'], 'number'],
    'a number too long' => [['number' => str_repeat('1', 61)], 'number'],
    'a day to come' => [['issued_on' => '2027-01-16'], 'issued_on'],
    'a day before 1950' => [['issued_on' => '1949-12-31'], 'issued_on'],
    'no day at all' => [['issued_on' => '2027-02-30'], 'issued_on'],
]);

it('writes one line in the log, the number masked and no name of the file', function (): void {
    wp11a_send([ApplyFixtures::upload(ApplyFixtures::pdf(), 'Nasrin-Akter.pdf')], ['type' => 'bmdc_registration', 'number' => 'A-12345']);

    $rows = AccessFixtures::audits('doctor_credential.uploaded');
    expect($rows)->toHaveCount(1)->and(ApplyFixtures::logText($rows[0]->action))->not->toContain('A-12345')->not->toContain('Nasrin')->toContain('345');
});

describe('the next picture of the same document', function (): void {
    beforeEach(function (): void {
        wp11a_send([ApplyFixtures::picture()]);
        $this->paper = DoctorCredential::query()->sole();
    });

    it('is added until there are four', function (): void {
        foreach ([2, 3, 4] as $seed) {
            expect(wp11a_send([ApplyFixtures::picture(seed: $seed)], ['credential_id' => $this->paper->id]))->toBe([]);
        }
        expect(DoctorCredentialFile::query()->where('credential_id', $this->paper->id)->orderBy('sort')->pluck('sort')->all())->toBe([1, 2, 3, 4])
            ->and(wp11a_send([ApplyFixtures::picture(seed: 5)], ['credential_id' => $this->paper->id]))->toBe(['files' => ApplyFixtures::words('too_many_pictures')])
            ->and(wp11a_live())->toBe(4)
            ->and(DoctorCredential::query()->count())->toBe(1);
    });

    it('is no PDF, and does not follow a PDF', function (): void {
        expect(wp11a_send([ApplyFixtures::pdf()], ['credential_id' => $this->paper->id]))->toBe(['files' => ApplyFixtures::words('files_mixed')]);
        wp11a_send([ApplyFixtures::pdf()]);
        $pdf = DoctorCredential::query()->whereKeyNot($this->paper->id)->sole();
        expect(wp11a_send([ApplyFixtures::picture()], ['credential_id' => $pdf->id]))->toBe(['files' => ApplyFixtures::words('files_mixed')]);
    });

    it('is not added to a decided document or to one of another type', function (): void {
        expect(wp11a_send([ApplyFixtures::picture()], ['credential_id' => $this->paper->id, 'type' => 'other']))->toBe(['files' => ApplyFixtures::words('document_decided')]);
        $done = ApplyFixtures::paper($this->doctor, status: 'verified');
        expect(wp11a_send([ApplyFixtures::picture()], ['credential_id' => $done->id]))->toBe(['files' => ApplyFixtures::words('document_decided')])
            ->and(wp11a_live())->toBe(1 + 1);
    });

    it('is never added to the document of somebody else', function (): void {
        $foreign = ApplyFixtures::paper(ApplyFixtures::applicant());

        ApplyFixtures::send('POST', '/console/application/credentials', ['type' => 'degree_certificate', 'credential_id' => $foreign->id, 'files' => [ApplyFixtures::upload(ApplyFixtures::picture())]])->assertNotFound();
        expect(DoctorCredentialFile::query()->where('credential_id', $foreign->id)->count())->toBe(1);
    });
});

it('stops at twenty documents that wait or are accepted; a refused one does not count', function (): void {
    foreach (range(1, 19) as $n) {
        ApplyFixtures::paper($this->doctor, 'other', $n % 2 === 0 ? 'pending' : 'verified');
    }
    ApplyFixtures::paper($this->doctor, 'other', 'rejected');

    expect(wp11a_send([ApplyFixtures::pdf()]))->toBe([])
        ->and(wp11a_send([ApplyFixtures::picture()]))->toBe(['files' => ApplyFixtures::words('too_many_documents')]);
});

/*
 * The line can break after the document was kept, and the page then offers "Try again" (review of wp/18a-failed, M3): the
 * same file of the same type is the same document, whatever the browser believes.
 */
describe('the same file once more', function (): void {
    it('stays one document, and no second object is kept', function (Closure $file): void {
        expect(wp11a_send([$file()]))->toBe([])->and(wp11a_send([$file()]))->toBe([]);

        expect(DoctorCredential::query()->count())->toBe(1)
            ->and(DoctorCredentialFile::query()->count())->toBe(1)
            ->and(wp11a_live())->toBe(1)
            ->and(StoredFile::query()->get()->filter(fn (StoredFile $one): bool => ApplyFixtures::objectExists($one)))->toHaveCount(1)
            ->and(AccessFixtures::audits('doctor_credential.uploaded'))->toHaveCount(1);
    })->with([
        'a PDF' => [fn (): string => ApplyFixtures::pdf()],
        'a picture' => [fn (): string => ApplyFixtures::picture()],
    ]);

    it('puts the number and the day right that were typed anew', function (): void {
        $send = fn (array $data): array => wp11a_send([ApplyFixtures::pdf()], ['type' => 'bmdc_registration', ...$data]);
        $send(['number' => 'A-12354', 'issued_on' => '2020-02-01']);
        $before = DoctorCredential::query()->sole();
        expect($send(['number' => 'A-12345', 'issued_on' => '2020-02-02']))->toBe([]);

        $paper = DoctorCredential::query()->sole();
        expect([$paper->number, $paper->issued_on?->toDateString()])->toBe(['A-12345', '2020-02-02'])
            ->and($paper->updated_at->greaterThan($before->updated_at))->toBeTrue()
            ->and(AccessFixtures::audits('doctor_credential.uploaded'))->toHaveCount(2)
            ->and(ApplyFixtures::logText('doctor_credential.uploaded'))->not->toContain('A-12345');
    });

    it('is no second page of its document, also when there is no more room', function (): void {
        wp11a_send([ApplyFixtures::picture()]);
        $paper = DoctorCredential::query()->sole();
        foreach ([2, 2, 3, 4, 4] as $seed) {
            expect(wp11a_send([ApplyFixtures::picture(seed: $seed)], ['credential_id' => $paper->id]))->toBe([]);
        }

        expect(DoctorCredentialFile::query()->orderBy('sort')->pluck('sort')->all())->toBe([1, 2, 3, 4])->and(wp11a_live())->toBe(4);
    });

    it('is a document of its own for another type, for another doctor, and after a refusal', function (): void {
        wp11a_send([ApplyFixtures::pdf()]);
        wp11a_send([ApplyFixtures::pdf()], ['type' => 'other']);
        expect(DoctorCredential::query()->count())->toBe(2);

        DoctorCredential::query()->where('type', 'other')->update(['status' => 'rejected', 'check_note' => 'Not readable']);
        wp11a_send([ApplyFixtures::pdf()], ['type' => 'other']);
        expect(DoctorCredential::query()->count())->toBe(3);

        $other = ApplyFixtures::applicant();
        ApplyFixtures::signIn($other);
        wp11a_send([ApplyFixtures::pdf()]);
        expect(DoctorCredential::query()->where('doctor_id', $other->id)->count())->toBe(1)->and(wp11a_live())->toBe(4);
    });
});

it('ignores a renewal on the application route', function (): void {
    $done = ApplyFixtures::paper($this->doctor, status: 'verified');
    wp11a_send([ApplyFixtures::pdf()], ['replaces_id' => $done->id]);

    expect(DoctorCredential::query()->where('status', 'pending')->sole()->replaces_id)->toBeNull();
});

it('keeps no file when the application was sent, or the type switched off, while the file travelled', function (Closure $meanwhile, string $code): void {
    $upload = new CredentialUpload('degree_certificate', [ApplyFixtures::upload(ApplyFixtures::pdf(), 'a.pdf')]);
    // The files are stored first; the change comes right after that, before the transaction asks again.
    StoredFile::created(fn () => $meanwhile($this->doctor));

    expect(fn () => app(UploadCredential::class)->toApplication($this->doctor->user, $upload))->toThrow(DoctorProblem::class, $code)
        ->and(wp11a_live())->toBe(0)
        ->and(DoctorCredential::query()->count())->toBe(0);
})->with([
    'sent' => [fn (Doctor $doctor) => Doctor::query()->whereKey($doctor->id)->update(['status' => 'applied', 'submitted_at' => now()]), 'application_closed'],
    'type off' => [fn () => DoctorDocumentType::query()->where('code', 'degree_certificate')->sole()->update(['is_active' => false]), 'document_type_inactive'],
]);

describe('taking a document out', function (): void {
    beforeEach(function (): void {
        $this->remove = fn (string $id) => ApplyFixtures::send('DELETE', "/console/application/credentials/{$id}");
    });

    it('removes the rows and the objects of a document that waits', function (): void {
        wp11a_send([ApplyFixtures::picture(seed: 1), ApplyFixtures::picture(seed: 2)]);
        $files = StoredFile::query()->get();
        $page = ApplyFixtures::props('/console/application', 'console/application/form')['credentials'][0];
        expect($page['removeUrl'])->toEndWith("/console/application/credentials/{$page['id']}");

        ($this->remove)($page['id'])->assertStatus(303);

        expect(DoctorCredential::query()->count())->toBe(0)->and(DoctorCredentialFile::query()->count())->toBe(0)->and(wp11a_live())->toBe(0)
            ->and($files->filter(fn (StoredFile $file): bool => ApplyFixtures::objectExists($file))->all())->toBe([])
            ->and(AccessFixtures::audits('doctor_credential.removed'))->toHaveCount(1);
    });

    it('leaves a decided one and the ones of others', function (string $status): void {
        $done = ApplyFixtures::paper($this->doctor, status: $status);
        $foreign = ApplyFixtures::paper(ApplyFixtures::applicant());

        ($this->remove)($done->id)->assertNotFound();
        ($this->remove)($foreign->id)->assertNotFound();
        ($this->remove)((string) Str::uuid7())->assertNotFound();
        expect(DoctorCredential::query()->count())->toBe(2);
    })->with(['verified', 'rejected', 'expired']);

    it('is over once the application was sent', function (): void {
        $paper = ApplyFixtures::paper($this->doctor);
        Doctor::query()->whereKey($this->doctor->id)->update(['status' => 'applied', 'submitted_at' => now()]);

        ($this->remove)($paper->id)->assertStatus(303);
        expect(ApplyFixtures::errors())->toBe(['form' => ApplyFixtures::words('application_not_open')])
            ->and(DoctorCredential::query()->count())->toBe(1);
    });
});

describe('the file behind the link', function (): void {
    beforeEach(function (): void {
        wp11a_send([ApplyFixtures::upload(ApplyFixtures::pdf(), 'a.pdf')]);
        DB::table('files')->update(['created_at' => '2027-01-15 06:00:00+00']);
        $this->link = ApplyFixtures::props('/console/application', 'console/application/form')['credentials'][0]['files'][0]['link'];
    });

    it('opens for the owner until the time ends, and is not found after that', function (): void {
        $this->get($this->link)->assertOk();
        expect(AccessFixtures::audits('doctor_credential.viewed'))->toHaveCount(1);

        $this->clock->set(CarbonImmutable::parse('2027-01-16 05:59:59', 'UTC'));
        ApplyFixtures::signIn($this->doctor);
        $fresh = ApplyFixtures::props('/console/application', 'console/application/form')['credentials'][0]['files'][0]['link'];
        $this->get($fresh)->assertOk();

        $this->clock->set(CarbonImmutable::parse('2027-01-16 06:00:00', 'UTC'));
        ApplyFixtures::signIn($this->doctor);
        $this->get($fresh)->assertNotFound();
        expect(ApplyFixtures::props('/console/application', 'console/application/form')['credentials'][0]['files'][0])->toMatchArray(['openUntil' => null, 'link' => null]);
    });

    it('is not found for another doctor, for staff, or with another signature', function (): void {
        ApplyFixtures::signIn(ApplyFixtures::applicant());
        $this->get($this->link)->assertNotFound();
        ApplyFixtures::signIn(AccessFixtures::staff(['ML']));
        expect($this->get($this->link)->getStatusCode())->not->toBe(200);
        ApplyFixtures::signIn($this->doctor);
        $this->get(preg_replace('/signature=[0-9a-f]{4}/', 'signature=0000', $this->link))->assertNotFound();
        $this->get(strtok($this->link, '?'))->assertNotFound();
    });
});
