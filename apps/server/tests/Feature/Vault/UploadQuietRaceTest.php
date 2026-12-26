<?php

declare(strict_types=1);

use App\Modules\Vault\Actions\Uploads\AddUploadPage;
use App\Modules\Vault\Actions\Uploads\OpenUpload;
use App\Modules\Vault\Models\UploadSession;
use App\Modules\Vault\Models\VaultItemPage;
use App\Modules\Vault\Support\PersonRow;
use App\Modules\Vault\Support\UploadRefused;
use App\Modules\Vault\Support\VaultProblem;
use Carbon\CarbonImmutable;
use Tests\Support\CmsFixtures;
use Tests\Support\UploadPictures;
use Tests\Support\VaultPapers;
use Tests\Support\VaultRace;

/*
 * Second review of the uploads, N2, with real commits: the upload that makes room is chosen after the lock on the person is given,
 * so two openings never end two uploads for one place, and a page that arrives at that moment is either counted or refused.
 */

beforeEach(function (): void {
    $this->race = new VaultRace;
    [$this->user, $this->person] = $this->race->patient();
    $this->open = fn () => app(OpenUpload::class)->handle($this->user, $this->person->id, 1, false, 1000);
    $this->count = fn (string $statuses): int => (int) $this->race->value("SELECT count(*) FROM upload_sessions WHERE person_id = ? AND status IN ({$statuses})", [$this->person->id]);
    /** Open uploads without a page: some that just began, some quiet for 20 minutes and more. The quiet ones, the longest first. */
    $this->uploads = fn (int $busy, int $quiet): array => $this->race->committed(function () use ($busy, $quiet): array {
        for ($i = 0; $i < $busy; $i++) {
            VaultPapers::upload($this->user, $this->person, []);
        }
        $made = [];
        for ($i = 0; $i < $quiet; $i++) {
            $at = CarbonImmutable::now()->subMinutes(20 + $quiet - $i);
            $made[] = VaultPapers::upload($this->user, $this->person, [], ['created_at' => $at, 'updated_at' => $at]);
        }

        return $made;
    });
});

afterEach(function (): void {
    $this->race->cleanUp();
});

it('gives two openings at the tenth place ten open uploads, and ends one for each that needed room', function (string $isolation, int $busy, int $quiet, array $answers, int $ended): void {
    ($this->uploads)($busy, $quiet);

    expect($this->race->overlap($isolation, $this->open, $this->open))->toBe($answers)
        ->and(($this->count)("'received', 'reduced'"))->toBe(10)
        ->and(($this->count)("'abandoned'"))->toBe($ended);
})->with(VaultRace::LEVELS)->with([
    'nine open, one of them quiet' => [8, 1, ['ok', 'ok'], 1],
    'ten open, one of them quiet' => [9, 1, ['ok', 'too_many_open_uploads'], 1],
    'ten open, all quiet' => [0, 10, ['ok', 'ok'], 2],
]);

it('refuses a page that arrives while its upload makes room, and leaves no file', function (string $isolation): void {
    [$quiet] = ($this->uploads)(9, 1);
    $page = function () use ($quiet): void {
        try {
            app(AddUploadPage::class)->handle($this->user, $this->person->id, $quiet->id, 1, UploadPictures::upload(CmsFixtures::jpeg()));
        } catch (UploadRefused $refused) {
            throw new VaultProblem($refused->reason, $refused->status);
        }
    };

    expect($this->race->overlap($isolation, $this->open, $page))->toBe(['ok', 'upload_closed'])
        ->and($this->race->value('SELECT status FROM upload_sessions WHERE id = ?', [$quiet->id]))->toBe('abandoned')
        ->and((int) $this->race->value('SELECT count(*) FROM vault_item_pages WHERE upload_session_id = ?', [$quiet->id]))->toBe(0)
        ->and((int) $this->race->value('SELECT count(*) FROM files WHERE owner_person_id = ?', [$this->person->id]))->toBe(1)
        ->and((int) $this->race->value('SELECT count(*) FROM files WHERE owner_person_id = ? AND deleted_at IS NULL', [$this->person->id]))->toBe(0);
})->with(VaultRace::LEVELS);

it('sees the page that arrived while it waited: that upload is not quiet any more', function (string $isolation): void {
    [$quiet] = ($this->uploads)(9, 1);
    $arrive = function () use ($quiet): void {
        app(PersonRow::class)->lock($this->person->id);
        VaultItemPage::factory()->create(['upload_session_id' => $quiet->id, 'page_no' => 1, 'file_id' => VaultPapers::row($this->person->id)]);
        UploadSession::query()->whereKey($quiet->id)->update(['status' => 'reduced']);
    };

    expect($this->race->overlap($isolation, $arrive, $this->open))->toBe(['ok', 'too_many_open_uploads'])
        ->and($this->race->value('SELECT status FROM upload_sessions WHERE id = ?', [$quiet->id]))->toBe('reduced')
        ->and(($this->count)("'abandoned'"))->toBe(0);
})->with(VaultRace::LEVELS);
