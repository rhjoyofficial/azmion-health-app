<?php

declare(strict_types=1);

use App\Core\Files\Bucket;
use App\Core\Files\FileStore;
use App\Core\Files\ObjectPath;
use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Doctors\Actions\Application\RemoveDraftCredential;
use App\Modules\Doctors\Actions\Application\SubmitApplication;
use App\Modules\Doctors\Actions\Application\SubmitProfileChange;
use App\Modules\Doctors\Actions\Application\UploadCredential;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\DoctorCredential;
use App\Modules\Doctors\Models\Speciality;
use App\Modules\Doctors\Support\ApplicationIncomplete;
use App\Modules\Doctors\Support\CredentialUpload;
use App\Modules\Doctors\Support\DoctorProblem;
use Database\Seeders\Core\SettingDefinitionSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\ApplyFixtures;
use Tests\Support\HostilePdf;

/*
 * The races of an application (plan-WP-11, Proof: sent twice, an upload against a type that is switched off, an upload and a
 * removal against the sending, two renewals, two profile changes): two connections that commit.
 *
 * The order is fixed without a clock, as in Wp11RaceTest: FIRST does its work on the parent's race connection and leaves it
 * uncommitted; SECOND starts in a forked child on its own connection; the parent asks the database until it sees that the
 * child waits for a lock; only then FIRST commits. `waited` is part of every expectation: a second side that did not wait
 * would have decided on rows of before.
 *
 * To see that a race can fail: WP11A_LOCK=without takes the lock away from FIRST's own Action (it then writes by hand what a
 * careless Action would, without touching the doctors row), and the second side goes through.
 */

beforeEach(function (): void {
    TestClock::install('2027-01-15 06:00:00');
    $this->marker = (string) Str::uuid7();
    usleep(2_000);
    $default = config('database.default');
    foreach (['wp11a_first', 'wp11a_second'] as $name) {
        config(["database.connections.{$name}" => config("database.connections.{$default}")]);
        DB::purge($name);
    }
    // The child reads the settings and the text on its own connection, so they are committed too, unless they are there.
    [$this->definitions, $this->login, $this->doctorId, $this->text] = wp11a_committed(function (): array {
        $missing = DB::table('setting_definitions')->doesntExist();
        if ($missing) {
            (new SettingDefinitionSeeder)->run();
        }
        $doctor = Doctor::factory()->create(['user_id' => User::factory()->kind('doctor')->sample()->create()->id, 'status' => 'draft', 'is_bookable' => false]);
        $text = (int) DB::table('consent_documents')->where('key', 'doctor_onboarding')->max('version') + 1;
        foreach (['bn', 'en'] as $locale) {
            DB::table('consent_documents')->insert(['id' => (string) Str::uuid7(), 'key' => 'doctor_onboarding', 'locale' => $locale, 'version' => $text, 'audience' => 'doctor',
                'purposes' => '{terms}', 'is_required' => true, 'title' => 'Race', 'body' => 'Race', 'status' => 'published', 'published_at' => '2027-01-01 00:00:00+00']);
        }

        return [$missing, $doctor->user, $doctor->id, $text];
    });
});

afterEach(function (): void {
    DB::connection('wp11a_first')->rollBack(0);
    $pdo = DB::connection('wp11a_first')->getPdo();
    // The id of a public photo is random, so the marker misses about one in a hundred: the login finds them all.
    $files = "WHERE id >= '{$this->marker}'::uuid OR uploaded_by = '{$this->login->id}'::uuid";
    foreach ($pdo->query("SELECT bucket, object_key FROM files {$files}")->fetchAll(PDO::FETCH_ASSOC) as $file) {
        Storage::build(['bucket' => Bucket::from($file['bucket'])->s3Name(), 'throw' => false] + config('filesystems.disks.s3'))->delete($file['object_key']);
    }
    $pdo->exec('SET session_replication_role = replica');
    $pdo->exec("DELETE FROM files {$files}");
    $tables = $pdo->query("SELECT c.relname FROM pg_class c
        JOIN pg_namespace n ON n.oid = c.relnamespace
        JOIN pg_attribute a ON a.attrelid = c.oid AND a.attname = 'id' AND a.atttypid = 'uuid'::regtype
        WHERE n.nspname = current_schema() AND c.relkind IN ('r', 'p') AND NOT c.relispartition")->fetchAll(PDO::FETCH_COLUMN);
    foreach ($tables as $table) {
        $pdo->prepare("DELETE FROM \"{$table}\" WHERE id >= ?::uuid")->execute([$this->marker]);
    }
    // A doctor's id is random (it must not tell the day of the application), so the marker does not find the row.
    foreach (['doctor_specialities' => 'doctor_id', 'doctors' => 'id'] as $table => $column) {
        $pdo->prepare("DELETE FROM {$table} WHERE {$column} = ?::uuid")->execute([$this->doctorId]);
    }
    if ($this->definitions) {
        $pdo->exec('DELETE FROM setting_definitions');
    }
    $pdo->exec("UPDATE doctor_document_types SET is_active = true WHERE code = 'other'");
    DB::purge('wp11a_first');
    DB::purge('wp11a_second');
});

function wp11a_onFirst(Closure $work): mixed
{
    $default = DB::getDefaultConnection();
    DB::setDefaultConnection('wp11a_first');
    try {
        return $work();
    } finally {
        DB::setDefaultConnection($default);
    }
}

function wp11a_committed(Closure $work): mixed
{
    return wp11a_onFirst(fn (): mixed => DB::transaction($work));
}

/** @return array{waited: bool, value: mixed} the answer of $second: `done`, or the code it was refused with */
function wp11a_race(Closure $first, Closure $second): array
{
    $one = DB::connection('wp11a_first');
    $one->beginTransaction();
    wp11a_onFirst($first);

    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP) ?: throw new RuntimeException('no socket pair');
    $pid = pcntl_fork();
    if ($pid === 0) {
        // The child never touches the inherited connections and ends with SIGKILL, so none is closed under the parent.
        fclose($pair[0]);
        $inherited = array_map(fn ($connection): array => [$connection->getRawPdo(), $connection->getRawReadPdo()], DB::getConnections());
        $result = 'the child gave no answer';
        try {
            config(['database.connections.wp11a_child' => config('database.connections.wp11a_first')]);
            DB::setDefaultConnection('wp11a_child');
            DB::statement("SET lock_timeout = '10s'");
            fwrite($pair[1], DB::scalar('SELECT pg_backend_pid()')."\n");
            $second();
            $result = 'done';
        } catch (DoctorProblem $e) {
            $result = $e->problem;
        } catch (ApplicationIncomplete) {
            $result = 'application_incomplete';
        } catch (Throwable $e) {
            $result = $e::class.': '.$e->getMessage();
        } finally {
            fwrite($pair[1], json_encode($result, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
            fflush($pair[1]);
            posix_kill(posix_getpid(), SIGKILL);
        }
        exit(1); // not reached
    }
    fclose($pair[1]);
    $backend = (int) trim((string) fgets($pair[0]));
    $waited = false;
    $deadline = hrtime(true) + 20_000_000_000;
    stream_set_blocking($pair[0], false);
    $answer = '';
    while (hrtime(true) < $deadline) {
        $answer .= (string) stream_get_contents($pair[0]);
        if ($answer !== '' || feof($pair[0])) {
            break;
        }
        if ($waited = DB::connection('wp11a_second')->scalar('SELECT cardinality(pg_blocking_pids(?)) > 0', [$backend])) {
            break;
        }
        usleep(2_000);
    }
    $one->commit();
    stream_set_blocking($pair[0], true);
    $answer .= (string) stream_get_contents($pair[0]);
    fclose($pair[0]);
    pcntl_waitpid($pid, $status);

    return ['waited' => $waited, 'value' => json_decode($answer, true, flags: JSON_THROW_ON_ERROR)];
}

/** FIRST's work, or (WP11A_LOCK=without) the same writes without the lock of the doctors row. */
function wp11a_guarded(Closure $action, Closure $careless): Closure
{
    return getenv('WP11A_LOCK') === 'without' ? $careless : $action;
}

/** A document row with its page, without an object in storage. @param array<string, mixed> $values */
function wp11a_row(string $doctorId, string $type, array $values = []): string
{
    $paper = DoctorCredential::factory()->create(['doctor_id' => $doctorId, 'type' => $type, 'number' => null, ...$values]);
    DB::table('doctor_credential_files')->insert(['id' => (string) Str::uuid7(), 'credential_id' => $paper->id, 'file_id' => $paper->file_id, 'sort' => 1]);

    return $paper->id;
}

/** What an application needs to be sent. */
function wp11a_ready(string $doctorId): void
{
    $speciality = Speciality::factory()->create(['is_gp' => true]);
    DB::table('doctor_specialities')->insert(['doctor_id' => $doctorId, 'speciality_id' => $speciality->id, 'is_primary' => true]);
    foreach (['bmdc_registration', 'degree_certificate', 'nid', 'background'] as $code) {
        wp11a_row($doctorId, $code);
    }
}

function wp11a_file(): UploadedFile
{
    return UploadedFile::fake()->createWithContent('a.pdf', HostilePdf::onePage()->end());
}

it('sends an application once when two windows press at the same moment', function (): void {
    wp11a_committed(fn () => wp11a_ready($this->doctorId));
    $send = fn () => app(SubmitApplication::class)->handle($this->login, $this->text);

    $answer = wp11a_race($send, $send);

    expect($answer)->toBe(['waited' => true, 'value' => 'application_closed'])
        ->and(wp11a_onFirst(fn (): int => DB::table('doctor_status_history')->where('doctor_id', $this->doctorId)->count()))->toBe(1)
        ->and(wp11a_onFirst(fn (): int => DB::table('doctor_consent_records')->where('doctor_id', $this->doctorId)->count()))->toBe(1);
});

it('takes no document into an application that was just sent', function (): void {
    wp11a_committed(fn () => wp11a_ready($this->doctorId));

    $answer = wp11a_race(
        fn () => app(SubmitApplication::class)->handle($this->login, $this->text),
        fn () => app(UploadCredential::class)->toApplication($this->login, new CredentialUpload('other', [wp11a_file()])),
    );

    expect($answer)->toBe(['waited' => true, 'value' => 'application_closed'])
        ->and(wp11a_onFirst(fn (): int => DB::table('doctor_credentials')->where('doctor_id', $this->doctorId)->count()))->toBe(4);
});

it('does not send an application whose document was just taken out', function (): void {
    $paperId = wp11a_committed(function (): string {
        wp11a_ready($this->doctorId);

        return DoctorCredential::query()->where('doctor_id', $this->doctorId)->where('type', 'nid')->sole()->id;
    });
    $careless = function () use ($paperId): void {
        DB::table('doctor_credential_files')->where('credential_id', $paperId)->delete();
        DB::table('doctor_credentials')->where('id', $paperId)->delete();
    };

    $answer = wp11a_race(
        wp11a_guarded(fn () => app(RemoveDraftCredential::class)->handle($this->login, $paperId), $careless),
        fn () => app(SubmitApplication::class)->handle($this->login, $this->text),
    );

    expect($answer)->toBe(['waited' => true, 'value' => 'application_incomplete'])
        ->and(wp11a_onFirst(fn (): string => DB::table('doctors')->where('id', $this->doctorId)->value('status')))->toBe('draft');
});

it('takes no document of a type that was just switched off', function (): void {
    $answer = wp11a_race(
        fn () => DB::table('doctor_document_types')->where('code', 'other')->update(['is_active' => false]),
        fn () => app(UploadCredential::class)->toApplication($this->login, new CredentialUpload('other', [wp11a_file()])),
    );

    expect($answer)->toBe(['waited' => true, 'value' => 'document_type_inactive'])
        ->and(wp11a_onFirst(fn (): int => DB::table('doctor_credentials')->where('doctor_id', $this->doctorId)->count()))->toBe(0)
        ->and(wp11a_onFirst(fn (): int => DB::table('files')->where('uploaded_by', $this->login->id)->whereNull('deleted_at')->count()))->toBe(0);
});

it('lets a type be switched off only after the upload that already uses it', function (): void {
    $answer = wp11a_race(
        fn () => app(UploadCredential::class)->toApplication($this->login, new CredentialUpload('other', [wp11a_file()])),
        fn () => DB::table('doctor_document_types')->where('code', 'other')->update(['is_active' => false]),
    );

    expect($answer)->toBe(['waited' => true, 'value' => 'done'])
        ->and(wp11a_onFirst(fn (): int => DB::table('doctor_credentials')->where('doctor_id', $this->doctorId)->count()))->toBe(1);
});

it('keeps one renewal of two that come at the same moment: the same file is that renewal, another file is refused', function (string $second, string $value): void {
    $oldId = wp11a_committed(function (): string {
        DB::table('doctors')->where('id', $this->doctorId)->update(['status' => 'approved']);

        return wp11a_row($this->doctorId, 'degree_certificate', ['status' => 'verified', 'expires_on' => null]);
    });
    $renew = fn (string $bytes) => fn () => app(UploadCredential::class)->toProfile($this->login, new CredentialUpload(
        'degree_certificate', [UploadedFile::fake()->createWithContent('a.pdf', $bytes)], replacesId: $oldId,
    ));
    $paper = HostilePdf::onePage()->end();

    $answer = wp11a_race($renew($paper), $renew($paper.$second));

    expect($answer)->toBe(['waited' => true, 'value' => $value])
        ->and(wp11a_onFirst(fn (): int => DB::table('doctor_credentials')->where('replaces_id', $oldId)->count()))->toBe(1)
        ->and(wp11a_onFirst(fn (): int => DB::table('files')->where('uploaded_by', $this->login->id)->whereNull('deleted_at')->count()))->toBe(1);
})->with([
    'the same file' => ['', 'done'],
    'another file' => ["\n", 'renewal_waiting'],
]);

it('keeps the photo of a change that came a moment before, and removes the one a new photo replaces', function (): void {
    wp11a_committed(fn () => DB::table('doctors')->where('id', $this->doctorId)->update(['status' => 'approved', 'bio_en' => 'Old.']));
    $photo = wp11a_committed(fn () => app(FileStore::class)->storeGenerated(ObjectPath::doctorPhoto($this->doctorId), 'a waiting photo', 'image/jpeg', createdBy: $this->login->id));

    $answer = wp11a_race(
        fn () => DB::table('doctors')->where('id', $this->doctorId)
            ->update(['pending_photo_file_id' => $photo->id, 'pending_bio_en' => 'Old.', 'pending_submitted_at' => '2027-01-15 05:59:00+00']),
        fn () => app(SubmitProfileChange::class)->handle($this->login, ['bio_en' => 'Newer.'], null),
    );

    $doctor = wp11a_onFirst(fn (): object => DB::table('doctors')->where('id', $this->doctorId)->first(['pending_photo_file_id', 'pending_bio_en']));
    expect($answer)->toBe(['waited' => true, 'value' => 'done'])
        ->and([$doctor->pending_photo_file_id, $doctor->pending_bio_en])->toBe([$photo->id, 'Newer.']);

    $answer = wp11a_race(
        fn () => DB::table('doctors')->where('id', $this->doctorId)->update(['pending_bio_en' => 'Newest.']),
        fn () => app(SubmitProfileChange::class)->handle($this->login, [], ApplyFixtures::picture()),
    );

    $doctor = wp11a_onFirst(fn (): object => DB::table('doctors')->where('id', $this->doctorId)->first(['pending_photo_file_id', 'pending_bio_en']));
    expect($answer)->toBe(['waited' => true, 'value' => 'done'])
        ->and($doctor->pending_bio_en)->toBe('Newest.')
        ->and($doctor->pending_photo_file_id)->not->toBeIn([null, $photo->id])
        ->and(wp11a_onFirst(fn (): bool => DB::table('files')->where('id', $photo->id)->whereNotNull('deleted_at')->exists()))->toBeTrue();
});
