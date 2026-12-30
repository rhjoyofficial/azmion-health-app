<?php

declare(strict_types=1);

use App\Modules\Calls\Models\CallMessage;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\DoctorCredentialFile;
use App\Modules\Services\Models\InsuranceClaim;
use App\Modules\Vault\Models\UploadSession;
use App\Modules\Vault\Models\VaultItemPage;
use App\Modules\Vault\Support\FileReferencesCheck;
use App\Modules\Vault\Support\FilesPointedAt;
use App\Modules\Vault\Support\UnknownFileReference;
use Database\Factories\Vault\VaultItemFactory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\PeopleFixtures;
use Tests\Support\VaultFixtures;

/*
 * plan-WP-18 decision 9 (H1, H2): which files a row still names. The list is held against the database, and whatever it does
 * not know stops everything that deletes files.
 */

beforeEach(function (): void {
    VaultFixtures::boot();
    [, $this->person] = PeopleFixtures::patient();
    $this->files = new FilesPointedAt;
});

/** @param list<string> $ids */
function fpaArray(array $ids): string
{
    return '{'.implode(',', $ids).'}';
}

it('knows every reference to a file that the database has', function (): void {
    expect(fn () => $this->files->compare())->not->toThrow(Throwable::class)
        ->and(fn () => (new FileReferencesCheck)->run())->not->toThrow(Throwable::class);
});

it('names the files a row of the vault points at, and no other', function (): void {
    [$report, $original, $reduced, $kept, $page, $orphan] = array_map(fn (): string => VaultItemFactory::sampleFileId(), range(1, 6));
    $item = VaultFixtures::item($this->person, ['file_id' => $report, 'original_file_id' => $original]);
    UploadSession::factory()->create(['person_id' => $this->person->id, 'from_pdf' => true, 'reduced_file_id' => $reduced, 'original_file_id' => $kept]);
    VaultItemPage::factory()->create(['vault_item_id' => $item->id, 'file_id' => $page]);

    expect($this->files->among([$report, $original, $reduced, $kept, $page, $orphan]))
        ->toEqualCanonicalizing([$report, $original, $reduced, $kept, $page])
        ->and($this->files->among([$orphan]))->toBe([])
        ->and($this->files->among([]))->toBe([]);
});

it('names a file that only a page of a doctor\'s document, or only a photo waiting for approval, points at', function (): void {
    [$sheet, $photo, $orphan] = [VaultItemFactory::sampleFileId(), VaultItemFactory::sampleFileId(), VaultItemFactory::sampleFileId()];
    DoctorCredentialFile::factory()->create(['file_id' => $sheet]);
    Doctor::factory()->create(['photo_file_id' => null, 'pending_photo_file_id' => $photo]);

    expect($this->files->among([$sheet, $orphan]))->toBe([$sheet])
        ->and($this->files->among([$photo, $orphan]))->toBe([$photo]);
});

it('knows the line of a call that names a paper, and does not let it hold the file: the record decides', function (): void {
    $file = VaultItemFactory::sampleFileId();
    CallMessage::factory()->create(['body_enc' => null, 'file_id' => $file]);
    expect($this->files->among([$file]))->toBe([]);
    VaultFixtures::item($this->person, ['file_id' => $file]);

    expect($this->files->among([$file]))->toBe([$file]);
});

it('does not count the rows that go together with the file', function (): void {
    [$mine, $shared] = [VaultItemFactory::sampleFileId(), VaultItemFactory::sampleFileId()];
    $item = VaultFixtures::item($this->person, ['file_id' => null, 'original_file_id' => $shared]);
    $page = VaultItemPage::factory()->create(['vault_item_id' => $item->id, 'file_id' => $mine]);
    $other = VaultFixtures::item($this->person, ['file_id' => $shared]);

    expect($this->files->among([$mine, $shared], ['vault_items' => [$item->id], 'vault_item_pages' => [$page->id]]))->toBe([$shared])
        ->and($this->files->among([$mine, $shared], ['vault_items' => [$item->id, $other->id]]))->toBe([$mine]);
});

it('reads a list of ids too: a paper of an insurance claim is named', function (): void {
    [$paper, $second, $orphan] = [VaultItemFactory::sampleFileId(), VaultItemFactory::sampleFileId(), VaultItemFactory::sampleFileId()];
    $claim = InsuranceClaim::factory()->create();
    DB::update('UPDATE insurance_claims SET document_file_ids = ?::uuid[] WHERE id = ?', [fpaArray([(string) Str::uuid7(), $paper, $second]), $claim->id]);

    expect($this->files->among([$paper, $orphan]))->toBe([$paper])
        ->and($this->files->among([$paper, $second], ['insurance_claims' => [$claim->id]]))->toBe([]);
});

it('stops when the database refers to files in a way the list does not know', function (string $change, string $named): void {
    DB::statement($change);
    $file = VaultItemFactory::sampleFileId();

    expect(fn () => $this->files->among([$file]))->toThrow(UnknownFileReference::class, $named)
        ->and(fn () => $this->files->among([]))->toThrow(UnknownFileReference::class, $named)
        ->and(fn () => (new FileReferencesCheck)->run())->toThrow(UnknownFileReference::class, $named);
})->with([
    'a new list of file ids' => ['ALTER TABLE support_tasks ADD COLUMN extra_file_ids uuid[] NULL', 'support_tasks.extra_file_ids[] is not in the list'],
    'a new id without a key' => ['ALTER TABLE support_tasks ADD COLUMN scan_file uuid NULL', 'support_tasks.scan_file is not in the list'],
    'a new foreign key under another name' => ['ALTER TABLE support_tasks ADD COLUMN attachment uuid NULL REFERENCES files (id)', 'support_tasks.attachment is not in the list'],
    'a column that is gone' => ['ALTER TABLE voice_notes RENAME COLUMN file_id TO sound_id', 'voice_notes.file_id is gone'],
]);
