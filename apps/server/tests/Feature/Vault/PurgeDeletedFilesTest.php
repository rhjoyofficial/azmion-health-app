<?php

declare(strict_types=1);

use App\Core\Files\Models\StoredFile;
use App\Modules\Accounts\Models\LegalHold;
use App\Modules\Accounts\Models\Person;
use App\Modules\Booking\Models\Booking;
use App\Modules\Calls\Models\Consult;
use App\Modules\Prescriptions\Models\PrescriptionItem;
use App\Modules\Services\Models\InsuranceClaim;
use App\Modules\Vault\Jobs\PurgeDeletedVaultFilesJob;
use App\Modules\Vault\Models\VaultItem;
use App\Modules\Vault\Models\VaultItemPage;
use App\Modules\Vault\Support\UnknownFileReference;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\ContentFixtures;
use Tests\Support\DeletionFixtures;
use Tests\Support\ErasureFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\VaultFixtures;
use Tests\Support\VaultPapers;

/*
 * plan-WP-18 decision 19, second half: the title and the files of a deleted upload go together, by the hourly job. The race
 * against a legal hold is in VaultCleanUpRaceTest.
 */

beforeEach(function (): void {
    $this->clock = VaultFixtures::boot();
    [$this->user, $this->person] = PeopleFixtures::patient();
    $this->run = fn () => app()->call([new PurgeDeletedVaultFilesJob, 'handle']);
});

afterEach(function (): void {
    ContentFixtures::removeObjects();
});

/** A deleted upload of this person. @param array<string, mixed> $values */
function pdfDeleted(Person $person, int $pages = 1, array $values = [], bool $withBytes = false): VaultItem
{
    return VaultPapers::paper($person, $pages, $values + ['title' => 'HIV test', 'status' => 'deleted', 'deleted_at' => now()], $withBytes);
}

it('removes title, pages and files together, with one log row for each file', function (): void {
    $item = pdfDeleted($this->person, 2, ['original_file_id' => VaultPapers::file($this->person->id, 'the pdf', 'application/pdf')->id], withBytes: true);
    $files = VaultPapers::filesOf($item);
    $active = VaultPapers::paper($this->person, 1, withBytes: true);
    $this->clock->advance('1 hour');

    ($this->run)();
    ($this->run)();

    $row = $item->refresh();
    $logs = DB::table('deletion_logs')->orderBy('id')->get();
    expect($row->only(['title', 'status']))->toBe(['title' => 'Deleted item', 'status' => 'deleted'])
        ->and($row->purged_at?->equalTo($this->clock->now()))->toBeTrue()
        ->and($row->deleted_at?->equalTo($this->clock->now()->subHour()))->toBeTrue()
        ->and(VaultItemPage::query()->pluck('vault_item_id')->all())->toBe([$active->id])
        ->and($files)->toHaveCount(3)
        ->and(VaultPapers::live(array_column($files, 'id')))->toBe([])
        ->and(array_filter($files, VaultPapers::hasObject(...)))->toBe([])
        ->and(VaultPapers::hasObject(VaultPapers::filesOf($active)[0]))->toBeTrue()
        ->and($logs->pluck('record_id')->all())->toEqualCanonicalizing(array_column($files, 'id'))
        ->and($logs->map(fn (object $log): array => [$log->data_type, $log->person_id, $log->method, $log->trigger, $log->rule_key, $log->rule_value, $log->files_deleted])->unique()->all())
        ->toBe([['files', $this->person->id, 'deleted', 'data_rights', 'vault.item.deleted', $item->id, 1]])
        ->and($logs->pluck('job_run_id')->unique())->toHaveCount(1);
});

it('waits while something stands against it, and goes when that is over', function (Closure $begin, Closure $end): void {
    $item = pdfDeleted($this->person);
    $reason = $begin($item, $this->person);

    ($this->run)();
    expect([$item->refresh()->title, $item->purged_at, VaultPapers::live([$item->file_id])])->toBe(['HIV test', null, [$item->file_id]]);

    $end($reason, $item);
    ($this->run)();
    expect([$item->refresh()->title, VaultPapers::live([$item->file_id])])->toBe(['Deleted item', []]);
})->with([
    'a legal hold' => [
        fn (VaultItem $item, Person $person) => LegalHold::factory()->create(['person_id' => $person->id]),
        fn (LegalHold $hold) => $hold->forceFill(['released_by' => $hold->placed_by, 'released_at' => CarbonImmutable::now(), 'release_reason' => 'The court order was lifted'])->save(),
    ],
    'a switched-off account' => [
        fn (VaultItem $item, Person $person) => DeletionFixtures::off($person),
        fn ($request) => $request->forceFill(['status' => 'cancelled'])->save(),
    ],
    'a prescription that rests on it' => [
        fn (VaultItem $item) => PrescriptionItem::factory()->create(['prior_evidence_vault_item_id' => $item->id]),
        fn (PrescriptionItem $row) => DB::table('prescription_items')->where('id', $row->id)->update(['prior_evidence_vault_item_id' => null]),
    ],
    'a consult it belongs to' => [
        fn (VaultItem $item) => DB::table('vault_items')->where('id', $item->id)->update([
            'consult_id' => Consult::factory()->create(['booking_id' => Booking::factory()->create(['person_id' => $item->person_id])->id])->id,
        ]),
        fn (int $rows, VaultItem $item) => DB::table('vault_items')->where('id', $item->id)->update(['consult_id' => null]),
    ],
]);

it('never touches a deleted paper that was not an upload', function (): void {
    $item = pdfDeleted($this->person, 1, ['source' => 'system']);

    ($this->run)();

    expect([$item->refresh()->title, $item->purged_at])->toBe(['HIV test', null]);
});

it('reaches the one free paper behind 301 that must wait', function (): void {
    [, $held] = PeopleFixtures::patient('Kamal Hossain');
    LegalHold::factory()->create(['person_id' => $held->id]);
    $files = VaultPapers::rows($held->id, 301);
    foreach ($files as $file) {
        VaultFixtures::item($held, ['status' => 'deleted', 'deleted_at' => $this->clock->now()->subDay(), 'file_id' => $file]);
    }
    $free = pdfDeleted($this->person);

    ($this->run)();

    expect($free->refresh()->purged_at)->not->toBeNull()
        ->and(VaultItem::query()->whereNotNull('purged_at')->count())->toBe(1);
});

it('deletes about 300 files a run, the oldest papers first', function (): void {
    $items = [];
    foreach (range(1, 7) as $day) {
        $items[] = pdfDeleted($this->person, 50, ['deleted_at' => $this->clock->now()->subDays(8 - $day)]);
    }

    ($this->run)();
    expect(array_map(fn (VaultItem $item): bool => $item->refresh()->purged_at !== null, $items))->toBe([true, true, true, true, true, true, false]);

    ($this->run)();
    expect($items[6]->refresh()->purged_at)->not->toBeNull();
});

it('keeps a file that another record names, and takes the title and the rest', function (): void {
    $item = pdfDeleted($this->person, 2);
    [$claimed, $free] = $item->pages()->pluck('file_id')->all();
    $claim = InsuranceClaim::factory()->create(['person_id' => $this->person->id]);
    DB::update('UPDATE insurance_claims SET document_file_ids = ?::uuid[] WHERE id = ?', ['{'.$claimed.'}', $claim->id]);

    ($this->run)();

    expect([$item->refresh()->title, $item->purged_at === null, VaultPapers::live([$claimed, $free])])->toBe(['Deleted item', false, [$claimed]])
        ->and(DB::table('deletion_logs')->pluck('record_id')->all())->toBe([$free]);
});

it('does not stumble over its own upload session', function (): void {
    $item = pdfDeleted($this->person);
    VaultPapers::upload($this->user, $this->person, [], ['status' => 'confirmed', 'vault_item_id' => $item->id, 'reduced_file_id' => $item->file_id]);

    ($this->run)();

    expect(VaultPapers::live([$item->file_id]))->toBe([]);
});

it('logs a file that is gone already no second time', function (): void {
    $item = pdfDeleted($this->person, 2);
    [$gone, $there] = $item->pages()->pluck('file_id')->all();
    DB::table('files')->where('id', $gone)->update(['deleted_at' => $this->clock->now()]);

    ($this->run)();

    expect($item->refresh()->purged_at)->not->toBeNull()
        ->and(DB::table('deletion_logs')->pluck('record_id')->all())->toBe([$there]);
});

it('rolls the paper back when the storage fails on its second file, goes on with the next, and repairs it later', function (): void {
    $item = pdfDeleted($this->person, 2, ['deleted_at' => $this->clock->now()->subDay()], withBytes: true);
    $next = pdfDeleted($this->person);
    $files = VaultPapers::filesOf($item);
    $storage = ErasureFixtures::storageRefuses($files[1]->id);

    ($this->run)();
    expect([$item->refresh()->title, $item->purged_at, $item->pages()->count()])->toBe(['HIV test', null, 2])
        ->and(VaultPapers::live(array_column($files, 'id')))->toHaveCount(2)
        // The first file is gone from the bucket, and its row is live again.
        ->and(array_map(VaultPapers::hasObject(...), $files))->toBe([false, true])
        ->and($next->refresh()->purged_at)->not->toBeNull();

    $storage->down = false;
    ($this->run)();
    expect($item->refresh()->purged_at)->not->toBeNull()
        ->and(VaultPapers::live(array_column($files, 'id')))->toBe([])
        ->and(DB::table('deletion_logs')->whereIn('record_id', array_column($files, 'id'))->count())->toBe(2);
});

it('deletes nothing at all while the database refers to files in a way nobody knows', function (string $change): void {
    $item = pdfDeleted($this->person);
    DB::statement($change);

    expect($this->run)->toThrow(UnknownFileReference::class)
        ->and([$item->refresh()->title, StoredFile::query()->whereNotNull('deleted_at')->count()])->toBe(['HIV test', 0]);
})->with([
    'a list of ids' => ['ALTER TABLE support_tasks ADD COLUMN extra_file_ids uuid[] NULL'],
    'a foreign key' => ['ALTER TABLE support_tasks ADD COLUMN attachment uuid NULL REFERENCES files (id)'],
]);

it('finishes a paper that has no file at all', function (): void {
    $item = pdfDeleted($this->person, 0, ['title' => 'No picture '.Str::random(4)]);

    ($this->run)();

    expect([$item->refresh()->title, $item->purged_at === null])->toBe(['Deleted item', false]);
});
