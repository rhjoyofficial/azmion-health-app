<?php

declare(strict_types=1);

use App\Core\Files\Models\StoredFile;
use App\Modules\Vault\Jobs\PurgeDeletedVaultFilesJob;
use App\Modules\Vault\Models\VaultItem;
use App\Modules\Vault\Models\VaultItemPage;
use Illuminate\Support\Facades\DB;
use Tests\Support\ActingFor;
use Tests\Support\CmsFixtures;
use Tests\Support\ContentFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\UploadPictures;
use Tests\Support\VaultFixtures;
use Tests\Support\VaultPapers;

/*
 * Second review of the uploads, N3: a page sent again for an upload that has ended gets one answer, whatever became of the paper.
 * Otherwise a caregiver could tell "hidden from me" from "deleted", which every other door keeps to itself.
 */

beforeEach(function (): void {
    $this->clock = VaultFixtures::boot();
    [, $this->person] = PeopleFixtures::patient();
    $this->caregiver = ActingFor::asCaregiver($this->person, ['vault_all']);
    $this->upload = VaultPapers::upload($this->caregiver, $this->person, withBytes: true);
    $this->send = function (bool $app): array {
        $data = ['page_no' => 1, 'file' => UploadPictures::upload(CmsFixtures::jpeg())];
        if ($app) {
            $answer = PeopleFixtures::api('POST', "/api/v1/profiles/{$this->person->id}/uploads/{$this->upload->id}/pages", $data, PeopleFixtures::app($this->caregiver));
        } else {
            PeopleFixtures::web($this->caregiver);
            $answer = $this->post("/app/people/{$this->person->id}/vault/uploads/{$this->upload->id}/pages", $data, ['Accept' => 'application/json']);
        }

        return [$answer->status(), $answer->json('code')];
    };
});

afterEach(fn () => ContentFixtures::removeObjects());

it('answers a page of a finished upload alike: the paper is there, hidden, deleted or purged', function (string $since, bool $app): void {
    PeopleFixtures::api('POST', "/api/v1/profiles/{$this->person->id}/vault-items", ['upload_id' => $this->upload->id, 'kind' => 'report', 'title' => 'Blood test', 'occurred_on' => '2027-01-10'],
        PeopleFixtures::app($this->caregiver) + ['Idempotency-Key' => fake()->uuid()])->assertCreated();
    $item = VaultItem::query()->sole();
    if ($since === 'hidden') {
        VaultFixtures::hide($item);
    } elseif ($since !== 'there') {
        DB::table('vault_items')->where('id', $item->id)->update(['status' => 'deleted', 'deleted_at' => $this->clock->now()]);
    }
    if ($since === 'purged') {
        app()->call([new PurgeDeletedVaultFilesJob, 'handle']);
        expect(VaultItemPage::query()->count())->toBe(0);
    }
    $files = StoredFile::query()->count();

    expect(($this->send)($app))->toBe([409, 'upload_closed'])
        ->and(StoredFile::query()->count())->toBe($files);
})->with(['there', 'hidden', 'deleted', 'purged'])->with(['website' => [false], 'app' => [true]]);

it('still answers a second try while the upload is open, and stores nothing', function (bool $app): void {
    expect(($this->send)($app))->toBe([200, null])
        ->and(StoredFile::query()->count())->toBe(1);
})->with(['website' => [false], 'app' => [true]]);

it('says "ended" also when the page arrived twice and the upload ended while the second one was drawn', function (): void {
    VaultItemPage::query()->delete();
    $isDone = false;
    StoredFile::created(function () use (&$isDone): void {
        if (! $isDone) {
            $isDone = true;
            VaultItemPage::factory()->create(['upload_session_id' => $this->upload->id, 'page_no' => 1, 'file_id' => VaultPapers::row($this->person->id)]);
            DB::table('upload_sessions')->where('id', $this->upload->id)->update(['status' => 'abandoned']);
        }
    });

    expect(($this->send)(false))->toBe([409, 'upload_closed']);
});
