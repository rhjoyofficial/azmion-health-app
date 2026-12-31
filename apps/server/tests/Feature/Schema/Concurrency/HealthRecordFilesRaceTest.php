<?php

declare(strict_types=1);

use App\Core\DataRights\ErasureRun;
use App\Core\DataRights\HealthRecord\DeleteEndedFilesJob;
use App\Core\DataRights\HealthRecord\HealthRecordRule;
use App\Core\DataRights\HealthRecord\HealthRecordYears;
use App\Core\DataRights\Retention\RetentionTerm;
use App\Core\Time\TestClock;
use App\Modules\Accounts\Models\LegalHold;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Models\PersonAllergy;
use App\Modules\Vault\Models\VaultItem;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\ErasureFixtures;
use Tests\Support\LocalBuckets;
use Tests\Support\RacePair;

/*
 * The files of an ended health record beside something else at the same instant (plan-WP-25, "Locks and what happens at once"). A file that
 * is gone cannot come back, so the job asks for everything once more behind the lock of the person: two connections that commit.
 */

beforeEach(function (): void {
    LocalBuckets::use();
    TestClock::install('2027-01-15 06:00:00');
    $this->pair = new RacePair;
    [$this->person, $this->file] = $this->pair->committed(function (): array {
        $person = Person::factory()->create();
        $file = ErasureFixtures::file($person, 'vault');
        DB::table('files')->where('id', $file)->update(['ended_person_id' => $person->id]);

        return [$person, $file];
    });
});

afterEach(function (): void {
    $this->pair->down();
});

/** @return array{int, int} files that are gone, lines that say so */
function w25f_gone(): array
{
    return test()->pair->on(fn (): array => [DB::table('files')->where('id', test()->file)->whereNotNull('deleted_at')->count(), DB::table('deletion_logs')->where('record_id', test()->file)->count()]);
}

$job = fn () => app()->call([new DeleteEndedFilesJob, 'handle']);

it('leaves the file of a person whose legal hold is placed after the list was read', function (string $level) use ($job): void {
    $answer = $this->pair->raceThenAgain($level, fn () => LegalHold::factory()->create(['person_id' => $this->person->id]), $job);

    expect($answer)->toBe(['waited' => true, 'value' => null, 'error' => null])->and(w25f_gone())->toBe([0, 0]);
})->with(RacePair::LEVELS);

// At READ COMMITTED only: the app never sets another level (config/database.php), and there each question sees what was committed before it. A new name leaves the row of the file as it is, so a stricter level has nothing that tells it.
it('leaves a file that got a name again after the list was read', function () use ($job): void {
    $answer = $this->pair->race('READ COMMITTED', fn () => VaultItem::factory()->create(['person_id' => $this->person->id, 'file_id' => $this->file]), $job);

    expect($answer)->toBe(['waited' => true, 'value' => null, 'error' => null])->and(w25f_gone())->toBe([0, 0]);
});

it('ends no record while an entry of that second is on its way: it waits and sees it', function (): void {
    $this->pair->committed(function (): void {
        DB::table('persons')->where('id', $this->person->id)->update(['birth_date' => '1980-01-01', 'created_at' => '2015-01-01 00:00:00+00']);
        PersonAllergy::factory()->create(['person_id' => $this->person->id, 'created_at' => '2015-01-02 00:00:00+00']);
    });
    $sweep = fn (): int => app(HealthRecordRule::class)->sweep(new RetentionTerm(HealthRecordYears::RULE, 5, CarbonImmutable::now()),
        new ErasureRun('retention', HealthRecordYears::RULE, '5', (string) Str::uuid7()), null, 200)->rows;
    $answer = $this->pair->race('READ COMMITTED', fn () => PersonAllergy::factory()->create(['person_id' => $this->person->id, 'created_at' => CarbonImmutable::now()]), $sweep);

    expect($answer)->toBe(['waited' => true, 'value' => 0, 'error' => null])
        ->and($this->pair->on(fn (): int => PersonAllergy::query()->count()))->toBe(2)
        // The way itself is open: without the entry of today the record goes.
        ->and($this->pair->on(function () use ($sweep): int {
            PersonAllergy::query()->where('created_at', '>', '2020-01-01')->delete();

            return $sweep();
        }))->toBe(1);
});

it('takes the file when nothing is in its way', function () use ($job): void {
    $this->pair->on($job);

    expect(w25f_gone())->toBe([1, 1]);
});
