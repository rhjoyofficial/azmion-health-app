<?php

declare(strict_types=1);

use App\Core\DataRights\HealthRecord\DeleteEndedFilesJob;
use App\Core\Time\TestClock;
use App\Modules\Accounts\Models\LegalHold;
use App\Modules\Accounts\Models\Person;
use App\Modules\Vault\Models\VaultItem;
use Illuminate\Support\Facades\DB;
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

it('leaves a file that got a name again after the list was read', function (string $level) use ($job): void {
    $answer = $this->pair->raceThenAgain($level, fn () => VaultItem::factory()->create(['person_id' => $this->person->id, 'file_id' => $this->file]), $job);

    expect($answer)->toBe(['waited' => true, 'value' => null, 'error' => null])->and(w25f_gone())->toBe([0, 0]);
})->with(RacePair::LEVELS);

it('takes the file when nothing is in its way', function () use ($job): void {
    $this->pair->on($job);

    expect(w25f_gone())->toBe([1, 1]);
});
