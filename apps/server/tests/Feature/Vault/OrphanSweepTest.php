<?php

declare(strict_types=1);

use App\Core\Queues\QueueName;
use App\Modules\Accounts\Models\LegalHold;
use App\Modules\Services\Models\InsuranceClaim;
use App\Modules\Vault\Jobs\SweepVaultFilesJob;
use App\Modules\Vault\Support\FileReferencesCheck;
use App\Modules\Vault\Support\UnknownFileReference;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\ContentFixtures;
use Tests\Support\DeletionFixtures;
use Tests\Support\ErasureFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\VaultFixtures;
use Tests\Support\VaultPapers;

/*
 * plan-WP-18 decision 9: the sweep finds the files of the vault that no row names (the server died between the file and its page)
 * and deletes only what it is sure about. The race against a reference that is written meanwhile is in VaultCleanUpRaceTest.
 */

beforeEach(function (): void {
    $this->clock = VaultFixtures::boot();
    [$this->user, $this->person] = PeopleFixtures::patient();
    $this->twoDaysAgo = $this->clock->now()->subDays(2);
    // The queue of the tests is `sync`: a job that queues itself again runs on at once, to the end.
    $this->sweep = fn (bool $full = false) => SweepVaultFilesJob::dispatch(null, $full);
});

afterEach(function (): void {
    ContentFixtures::removeObjects();
});

it('deletes a file that nothing names, with its bytes, and no other', function (): void {
    $orphan = VaultPapers::file($this->person->id, 'lost');
    $paper = VaultPapers::paper($this->person, 2, withBytes: true);
    $upload = VaultPapers::upload($this->user, $this->person, [1], withBytes: true);
    $this->clock->advance('25 hours');

    ($this->sweep)();

    expect(VaultPapers::live([$orphan->id]))->toBe([])
        ->and(VaultPapers::hasObject($orphan))->toBeFalse()
        ->and(VaultPapers::live([...$paper->pages()->pluck('file_id'), $upload->pages[0]->file_id]))->toHaveCount(3);
});

it('leaves a file that only an insurance claim names', function (): void {
    $file = VaultPapers::row($this->person->id, $this->twoDaysAgo);
    $claim = InsuranceClaim::factory()->create(['person_id' => $this->person->id]);
    DB::update('UPDATE insurance_claims SET document_file_ids = ?::uuid[] WHERE id = ?', ['{'.$file.'}', $claim->id]);

    ($this->sweep)(true);

    expect(VaultPapers::live([$file]))->toBe([$file]);
});

it('never touches a file that another module may have stored', function (array $values): void {
    $file = VaultPapers::row($this->person->id, $this->twoDaysAgo, $values);

    ($this->sweep)(true);

    expect(VaultPapers::live([$file]))->toBe([$file]);
})->with([
    'the vault key of other modules' => [['object_key' => 'persons/01a2a78e-08db-7bf7-9f7a-b3147daf8c4f/2027/01/x']],
    'a key that only looks alike' => [['object_key' => 'persons/pages/2027/01/x']],
    'another bucket' => [['bucket' => 'exports']],
]);

it('stops when the database refers to files in a way nobody knows, and health says so', function (string $change): void {
    $file = VaultPapers::row($this->person->id, $this->twoDaysAgo);
    DB::statement($change);

    expect($this->sweep)->toThrow(UnknownFileReference::class)
        ->and(VaultPapers::live([$file]))->toBe([$file])
        ->and(fn () => (new FileReferencesCheck)->run())->toThrow(UnknownFileReference::class);
})->with([
    'a list of ids' => ['ALTER TABLE support_tasks ADD COLUMN extra_file_ids uuid[] NULL'],
    'a foreign key' => ['ALTER TABLE support_tasks ADD COLUMN attachment uuid NULL REFERENCES files (id)'],
]);

it('leaves a young file, and the hourly look leaves the old ones to the full look', function (): void {
    $young = VaultPapers::row($this->person->id, $this->clock->now()->subHours(23));
    $middle = VaultPapers::row($this->person->id, $this->clock->now()->subHours(25));
    $old = VaultPapers::row($this->person->id, $this->clock->now()->subDays(8));

    ($this->sweep)();
    expect(VaultPapers::live([$young, $middle, $old]))->toEqualCanonicalizing([$young, $old]);

    ($this->sweep)(true);
    expect(VaultPapers::live([$young, $middle, $old]))->toBe([$young]);
});

it('waits for a person under a hold and for a switched-off account', function (string $why): void {
    $file = VaultPapers::row($this->person->id, $this->twoDaysAgo);
    $why === 'hold' ? LegalHold::factory()->create(['person_id' => $this->person->id]) : DeletionFixtures::off($this->person);

    ($this->sweep)(true);

    expect(VaultPapers::live([$file]))->toBe([$file]);
})->with(['hold', 'switched off']);

it('finds the one lost file behind 2,000 that live, by queueing itself again', function (): void {
    $named = VaultPapers::rows($this->person->id, 2000, $this->clock->now()->subDays(30));
    DB::update('UPDATE insurance_claims SET document_file_ids = ?::uuid[] WHERE id = ?', ['{'.implode(',', $named).'}', InsuranceClaim::factory()->create()->id]);
    $lost = VaultPapers::row($this->person->id, $this->clock->now()->subDays(20));
    Queue::fake();

    app()->call([new SweepVaultFilesJob(null, true), 'handle']);

    expect(VaultPapers::live([$lost]))->toBe([$lost]);
    Queue::assertPushed(SweepVaultFilesJob::class, 1);
    $next = Queue::pushed(SweepVaultFilesJob::class)->sole();
    expect([$next->afterId, $next->full, $next->queue])->toBe([end($named), true, QueueName::Maintenance->value]);

    app()->call([$next, 'handle']);

    expect(VaultPapers::live([$lost]))->toBe([]);
    Queue::assertPushed(SweepVaultFilesJob::class, 1);
});

it('deletes 300 files a job at most and goes on where it stopped', function (): void {
    $lost = VaultPapers::rows($this->person->id, 350, $this->twoDaysAgo);
    Queue::fake();

    app()->call([new SweepVaultFilesJob, 'handle']);

    expect(VaultPapers::live($lost))->toBe(array_slice($lost, 300));
    expect(Queue::pushed(SweepVaultFilesJob::class)->sole()->afterId)->toBe($lost[299]);
});

it('passes over a file it cannot delete', function (): void {
    [$bad, $good] = VaultPapers::rows($this->person->id, 2, $this->twoDaysAgo);
    ErasureFixtures::storageRefuses($bad);

    ($this->sweep)();

    expect(VaultPapers::live([$bad, $good]))->toBe([$bad]);
});
