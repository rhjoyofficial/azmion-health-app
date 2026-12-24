<?php

declare(strict_types=1);

use App\Core\Files\FileStore;
use App\Core\Files\Models\StoredFile;
use App\Core\Files\ObjectPath;
use App\Models\User;
use App\Modules\Doctors\Http\Support\CredentialFileAnswer;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\DoctorCredential;
use App\Modules\Doctors\Models\DoctorCredentialFile;
use App\Modules\Doctors\Policies\CredentialFilePolicy;
use App\Modules\Doctors\Support\DoctorProblem;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Support\AccessFixtures;
use Tests\Support\FactorsFixtures;

/*
 * Who opens a doctor's file, for how long, and the line that is written before the first byte (plan-WP-11 decision 14,
 * CR-32; piece 1K-b). Two routes stand in for the ones of groups A and B; one of them carries only `auth`, so the answer
 * is shown to refuse by itself. Runs against the test buckets, every object is removed afterwards.
 */

const WP11KB_PNG = "\x89PNG\r\n\x1A\nwp11kb-picture-bytes";
const WP11KB_PDF = "%PDF-1.7\n%wp11kb\n%%EOF\n";

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    // The real routes carry these names now; here the stand-ins answer to them.
    foreach ([CredentialFileAnswer::OWNER_ROUTE, CredentialFileAnswer::STAFF_ROUTE] as $name) {
        Route::getRoutes()->getByName($name)?->name('.real');
    }
    $show = fn (Request $request, StoredFile $file) => app(CredentialFileAnswer::class)->answer($request, $file);
    Route::middleware(['web', 'auth', 'can:'.CredentialFilePolicy::VIEW.',file'])->get('/_kit/wp11kb/own/{file}', $show)->name(CredentialFileAnswer::OWNER_ROUTE);
    Route::middleware(['web', 'auth'])->get('/_kit/wp11kb/staff/{file}', $show)->name(CredentialFileAnswer::STAFF_ROUTE);
    Route::getRoutes()->refreshNameLookups();

    $this->login = FactorsFixtures::user(['DOC'], kind: 'doctor');
    $this->doctor = Doctor::factory()->create(['user_id' => $this->login->id]);
    $this->reviewer = AccessFixtures::staff(['ML']);
    $this->answer = app(CredentialFileAnswer::class);
    $this->file = function (string $content, string $mime, ?ObjectPath $path = null): StoredFile {
        $file = app(FileStore::class)->storeGenerated($path ?? ObjectPath::doctorCredential($this->doctor->id), $content, $mime);
        // The row takes the clock of the database; the time a PDF is open is counted from it.
        DB::table('files')->where('id', $file->id)->update(['created_at' => '2027-01-15 06:00:00+00']);

        return $file->refresh();
    };
    $this->paper = function (string $content, string $mime, string $status = 'pending', string $type = 'degree_certificate'): StoredFile {
        $file = ($this->file)($content, $mime);
        $paper = DoctorCredential::factory()->create(['doctor_id' => $this->doctor->id, 'type' => $type, 'number' => null, 'status' => $status, 'file_id' => $file->id]);
        DoctorCredentialFile::factory()->create(['credential_id' => $paper->id, 'file_id' => $file->id]);

        return $file;
    };
});

afterEach(function (): void {
    foreach (StoredFile::query()->get() as $file) {
        Storage::build(['bucket' => $file->bucket->s3Name(), 'throw' => true] + config('filesystems.disks.s3'))->delete($file->object_key);
    }
});

function wp11kb_views(): int
{
    return count(AccessFixtures::audits('doctor_credential.viewed'));
}

it('shows a doctor the own picture at any time and writes it down', function (string $status): void {
    $file = ($this->paper)(WP11KB_PNG, 'image/png', $status);
    $this->clock->set(CarbonImmutable::parse('2027-01-28 06:00:00', 'UTC'));
    $this->actingAs($this->login);

    $response = $this->get((string) $this->answer->link($this->login, $file))->assertOk();
    expect($response->streamedContent())->toBe(WP11KB_PNG)
        ->and($response->headers->get('Content-Disposition'))->toStartWith('attachment')
        ->and($response->headers->get('Content-Security-Policy'))->toBe("default-src 'none'; sandbox")
        ->and($response->headers->get('Cache-Control'))->toContain('no-store');

    $line = AccessFixtures::audits('doctor_credential.viewed');
    expect($line)->toHaveCount(1)
        ->and($line[0]->actor_user_id)->toBe($this->login->id)
        ->and($line[0]->subject_id)->toBe(DoctorCredential::query()->where('file_id', $file->id)->value('id'))
        ->and(json_decode($line[0]->after, true))->toBe(['file_ids' => [$file->id]])
        ->and($line[0]->reason)->toBeNull();
})->with(['pending', 'verified', 'rejected']);

it('opens an own PDF for the hours of the setting only, and a link made just before the end dies with them', function (): void {
    $file = ($this->paper)(WP11KB_PDF, 'application/pdf');
    $this->actingAs($this->login);

    $this->clock->set(CarbonImmutable::parse('2027-01-16 05:58:00', 'UTC'));
    $url = (string) $this->answer->link($this->login, $file);
    expect($this->get($url)->assertOk()->streamedContent())->toBe(WP11KB_PDF);

    $this->clock->set(CarbonImmutable::parse('2027-01-16 06:00:00', 'UTC'));
    $this->get($url)->assertNotFound();
    expect($this->answer->link($this->login, $file))->toBeNull()
        ->and(wp11kb_views())->toBe(1);
    // A reviewer is not held to that time.
    $this->actingAs($this->reviewer);
    $this->get((string) $this->answer->link($this->reviewer, $file))->assertOk();
});

it('leaves the row without a link, and is no error, when the time ends in this very second', function (): void {
    $file = ($this->paper)(WP11KB_PDF, 'application/pdf');
    DB::table('files')->where('id', $file->id)->update(['created_at' => '2027-01-15 06:00:00.9+00']);
    $this->clock->set(CarbonImmutable::parse('2027-01-16 06:00:00.5', 'UTC'));
    $file->refresh();

    // The Policy still says yes; the shortest link would outlive the time, so FileStore gives none (R7 (7)).
    expect(Gate::forUser($this->login)->allows(CredentialFilePolicy::VIEW, $file))->toBeTrue()
        ->and($this->answer->link($this->login, $file))->toBeNull();
});

it('finds the second page of a document too', function (): void {
    $first = ($this->paper)(WP11KB_PNG, 'image/png');
    $second = ($this->file)(WP11KB_PNG, 'image/png');
    DoctorCredentialFile::factory()->create(['credential_id' => DoctorCredential::query()->where('file_id', $first->id)->value('id'), 'file_id' => $second->id, 'sort' => 2]);
    $this->actingAs($this->login);

    $this->get((string) $this->answer->link($this->login, $second))->assertOk();
    expect(json_decode(AccessFixtures::audits('doctor_credential.viewed')[0]->after, true))->toBe(['file_ids' => [$second->id]]);
});

it('is not there for anybody else', function (Closure $who): void {
    $file = ($this->paper)(WP11KB_PNG, 'image/png');
    $user = $who();
    $own = (string) $this->answer->link($this->login, $file);
    $staff = (string) $this->answer->link($this->reviewer, $file);
    $this->actingAs($user);

    expect($this->answer->link($user, $file))->toBeNull()
        ->and(fn () => $this->answer->linkWithReason($user, $file, 'a reason'))->toThrow(NotFoundHttpException::class);
    $this->get($own)->assertNotFound();
    $this->get($staff)->assertNotFound();
    expect(wp11kb_views())->toBe(0);
})->with([
    'another doctor' => [fn (): User => Doctor::factory()->create(['user_id' => FactorsFixtures::user(['DOC'], kind: 'doctor')->id])->user],
    'a supervisor' => [fn (): User => Doctor::factory()->create(['user_id' => FactorsFixtures::user(['DOC', 'SUP'], kind: 'doctor')->id])->user],
    'operations' => [fn (): User => AccessFixtures::staff(['OPS'])],
    'finance' => [fn (): User => AccessFixtures::staff(['FIN'])],
    'a patient' => [fn (): User => FactorsFixtures::user()],
]);

it('is no way to a file of another module', function (): void {
    $file = ($this->file)(WP11KB_PNG, 'image/png', ObjectPath::cmsImage());

    foreach ([$this->login, $this->reviewer] as $user) {
        expect(Gate::forUser($user)->inspect(CredentialFilePolicy::VIEW, $file)->status())->toBe(404)
            ->and($this->answer->link($user, $file))->toBeNull();
    }
});

it('answers 404 to a changed, a finished and an unsigned link, and writes nothing', function (): void {
    $file = ($this->paper)(WP11KB_PNG, 'image/png');
    $other = ($this->paper)(WP11KB_PNG, 'image/png');
    $this->actingAs($this->reviewer);
    $url = (string) $this->answer->link($this->reviewer, $file);

    $this->get($url.'0')->assertNotFound();
    $this->get(str_replace($file->id, $other->id, $url))->assertNotFound();
    $this->get(strtok($url, '?'))->assertNotFound();
    $this->clock->set(CarbonImmutable::parse('2027-01-15 06:05:01', 'UTC'));
    $this->get($url)->assertNotFound();
    expect(wp11kb_views())->toBe(0);
});

it('asks a staff member for a reason once the document is decided, and keeps the reason out of the address', function (string $status): void {
    $file = ($this->paper)(WP11KB_PNG, 'image/png', $status);
    $this->actingAs($this->reviewer);

    expect($this->answer->link($this->reviewer, $file))->toBeNull();
    foreach ([null, '', '   '] as $empty) {
        try {
            $this->answer->linkWithReason($this->reviewer, $file, $empty);
            $this->fail('no reason was asked');
        } catch (DoctorProblem $e) {
            expect([$e->problem, $e->status, $e->field])->toBe(['reason_required', 422, 'reason']);
        }
    }

    $url = $this->answer->linkWithReason($this->reviewer, $file, '  the patient complaint of Monday ');
    expect($url)->not->toContain('complaint')->not->toContain('Monday');
    $this->get($url)->assertOk();
    // The page may ask for the picture again while the link lives.
    $this->get($url)->assertOk();
    expect(array_column(AccessFixtures::audits('doctor_credential.viewed'), 'reason'))->toBe(array_fill(0, 2, 'the patient complaint of Monday'));

    // Another reviewer cannot use the reason of the first.
    $this->actingAs(AccessFixtures::staff(['ADM']));
    $this->get($url)->assertNotFound();
})->with(['verified', 'rejected', 'expired']);

it('does not open a decided document with a link made while it waited, nor after the reason is gone', function (): void {
    $file = ($this->paper)(WP11KB_PNG, 'image/png');
    $this->actingAs($this->reviewer);
    $before = (string) $this->answer->link($this->reviewer, $file);
    DoctorCredential::query()->where('file_id', $file->id)->sole()
        ->update(['status' => 'verified', 'verified_by' => $this->reviewer->id, 'verified_at' => '2027-01-15 06:00:00+00']);
    $this->get($before)->assertNotFound();

    $url = $this->answer->linkWithReason($this->reviewer, $file, 'a second look');
    Cache::flush();
    $this->get($url)->assertNotFound();
    expect(wp11kb_views())->toBe(0);
});

it('asks for no reason while the document waits, also through the button', function (): void {
    $file = ($this->paper)(WP11KB_PNG, 'image/png');
    $this->actingAs($this->reviewer);

    $this->get($this->answer->linkWithReason($this->reviewer, $file, null))->assertOk();
    expect(AccessFixtures::audits('doctor_credential.viewed')[0]->reason)->toBeNull();
});

it('sends nothing when the line cannot be written', function (): void {
    $file = ($this->paper)(WP11KB_PNG, 'image/png');
    $this->actingAs($this->reviewer);
    $url = (string) $this->answer->link($this->reviewer, $file);
    DB::statement("ALTER TABLE audit_logs ADD CONSTRAINT wp11kb_refuse CHECK (action <> 'doctor_credential.viewed') NOT VALID");

    // The error itself comes out, so there is no answer that could carry a byte.
    // Inside a savepoint: the refused line ends a transaction, and the clean-up below still has to read the files.
    $this->withoutExceptionHandling();
    expect(fn () => DB::transaction(fn () => $this->get($url)))->toThrow(QueryException::class, 'wp11kb_refuse');
});

it('shows the photo and the photo that waits to the doctor and the reviewers, with no line in the log', function (string $column): void {
    $file = ($this->file)(WP11KB_PNG, 'image/png', ObjectPath::doctorPhoto($this->doctor->id));
    DB::table('doctors')->where('id', $this->doctor->id)->update([$column => $file->id, ...($column === 'pending_photo_file_id' ? ['pending_submitted_at' => '2027-01-15 05:00:00+00'] : [])]);

    foreach ([$this->login, $this->reviewer] as $user) {
        $this->actingAs($user);
        $this->get((string) $this->answer->link($user, $file))->assertOk();
    }
    expect(wp11kb_views())->toBe(0)
        ->and($this->answer->link(AccessFixtures::staff(['OPS']), $file))->toBeNull();
})->with(['photo_file_id', 'pending_photo_file_id']);

it('has no link for a file that was deleted', function (): void {
    $file = ($this->paper)(WP11KB_PNG, 'image/png');
    app(FileStore::class)->delete($file);

    expect($this->answer->link($this->login, $file->refresh()))->toBeNull();
});
