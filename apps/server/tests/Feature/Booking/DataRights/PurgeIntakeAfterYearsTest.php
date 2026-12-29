<?php

declare(strict_types=1);

use App\Core\Database\Partitions;
use App\Core\Files\Models\StoredFile;
use App\Modules\Accounts\Models\LegalHold;
use App\Modules\Booking\Actions\Intake\SaveVoiceNote;
use App\Modules\Booking\Jobs\PurgeIntakeAfterYearsJob;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Models\IntakeForm;
use App\Modules\Booking\Models\VoiceNote;
use App\Modules\Calls\Models\Consult;
use App\Modules\Vault\Models\Observation;
use App\Modules\Vault\Models\TimelineEntry;
use App\Modules\Vault\Models\VaultItem;
use Database\Seeders\Booking\IntakeTemplateSeeder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\AccessFixtures;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\DeletionFixtures;
use Tests\Support\ErasureFixtures;
use Tests\Support\IntakeFixtures;
use Tests\Support\RightsFixtures;
use Tests\Support\SignUpFixtures;

/*
 * plan-WP-12 decision 48: the form and the recording of a booking go when the years of the health record are over, counted from the
 * newest entry in the record of that person, for an account that is still there and for an erased one. The booking stays. The
 * recording here is a real one in the test bucket.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    BookingFixtures::shop();
    (new IntakeTemplateSeeder)->run();
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->booking = BookingFixtures::held($this->user, $this->person->id, BookingFixtures::slot(CalendarFixtures::doctor(), '2027-01-18 09:00'))->refresh();
    IntakeFixtures::save($this->user, $this->booking)->assertSessionHasNoErrors();
    $sound = UploadedFile::fake()->createWithContent('a.mp4', (string) file_get_contents(base_path('tests/Fixtures/Sound/chrome-aac.mp4')));
    $this->note = app(SaveVoiceNote::class)->handle($this->user, $this->person->id, $this->booking->id, $sound);
    IntakeFixtures::put($this->booking, 'cancelled');
});

afterEach(fn () => RightsFixtures::cleanFiles());

/** Runs the job on this day (Dhaka). @return array{0: int, 1: int, 2: bool} forms and recordings that are left, and whether the sound is still in the store */
function wp12a_e_purge(string $day): array
{
    test()->clock->set(CalendarFixtures::at("{$day} 04:00"));
    app(Partitions::class)->ensureAll();
    app()->call([new PurgeIntakeAfterYearsJob, 'handle']);
    $file = test()->note->file_id;

    return [IntakeForm::query()->count(), VoiceNote::query()->count(), ! StoredFile::query()->findOrFail($file)->isDeleted() && RightsFixtures::rawObject($file) !== null];
}

/** @return list<array{string, string, int}> what the log says went: table, rule, files */
function wp12a_e_log(): array
{
    return DB::table('deletion_logs')->where('trigger', 'retention')->orderBy('data_type')->get()
        ->map(fn (object $row): array => [$row->data_type, "{$row->rule_key} {$row->rule_value}", (int) $row->files_deleted])->all();
}

it('keeps both until the years after the consult are over and takes both then, the sound in the store too', function (): void {
    $rule = 'retention.health_records.years_after_last_activity 5';

    expect(wp12a_e_purge('2032-01-18'))->toBe([1, 1, true])
        ->and(wp12a_e_purge('2032-01-19'))->toBe([0, 0, false])
        ->and(wp12a_e_log())->toBe([['intake_forms', $rule, 0], ['voice_notes', $rule, 1]])
        ->and(DB::table('deletion_logs')->where('trigger', 'retention')->distinct()->pluck('person_id')->all())->toBe([$this->person->id])
        ->and(DB::table('deletion_logs')->where('trigger', 'retention')->distinct()->count('job_run_id'))->toBe(1)
        ->and(Booking::query()->whereKey($this->booking->id)->exists())->toBeTrue()
        ->and(wp12a_e_purge('2032-01-20'))->toBe([0, 0, false])
        ->and(wp12a_e_log())->toHaveCount(2);
});

it('takes the years from the setting', function (): void {
    SignUpFixtures::setting('retention.health_records.years_after_last_activity', 7);

    expect(wp12a_e_purge('2032-01-19'))->toBe([1, 1, true])->and(wp12a_e_purge('2034-01-19'))->toBe([0, 0, false]);
});

it('starts the years again with every new entry in the health record, not with a sign-in', function (Closure $later, bool $goes): void {
    $this->clock->set(CalendarFixtures::at('2030-06-01 10:00'));
    app(Partitions::class)->ensureAll();
    $later->call($this);

    expect(wp12a_e_purge('2032-01-19'))->toBe($goes ? [0, 0, false] : [1, 1, true])
        ->and(wp12a_e_purge('2035-06-10'))->toBe([0, 0, false]);
})->with([
    'a later booking' => [function (): void {
        Booking::factory()->create(['person_id' => $this->person->id, 'status' => 'cancelled', 'slot_id' => BookingFixtures::slot(CalendarFixtures::doctor(), '2030-06-05 09:00')]);
    }, false],
    'a paper' => [function (): void {
        VaultItem::factory()->create(['person_id' => $this->person->id, 'created_at' => now()]);
    }, false],
    'a value' => [function (): void {
        Observation::factory()->create(['person_id' => $this->person->id, 'created_at' => now()]);
    }, false],
    'an entry of the timeline' => [function (): void {
        TimelineEntry::factory()->create(['person_id' => $this->person->id, 'created_at' => now()]);
    }, false],
    'a sign-in' => [function (): void {
        DB::table('users')->where('id', $this->user->id)->update(['last_login_at' => now()]);
    }, true],
    'a booking of somebody else' => [function (): void {
        Booking::factory()->create(['status' => 'cancelled', 'slot_id' => BookingFixtures::slot(CalendarFixtures::doctor(), '2030-06-05 09:00')]);
    }, true],
]);

it('keeps everything of a person under a legal hold, and takes it when the hold is lifted', function (bool $onConsult): void {
    $hold = $onConsult ? LegalHold::factory()->onConsult((string) Consult::query()->where('booking_id', $this->booking->id)->value('id'))->create()
        : LegalHold::factory()->create(['person_id' => $this->person->id]);

    expect(wp12a_e_purge('2032-01-19'))->toBe([1, 1, true]);

    $hold->forceFill(['released_at' => now(), 'released_by' => $hold->placed_by, 'release_reason' => 'The case is closed'])->save();

    expect(wp12a_e_purge('2032-01-20'))->toBe([0, 0, false]);
})->with(['on the person' => [false], 'on a consult of the person' => [true]]);

it('sees a hold that is placed while it runs', function (): void {
    $placed = false;
    DB::listen(function (QueryExecuted $query) use (&$placed): void {
        if (! $placed && str_contains($query->sql, 'from "intake_forms"')) {
            $placed = true;
            LegalHold::factory()->create(['person_id' => $this->person->id]);
        }
    });

    expect(wp12a_e_purge('2032-01-19'))->toBe([1, 1, true])->and($placed)->toBeTrue();
});

it('does the same for a person whose account was erased long ago', function (): void {
    DeletionFixtures::everythingIsBuilt();
    ErasureFixtures::run(ErasureFixtures::due($this->clock, $this->person));

    expect([IntakeForm::query()->count(), VoiceNote::query()->count()])->toBe([1, 1])
        ->and(wp12a_e_purge('2032-01-19'))->toBe([0, 0, false]);
});

it('finishes the next day what the storage refused, and lets the others go meanwhile', function (): void {
    $storage = ErasureFixtures::storageRefuses($this->note->file_id);

    expect(wp12a_e_purge('2032-01-19'))->toBe([0, 1, true])->and(wp12a_e_log())->toHaveCount(1);

    $storage->down = false;

    expect(wp12a_e_purge('2032-01-20'))->toBe([0, 0, false])->and(wp12a_e_log())->toHaveCount(2);
});

it('finishes when a run stopped after the sound was gone: from the store alone, or with its row marked', function (bool $isMarked, int $files): void {
    $file = StoredFile::query()->findOrFail($this->note->file_id);
    Storage::build(['bucket' => $file->bucket->s3Name(), 'throw' => true] + config('filesystems.disks.s3'))->delete($file->object_key);
    if ($isMarked) {
        DB::table('files')->where('id', $file->id)->update(['deleted_at' => now()]);
    }

    expect(wp12a_e_purge('2032-01-19'))->toBe([0, 0, false])
        ->and(array_column(wp12a_e_log(), 2, 0))->toBe(['intake_forms' => 0, 'voice_notes' => $files])
        ->and(StoredFile::query()->findOrFail($file->id)->isDeleted())->toBeTrue();
})->with(['from the store alone' => [false, 1], 'with its row marked' => [true, 0]]);
