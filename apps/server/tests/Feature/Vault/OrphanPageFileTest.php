<?php

declare(strict_types=1);

use App\Core\Files\FileStore;
use App\Core\Files\Models\StoredFile;
use App\Modules\Vault\Actions\Uploads\AddUploadPage;
use App\Modules\Vault\Models\UploadSession;
use App\Modules\Vault\Models\VaultItemPage;
use App\Modules\Vault\Support\UploadRefused;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Support\CmsFixtures;
use Tests\Support\ContentFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\UploadPictures;
use Tests\Support\VaultFixtures;
use Tests\Support\VaultPapers;

/*
 * plan-WP-18 decision 9: a page never leaves a file that nobody knows. The picture is stored first and its page row written
 * after it; whatever happens in between, the file goes again, unless a row names it.
 */

beforeEach(function (): void {
    VaultFixtures::boot();
    [$this->user, $this->person] = PeopleFixtures::patient();
    $this->upload = VaultPapers::upload($this->user, $this->person, [], ['page_count' => 2, 'target_bytes' => 1024 * 1024]);
    $this->actingAs($this->user);
    $this->send = fn (int $page = 1) => app(AddUploadPage::class)->handle($this->user, $this->person->id, $this->upload->id, $page, UploadPictures::upload(CmsFixtures::jpeg()));
});

afterEach(function (): void {
    ContentFixtures::removeObjects();
});

/** Runs $meanwhile once, after a picture was stored and before its page row is written. */
function opfMeanwhile(Closure $meanwhile): void
{
    $isDone = false;
    StoredFile::created(function (StoredFile $file) use (&$isDone, $meanwhile): void {
        if (! $isDone) {
            $isDone = true;
            $meanwhile($file);
        }
    });
}

/** @return list<string> the pictures of pages that still have their bytes */
function opfLive(): array
{
    return array_values(StoredFile::query()->whereNull('deleted_at')->where('object_key', 'like', '%/pages/%')->orderBy('id')->pluck('id')->all());
}

it('keeps the page that was there first and deletes the second picture', function (): void {
    $first = null;
    opfMeanwhile(function () use (&$first): void {
        $first = VaultPapers::row($this->person->id);
        VaultItemPage::factory()->create(['upload_session_id' => $this->upload->id, 'page_no' => 1, 'file_id' => $first]);
    });

    ($this->send)();

    expect(VaultItemPage::query()->sole()->file_id)->toBe($first)
        ->and(opfLive())->toBe([$first]);
});

it('leaves no file when the upload ended meanwhile', function (string $status): void {
    opfMeanwhile(fn () => DB::table('upload_sessions')->where('id', $this->upload->id)->update(['status' => $status, 'refuse_reason' => 'wrong_type']));

    expect(fn () => ($this->send)())->toThrow(UploadRefused::class, 'upload_closed')
        ->and(opfLive())->toBe([])
        ->and(VaultItemPage::query()->count())->toBe(0);
})->with(['abandoned', 'expired', 'refused']);

it('leaves no file when the caregiver lost the right meanwhile', function (): void {
    [$caregiver, $person] = VaultFixtures::visitor('caregiver with vault_all');
    $upload = VaultPapers::upload($caregiver, $person, []);
    opfMeanwhile(fn () => DB::table('access_grants')->where('person_id', $person->id)->update(['revoked_at' => '2027-01-15 06:00:00+00']));

    expect(fn () => app(AddUploadPage::class)->handle($caregiver, $person->id, $upload->id, 1, UploadPictures::upload(CmsFixtures::jpeg())))->toThrow(NotFoundHttpException::class)
        ->and(opfLive())->toBe([]);
});

it('keeps the file when the page was written and only the answer was lost', function (): void {
    $isLost = false;
    Event::listen(TransactionCommitted::class, function () use (&$isLost): void {
        if (! $isLost && VaultItemPage::query()->exists()) {
            $isLost = true;
            throw new RuntimeException('the answer was lost');
        }
    });

    expect(fn () => ($this->send)())->toThrow(RuntimeException::class, 'the answer was lost');
    $page = VaultItemPage::query()->sole();
    expect(opfLive())->toBe([$page->file_id]);

    // The browser sends it again and hears that the page is there.
    ($this->send)();
    expect(VaultItemPage::query()->sole()->id)->toBe($page->id)->and(opfLive())->toBe([$page->file_id]);
});

it('stores nothing for a page that is there already, and says "ended" for it when the upload is closed since', function (): void {
    ($this->send)();
    ($this->send)();
    expect(StoredFile::query()->count())->toBe(1);
    DB::table('upload_sessions')->where('id', $this->upload->id)->update(['status' => 'abandoned']);

    expect(fn () => ($this->send)())->toThrow(UploadRefused::class, 'upload_closed')
        ->and(StoredFile::query()->count())->toBe(1)
        ->and(fn () => ($this->send)(2))->toThrow(UploadRefused::class, 'upload_closed');
});

it('refuses to run inside a transaction of the caller', function (): void {
    expect(fn () => DB::transaction(fn () => ($this->send)()))->toThrow(LogicException::class)
        ->and(StoredFile::query()->count())->toBe(0);
});

it('writes the size of the picture it stored, and the upload has pages from the first one on', function (): void {
    ($this->send)();

    $page = VaultItemPage::query()->sole();
    [$width, $height] = (array) getimagesizefromstring(app(FileStore::class)->read(StoredFile::query()->findOrFail($page->file_id)));
    expect([$page->page_no, $page->width_px, $page->height_px])->toBe([1, $width, $height])
        ->and(UploadSession::query()->sole()->status)->toBe('reduced');
});
