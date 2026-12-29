<?php

declare(strict_types=1);

use App\Modules\Accounts\Models\LegalHold;
use App\Modules\Vault\Jobs\ExpireUploadSessionsJob;
use App\Modules\Vault\Jobs\PurgeDeletedVaultFilesJob;
use App\Modules\Vault\Jobs\SweepVaultFilesJob;
use App\Modules\Vault\Models\VaultItemPage;
use App\Modules\Vault\Support\PersonRow;
use Illuminate\Support\Facades\DB;
use Tests\Support\VaultPapers;
use Tests\Support\VaultRace;

/*
 * plan-WP-18 decisions 9, 19 and 53: something begins to stand against a delete between the moment a clean-up job chose the file
 * and the moment it deletes it. The job must look again under the lock. Each case was seen red with its lock taken out.
 */

beforeEach(function (): void {
    $this->race = new VaultRace;
    [$this->user, $this->person] = $this->race->patient();
    // Placed as the Action places it: under the lock of the person row.
    $this->hold = function (): void {
        app(PersonRow::class)->lock($this->person->id);
        LegalHold::factory()->create(['person_id' => $this->person->id, 'placed_by' => $this->user->id]);
    };
    $this->live = fn (string $file): bool => $this->race->value('SELECT deleted_at IS NULL FROM files WHERE id = ?', [$file]) === true;
});

afterEach(function (): void {
    $this->race->cleanUp();
    // A committed row left behind is counted by the tests that come after.
    expect(DB::table('files')->where('owner_person_id', $this->person->id)->count())->toBe(0);
});

it('keeps the bytes when a hold is placed between the choice and the delete', function (string $isolation, string $job): void {
    [$file, $work] = $this->race->committed(function () use ($job): array {
        if ($job === 'purge') {
            $item = VaultPapers::paper($this->person, 1, ['status' => 'deleted', 'deleted_at' => now()]);

            return [(string) $item->file_id, fn () => app()->call([new PurgeDeletedVaultFilesJob, 'handle'])];
        }
        if ($job === 'expiry') {
            $upload = VaultPapers::upload($this->user, $this->person, [1], ['status' => 'abandoned']);

            return [(string) $upload->pages[0]->file_id, fn () => app()->call([new ExpireUploadSessionsJob, 'handle'])];
        }

        return [VaultPapers::row($this->person->id, now()->toImmutable()->subDays(2)), fn () => app()->call([new SweepVaultFilesJob, 'handle'])];
    });

    expect($this->race->overlap($isolation, $this->hold, $work))->toBe(['ok', 'ok'])
        ->and(($this->live)($file))->toBeTrue();
})->with(VaultRace::LEVELS)->with(['purge', 'expiry', 'sweep']);

it('keeps a file that gets its page between the look of the sweep and its delete', function (bool $underPersonLock): void {
    [$upload, $file] = $this->race->committed(fn (): array => [VaultPapers::upload($this->user, $this->person, []), VaultPapers::row($this->person->id, now()->toImmutable()->subDays(2))]);
    $name = function () use ($upload, $file, $underPersonLock): void {
        if ($underPersonLock) {
            app(PersonRow::class)->lock($this->person->id);
        }
        VaultItemPage::factory()->create(['upload_session_id' => $upload->id, 'file_id' => $file]);
    };

    expect($this->race->overlap('READ COMMITTED', $name, fn () => app()->call([new SweepVaultFilesJob, 'handle'])))->toBe(['ok', 'ok'])
        ->and(($this->live)($file))->toBeTrue();
    // The writer of a page holds the person row; a module that only writes a foreign key holds the row of the file.
})->with(['the person row is locked' => [true], 'only the foreign key' => [false]]);
