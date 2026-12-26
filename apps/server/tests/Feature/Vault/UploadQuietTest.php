<?php

declare(strict_types=1);

use App\Core\Files\Models\StoredFile;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Models\User;
use App\Modules\Accounts\Models\Person;
use App\Modules\Vault\Models\UploadSession;
use App\Modules\Vault\Models\VaultItemPage;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\ActingFor;
use Tests\Support\CmsFixtures;
use Tests\Support\ContentFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\UploadPdfs;
use Tests\Support\UploadPictures;
use Tests\Support\VaultFixtures;
use Tests\Support\VaultPapers;

/*
 * Second review of the uploads, N2: ten uploads broke off on a weak line, and nobody can finish or discard them, because no page
 * names them again. At the ceiling the upload that has been quiet the longest makes room, when nothing has arrived for it for 15
 * minutes. What still moves is never ended.
 */

beforeEach(function (): void {
    $this->clock = VaultFixtures::boot();
    [$this->user, $this->person] = PeopleFixtures::patient();
    uqtMost(3);
});

afterEach(fn () => ContentFixtures::removeObjects());

function uqtMost(int $max): void
{
    app(SettingsService::class)->asSystem()->set('vault.max_open_uploads', $max, SettingScope::global(), 'Test');
}

function uqtOpen(User $user, Person $person): TestResponse
{
    return PeopleFixtures::api('POST', "/api/v1/profiles/{$person->id}/uploads", ['page_count' => 1, 'from_pdf' => false, 'original_bytes' => 1000], PeopleFixtures::app($user));
}

/** An open upload whose opening, first page and later pages arrived this many minutes ago. @param list<int> $pages */
function uqtUpload(User $user, Person $person, int $openedAgo, array $pages = [], array $values = [], bool $withBytes = false): UploadSession
{
    $upload = VaultPapers::upload($user, $person, $pages === [] ? [] : range(1, count($pages)), ['page_count' => 5] + $values, $withBytes);
    $at = fn (int $minutes): string => test()->clock->now()->subMinutes($minutes)->format('Y-m-d H:i:sP');
    foreach ($pages as $index => $ago) {
        DB::table('vault_item_pages')->where('upload_session_id', $upload->id)->where('page_no', $index + 1)->update(['created_at' => $at($ago)]);
    }
    // The first page is the last thing that writes the row itself; a later page leaves no mark on it.
    DB::table('upload_sessions')->where('id', $upload->id)->update(['created_at' => $at($openedAgo), 'updated_at' => $at($pages[0] ?? $openedAgo)]);

    return $upload->refresh();
}

/** @return list<object> */
function uqtEnded(): array
{
    return DB::table('audit_logs')->where('action', 'vault.upload.abandoned')->get(['subject_id', 'reason', 'actor_user_id'])->all();
}

it('makes room by ending the one that has been quiet the longest, with its files, and says why in the audit log', function (): void {
    $first = uqtUpload($this->user, $this->person, 60, [30], withBytes: true);
    $quietest = uqtUpload($this->user, $this->person, 50, [49, 40], withBytes: true);
    $third = uqtUpload($this->user, $this->person, 20);
    $files = StoredFile::query()->whereIn('id', $quietest->pages()->pluck('file_id'))->get();

    uqtOpen($this->user, $this->person)->assertCreated();

    expect($quietest->refresh()->status)->toBe('abandoned')
        ->and([$first->refresh()->status, $third->refresh()->status])->toBe(['reduced', 'received'])
        ->and(UploadSession::query()->whereIn('status', ['received', 'reduced'])->count())->toBe(3)
        ->and($files)->toHaveCount(2)
        ->and($files->filter(fn (StoredFile $file): bool => VaultPapers::hasObject($file))->all())->toBe([])
        ->and(StoredFile::query()->whereNull('deleted_at')->count())->toBe(1)
        ->and(VaultItemPage::query()->pluck('upload_session_id')->all())->toBe([$first->id])
        ->and(uqtEnded())->toEqual([(object) ['subject_id' => $quietest->id, 'reason' => 'quiet for 15 minutes, made room for a new upload', 'actor_user_id' => $this->user->id]]);
});

it('opens again after ten that broke off, as often as it is asked, one for one', function (): void {
    uqtMost(10);
    for ($i = 1; $i <= 10; $i++) {
        uqtOpen($this->user, $this->person)->assertCreated();
    }
    $this->clock->advance('15 minutes');

    for ($i = 1; $i <= 10; $i++) {
        uqtOpen($this->user, $this->person)->assertCreated();
        expect(UploadSession::query()->whereIn('status', ['received', 'reduced'])->count())->toBe(10)
            ->and(uqtEnded())->toHaveCount($i);
    }

    // Now all ten are new.
    uqtOpen($this->user, $this->person)->assertStatus(409)->assertJsonPath('code', 'too_many_open_uploads');
    expect(uqtEnded())->toHaveCount(10);
});

it('counts the last thing that arrived: the opening, a page or the original', function (string $last, int $ago): void {
    uqtMost(1);
    $upload = match ($last) {
        'the opening' => uqtUpload($this->user, $this->person, $ago),
        'the first page' => uqtUpload($this->user, $this->person, 300, [$ago]),
        'a later page' => uqtUpload($this->user, $this->person, 300, [200, $ago]),
        'the original' => uqtUpload($this->user, $this->person, 300, [200], ['from_pdf' => true]),
    };
    if ($last === 'the original') {
        $now = $this->clock->now();
        $this->clock->set($now->subMinutes($ago));
        PeopleFixtures::web($this->user);
        $this->post("/app/people/{$this->person->id}/vault/uploads/{$upload->id}/original", ['file' => UploadPictures::upload(UploadPdfs::report(1), 'a.pdf')], ['Accept' => 'application/json'])->assertOk();
        $this->clock->set($now);
    }

    uqtOpen($this->user, $this->person)->assertStatus($ago < 15 ? 409 : 201);

    expect($upload->refresh()->status)->toBe($ago < 15 ? ($last === 'the opening' ? 'received' : 'reduced') : 'abandoned')
        ->and(uqtEnded())->toHaveCount($ago < 15 ? 0 : 1);
})->with(['the opening', 'the first page', 'a later page', 'the original'])->with(['14 minutes ago' => [14], '15 minutes ago' => [15]]);

it('ends nothing while there is room', function (): void {
    $quiet = uqtUpload($this->user, $this->person, 600);
    uqtUpload($this->user, $this->person, 500);

    uqtOpen($this->user, $this->person)->assertCreated();

    expect($quiet->refresh()->status)->toBe('received')->and(uqtEnded())->toBe([]);
});

it('never ends an upload of somebody else, nor one in another vault', function (): void {
    uqtMost(1);
    $caregiver = ActingFor::asCaregiver($this->person, ['vault_all']);
    $child = PeopleFixtures::dependant(PeopleFixtures::group($this->person));
    $theirs = uqtUpload($caregiver, $this->person, 600);
    $elsewhere = uqtUpload($this->user, $child, 600);
    $busy = uqtUpload($this->user, $this->person, 5);

    uqtOpen($this->user, $this->person)->assertStatus(409)->assertJsonPath('code', 'too_many_open_uploads');

    expect([$theirs->refresh()->status, $elsewhere->refresh()->status, $busy->refresh()->status])->toBe(['received', 'received', 'received'])
        ->and(uqtEnded())->toBe([]);
});

it('ends nothing for an upload that is refused all the same, because the vault is full', function (): void {
    uqtMost(1);
    $quiet = uqtUpload($this->user, $this->person, 60);
    VaultPapers::row($this->person->id, values: ['size_bytes' => 2 * 1024 ** 3]);

    uqtOpen($this->user, $this->person)->assertStatus(409)->assertJsonPath('code', 'vault_full');

    expect($quiet->refresh()->status)->toBe('received')->and(uqtEnded())->toBe([]);
});

it('takes no page any more for the one that made room, and keeps no file of it', function (): void {
    uqtMost(1);
    $quiet = uqtUpload($this->user, $this->person, 60);
    uqtOpen($this->user, $this->person)->assertCreated();
    PeopleFixtures::web($this->user);

    $this->post("/app/people/{$this->person->id}/vault/uploads/{$quiet->id}/pages", ['page_no' => 1, 'file' => UploadPictures::upload(CmsFixtures::jpeg())], ['Accept' => 'application/json'])
        ->assertStatus(409)->assertJsonPath('code', 'upload_closed');

    expect(StoredFile::query()->count())->toBe(0);
});
