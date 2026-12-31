<?php

declare(strict_types=1);

use App\Core\Files\Models\StoredFile;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Models\User;
use App\Modules\Accounts\Models\LegalHold;
use App\Modules\Accounts\Models\Person;
use App\Modules\Vault\Jobs\ExpireUploadSessionsJob;
use App\Modules\Vault\Models\TimelineEntry;
use App\Modules\Vault\Models\UploadSession;
use App\Modules\Vault\Models\VaultItem;
use App\Modules\Vault\Models\VaultItemPage;
use App\Modules\Vault\Support\OneUploadAtATime;
use App\Modules\Vault\Support\UploadProblem;
use App\Modules\Vault\Support\UploadRefused;
use App\Modules\Vault\Support\VaultProblem;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\ActingFor;
use Tests\Support\CmsFixtures;
use Tests\Support\ContentFixtures;
use Tests\Support\DeletionFixtures;
use Tests\Support\ErasureFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\UploadPdfs;
use Tests\Support\UploadPictures;
use Tests\Support\VaultFixtures;
use Tests\Support\VaultPagesContract;
use Tests\Support\VaultPapers;

/*
 * plan-WP-18 decisions 9, 11, 16 and 17: an upload is opened, takes its pages, becomes one paper or is given up. The pages
 * themselves (redraw, size, refusals) are tested with the upload core.
 */

beforeEach(function (): void {
    $this->clock = VaultFixtures::boot();
    [$this->user, $this->person] = PeopleFixtures::patient();
    $this->vault = "/app/people/{$this->person->id}/vault";
});

afterEach(function (): void {
    ContentFixtures::removeObjects();
});

/** A JSON call of the add page by a signed-in person, as a new request. @param array<string, mixed> $data */
function uflJson(User $user, string $method, string $url, array $data = []): TestResponse
{
    PeopleFixtures::web($user);
    app()->forgetScopedInstances();

    return test()->json($method, $url, $data);
}

/** The form that turns the upload into a paper, sent by the add page. @param array<string, mixed> $data */
function uflSave(User $user, Person $person, UploadSession|string $upload, array $data = []): TestResponse
{
    PeopleFixtures::web($user);

    return PeopleFixtures::form('post', "/app/people/{$person->id}/vault/items", $data + [
        'upload_id' => is_string($upload) ? $upload : $upload->id, 'kind' => 'report', 'title' => 'Blood test of March', 'occurred_on' => '2027-01-10',
    ], "/app/people/{$person->id}/vault/add");
}

/** @return list<array<string, mixed>> the audit rows of an action, their `after` decoded */
function uflAudits(string $action): array
{
    return DB::table('audit_logs')->where('action', $action)->orderBy('occurred_at')->orderBy('id')->get()
        ->map(fn (object $row): array => ['subject' => $row->subject_id, 'for' => $row->acting_for_person_id, 'after' => json_decode((string) $row->after, true)])->all();
}

describe('opening', function (): void {
    it('opens an upload for a day, with the page size of that moment', function (): void {
        app(SettingsService::class)->asSystem()->set('uploads.target_kb', 2048, SettingScope::global(), 'Test');

        $opened = uflJson($this->user, 'POST', "{$this->vault}/uploads", ['page_count' => 3, 'from_pdf' => false, 'original_bytes' => 4_000_000])->assertCreated();
        $upload = UploadSession::query()->sole();
        app()->instance('request', Request::create('/')); // as the console sees it: a setting is never changed as the system inside a request
        app(SettingsService::class)->asSystem()->set('uploads.target_kb', 1024, SettingScope::global(), 'Test');

        expect(VaultPagesContract::typeMismatches('UploadOpened', $opened->json()))->toBe([])
            ->and($opened->json('uploadId'))->toBe($upload->id)
            ->and($opened->json('originalUrl'))->toBeNull()
            ->and($upload->only(['person_id', 'user_id', 'status', 'page_count', 'from_pdf', 'original_size_bytes', 'vault_item_id']))->toBe([
                'person_id' => $this->person->id, 'user_id' => $this->user->id, 'status' => 'received', 'page_count' => 3, 'from_pdf' => false,
                'original_size_bytes' => 4_000_000, 'vault_item_id' => null,
            ])
            ->and($upload->refresh()->target_bytes)->toBe(2048 * 1024)
            ->and($upload->expires_at->equalTo($this->clock->now()->addDay()))->toBeTrue()
            ->and((string) $opened->headers->get('Cache-Control'))->toContain('no-store')
            ->and(array_column(uflAudits('vault.upload.opened'), 'subject'))->toBe([$upload->id]);
    });

    it('gives the address of the original PDF only for an upload from a PDF', function (): void {
        $opened = uflJson($this->user, 'POST', "{$this->vault}/uploads", ['page_count' => 1, 'from_pdf' => true, 'original_bytes' => 1000])->assertCreated();

        expect($opened->json('originalUrl'))->toEndWith("/uploads/{$opened->json('uploadId')}/original")
            ->and($opened->json('pagesUrl'))->toEndWith("/uploads/{$opened->json('uploadId')}/pages")
            ->and($opened->json('abandonUrl'))->toEndWith("/uploads/{$opened->json('uploadId')}");
    });

    it('answers the app with its own schema', function (): void {
        $opened = PeopleFixtures::api('POST', "/api/v1/profiles/{$this->person->id}/uploads", ['page_count' => 1, 'from_pdf' => false, 'original_bytes' => 1000], PeopleFixtures::app($this->user));

        $opened->assertCreated()->assertExactJson(['id' => UploadSession::query()->sole()->id, 'target_bytes' => UploadSession::query()->sole()->target_bytes]);
    });

    it('refuses numbers outside the limits', function (array $wrong, string $field): void {
        app(SettingsService::class)->asSystem()->set('vault.item_max_pages', 5, SettingScope::global(), 'Test');

        uflJson($this->user, 'POST', "{$this->vault}/uploads", $wrong + ['page_count' => 1, 'from_pdf' => false, 'original_bytes' => 1000])
            ->assertStatus(422)->assertJsonPath('code', 'validation_failed')->assertJsonStructure(['errors' => [$field]]);

        expect(UploadSession::query()->count())->toBe(0);
    })->with([
        'no page' => [['page_count' => 0], 'page_count'],
        'more pages than a paper may have' => [['page_count' => 6], 'page_count'],
        'half a page' => [['page_count' => '1.5'], 'page_count'],
        'an empty file' => [['original_bytes' => 0], 'original_bytes'],
        'a file over the limit' => [['original_bytes' => 2_000_000_000], 'original_bytes'],
        'no word about the PDF' => [['from_pdf' => null], 'from_pdf'],
    ]);

    it('is for those who may upload; anybody else finds nothing', function (string $kind, int $status): void {
        [$visitor, $person] = VaultFixtures::visitor($kind);

        uflJson($visitor, 'POST', "/app/people/{$person->id}/vault/uploads", ['page_count' => 1, 'from_pdf' => false, 'original_bytes' => 1000])->assertStatus($status);

        expect(UploadSession::query()->count())->toBe($status === 201 ? 1 : 0)
            ->and(array_column(uflAudits('vault.upload.opened'), 'for'))->toBe($status !== 201 ? [] : [$kind === 'own' ? null : $person->id]);
    })->with([
        ['own', 201], ['family manager', 201], ['caregiver with vault_all', 201],
        ['adult with a family share', 404], ['adult without a share', 404], ['caregiver with other scopes', 404], ['stranger', 404],
    ]);
});

describe('saving', function (): void {
    it('turns the upload into one paper, with its line on the timeline', function (): void {
        $upload = VaultPapers::upload($this->user, $this->person, [1, 2], ['from_pdf' => true, 'original_file_id' => VaultPapers::row($this->person->id)]);

        $answer = uflSave($this->user, $this->person, $upload, ['title' => "\u{00A0} Blood test of March "]);

        $item = VaultItem::query()->sole();
        $answer->assertStatus(303)->assertRedirect("{$this->vault}/items/{$item->id}");
        $entry = TimelineEntry::query()->sole();
        expect($item->only(['person_id', 'kind', 'title', 'source', 'status', 'uploaded_by', 'file_id', 'original_file_id']))->toBe([
            'person_id' => $this->person->id, 'kind' => 'report', 'title' => 'Blood test of March', 'source' => 'upload', 'status' => 'active',
            'uploaded_by' => $this->user->id, 'file_id' => $upload->pages[0]->file_id, 'original_file_id' => $upload->original_file_id,
        ])
            ->and($item->occurred_on->format('Y-m-d'))->toBe('2027-01-10')
            ->and($item->pages()->pluck('page_no')->all())->toBe([1, 2])
            ->and($upload->refresh()->only(['status', 'vault_item_id']))->toBe(['status' => 'confirmed', 'vault_item_id' => $item->id])
            ->and($entry->only(['person_id', 'kind', 'ref_type', 'ref_id', 'title']))->toBe([
                'person_id' => $this->person->id, 'kind' => 'report', 'ref_type' => 'vault_item', 'ref_id' => $item->id, 'title' => 'Blood test of March',
            ])
            // 00:00 in Dhaka.
            ->and($entry->occurred_at->format('Y-m-d H:i'))->toBe('2027-01-09 18:00')
            ->and(array_column(uflAudits('vault.item.created'), 'subject'))->toBe([$item->id])
            ->and(json_encode(uflAudits('vault.item.created')))->not->toContain('Blood');
    });

    it('refuses a report with a missing page and names the page', function (): void {
        $upload = VaultPapers::upload($this->user, $this->person, [1, 2, 4], ['page_count' => 5]);

        $refused = uflSave($this->user, $this->person, $upload)->assertStatus(303)->assertRedirect("{$this->vault}/add");

        expect(PeopleFixtures::errors($refused)['form'])->toContain('3, 5')
            ->and(VaultItem::query()->count())->toBe(0)
            ->and($upload->refresh()->status)->toBe('reduced');

        $api = PeopleFixtures::api('POST', "/api/v1/profiles/{$this->person->id}/vault-items", ['upload_id' => $upload->id, 'kind' => 'report', 'title' => 'Blood', 'occurred_on' => '2027-01-10'],
            PeopleFixtures::app($this->user) + ['Idempotency-Key' => (string) Str::uuid()]);
        $api->assertStatus(409)->assertJsonPath('code', 'upload_incomplete')->assertJsonPath('pages', '3, 5');
    });

    it('answers a second save of the same upload with the same paper', function (): void {
        $upload = VaultPapers::upload($this->user, $this->person);
        uflSave($this->user, $this->person, $upload)->assertStatus(303);
        $item = VaultItem::query()->sole();

        uflSave($this->user, $this->person, $upload, ['title' => 'Another title'])->assertStatus(303)->assertRedirect("{$this->vault}/items/{$item->id}");

        expect(VaultItem::query()->pluck('title')->all())->toBe(['Blood test of March'])
            ->and(TimelineEntry::query()->count())->toBe(1);
    });

    it('asks the right to the paper again on a second save: hidden from the caller or deleted since is not there', function (string $since, bool $app): void {
        $caregiver = ActingFor::asCaregiver($this->person, ['vault_all']);
        $upload = VaultPapers::upload($caregiver, $this->person);
        $save = fn (): TestResponse => $app
            ? PeopleFixtures::api('POST', "/api/v1/profiles/{$this->person->id}/vault-items", ['upload_id' => $upload->id, 'kind' => 'report', 'title' => 'Blood', 'occurred_on' => '2027-01-10'],
                PeopleFixtures::app($caregiver) + ['Idempotency-Key' => (string) Str::uuid()])
            : uflSave($caregiver, $this->person, $upload);
        expect($save()->status())->toBe($app ? 201 : 303);
        $item = VaultItem::query()->sole();
        DB::table('vault_items')->where('id', $item->id)->update(['title' => 'HIV test']);
        match ($since) {
            'hidden' => VaultFixtures::hide($item),
            'deleted' => DB::table('vault_items')->where('id', $item->id)->update(['status' => 'deleted', 'deleted_at' => $this->clock->now()]),
        };

        $again = $save();

        expect($again->status())->toBe(404)
            ->and($again->getContent())->not->toContain('HIV');
    })->with(['hidden', 'deleted'])->with(['website' => [false], 'app' => [true]]);

    it('knows an upload only for the login that opened it and the person it is for', function (): void {
        [$other, $otherPerson] = PeopleFixtures::patient('Kamal Hossain');
        $caregiver = ActingFor::asCaregiver($this->person, ['vault_all']);
        $theirs = VaultPapers::upload($caregiver, $this->person);
        $mine = VaultPapers::upload($this->user, $this->person);

        uflSave($this->user, $this->person, $theirs)->assertNotFound();
        uflSave($other, $otherPerson, $mine)->assertNotFound();
        uflSave($this->user, $this->person, (string) Str::uuid7())->assertNotFound();

        expect(VaultItem::query()->count())->toBe(0);
    });

    it('takes nothing from an upload that has ended', function (array $values): void {
        $upload = VaultPapers::upload($this->user, $this->person, [1], $values);

        PeopleFixtures::api('POST', '/api/v1/me/vault-items', ['upload_id' => $upload->id, 'kind' => 'report', 'title' => 'Blood', 'occurred_on' => '2027-01-10'],
            PeopleFixtures::app($this->user) + ['Idempotency-Key' => (string) Str::uuid()])->assertStatus(409)->assertJsonPath('code', 'upload_closed');

        expect(VaultItem::query()->count())->toBe(0);
    })->with([
        'its day is over' => [['expires_at' => '2027-01-15 06:00:00+00']],
        'given up' => [['status' => 'abandoned']],
        'refused' => [['status' => 'refused', 'refuse_reason' => 'wrong_type']],
        'expired' => [['status' => 'expired']],
    ]);

    it('refuses fields that are not what they should be, and leaves nothing of them in the session', function (array $wrong, string $field): void {
        $upload = VaultPapers::upload($this->user, $this->person);

        uflSave($this->user, $this->person, $upload, $wrong)->assertStatus(302)->assertSessionHasErrors($field);

        expect(VaultItem::query()->count())->toBe(0)
            ->and(array_intersect(['title', 'kind', 'occurred_on'], array_keys((array) session('_old_input'))))->toBe([]);
    })->with([
        'no title' => [['title' => " \u{00A0}\u{3000} "], 'title'],
        'a long title' => [['title' => str_repeat('ক', 121)], 'title'],
        'a line break in the title' => [['title' => "Blood\ntest"], 'title'],
        'a hidden sign in the title' => [['title' => "Blood\u{202E}test"], 'title'],
        'a title that is a list' => [['title' => ['Blood']], 'title'],
        'a kind only a doctor writes' => [['kind' => 'consult_note'], 'kind'],
        'an unknown kind' => [['kind' => 'letter'], 'kind'],
        'a day that does not exist' => [['occurred_on' => '2026-02-30'], 'occurred_on'],
        'a day of another form' => [['occurred_on' => '10/01/2027'], 'occurred_on'],
        'tomorrow in Dhaka' => [['occurred_on' => '2027-01-16'], 'occurred_on'],
        'before 1900' => [['occurred_on' => '1899-12-31'], 'occurred_on'],
    ]);

    it('counts today in Dhaka, and takes the longest title and the first day', function (): void {
        // 02:00 of the 16th in Dhaka.
        $this->clock->set('2027-01-15 20:00:00');
        uflSave($this->user, $this->person, VaultPapers::upload($this->user, $this->person), ['occurred_on' => '2027-01-16', 'title' => str_repeat('ক', 120)])->assertSessionHasNoErrors();
        uflSave($this->user, $this->person, VaultPapers::upload($this->user, $this->person), ['occurred_on' => '1900-01-01'])->assertSessionHasNoErrors();

        expect(VaultItem::query()->count())->toBe(2);
    });
});

describe('giving up', function (): void {
    it('deletes the files and says nothing more', function (): void {
        $upload = VaultPapers::upload($this->user, $this->person, [1, 2], ['from_pdf' => true, 'original_file_id' => VaultPapers::file($this->person->id, 'the pdf', 'application/pdf')->id], withBytes: true);
        $files = StoredFile::query()->get();

        uflJson($this->user, 'DELETE', "{$this->vault}/uploads/{$upload->id}")->assertNoContent();
        uflJson($this->user, 'DELETE', "{$this->vault}/uploads/{$upload->id}")->assertNoContent();

        expect($upload->refresh()->status)->toBe('abandoned')
            ->and(VaultItemPage::query()->count())->toBe(0)
            ->and($files)->toHaveCount(3)
            ->and(StoredFile::query()->whereNull('deleted_at')->count())->toBe(0)
            ->and($files->filter(fn (StoredFile $file): bool => VaultPapers::hasObject($file))->count())->toBe(0)
            ->and(array_column(uflAudits('vault.upload.abandoned'), 'subject'))->toBe([$upload->id]);
    });

    it('keeps the files while a hold stands; the hourly job deletes them later', function (): void {
        $upload = VaultPapers::upload($this->user, $this->person);
        $hold = LegalHold::factory()->create(['person_id' => $this->person->id]);

        uflJson($this->user, 'DELETE', "{$this->vault}/uploads/{$upload->id}")->assertNoContent();
        app()->call([new ExpireUploadSessionsJob, 'handle']);
        expect([$upload->refresh()->status, VaultItemPage::query()->count(), StoredFile::query()->whereNull('deleted_at')->count()])->toBe(['abandoned', 1, 1]);

        $hold->forceFill(['released_by' => $hold->placed_by, 'released_at' => $this->clock->now(), 'release_reason' => 'The court order was lifted'])->save();
        app()->call([new ExpireUploadSessionsJob, 'handle']);
        expect([VaultItemPage::query()->count(), StoredFile::query()->whereNull('deleted_at')->count()])->toBe([0, 0]);
    });

    // The page gives up an upload whose save was answered but never heard: the paper is there, and nothing of it may go.
    it('never touches a paper that is there already', function (): void {
        $pdf = VaultPapers::file($this->person->id, 'the pdf', 'application/pdf');
        $upload = VaultPapers::upload($this->user, $this->person, [1, 2], ['from_pdf' => true, 'original_file_id' => $pdf->id], withBytes: true);
        uflSave($this->user, $this->person, $upload)->assertSessionHasNoErrors();
        $paper = fn (): array => [VaultItem::query()->sole()->getAttributes(), VaultItemPage::query()->orderBy('page_no')->get()->map->getAttributes()->all(), $upload->refresh()->getAttributes()];
        $before = $paper();

        uflJson($this->user, 'DELETE', "{$this->vault}/uploads/{$upload->id}")->assertStatus(409)->assertJsonPath('code', 'upload_closed');
        PeopleFixtures::api('DELETE', "/api/v1/profiles/{$this->person->id}/uploads/{$upload->id}", [], PeopleFixtures::app($this->user))
            ->assertStatus(409)->assertJsonPath('code', 'upload_closed');
        app()->call([new ExpireUploadSessionsJob, 'handle']);

        $files = StoredFile::query()->whereNull('deleted_at')->get();
        expect($paper())->toEqual($before)
            ->and($before[1])->toHaveCount(2)
            ->and($files)->toHaveCount(3)
            ->and($files->every(fn (StoredFile $file): bool => VaultPapers::hasObject($file)))->toBeTrue()
            ->and(uflAudits('vault.upload.abandoned'))->toBe([]);
    });

    it('finds only the uploads of this login for this person', function (): void {
        $caregiver = ActingFor::asCaregiver($this->person, ['vault_all']);
        $theirs = VaultPapers::upload($caregiver, $this->person);

        uflJson($this->user, 'DELETE', "{$this->vault}/uploads/{$theirs->id}")->assertNotFound();
        PeopleFixtures::api('DELETE', "/api/v1/profiles/{$this->person->id}/uploads/{$theirs->id}", [], PeopleFixtures::app($this->user))->assertNotFound();

        expect($theirs->refresh()->status)->toBe('reduced');
    });
});

describe('the hourly job', function (): void {
    beforeEach(function (): void {
        $this->run = fn () => app()->call([new ExpireUploadSessionsJob, 'handle']);
    });

    it('ends an upload whose day is over and deletes its files, and leaves the others', function (): void {
        $over = VaultPapers::upload($this->user, $this->person, [1, 2]);
        $empty = VaultPapers::upload($this->user, $this->person, []);
        $this->clock->advance('23 hours');
        $open = VaultPapers::upload($this->user, $this->person);
        $saved = VaultPapers::upload($this->user, $this->person);
        uflSave($this->user, $this->person, $saved)->assertSessionHasNoErrors();
        $this->clock->advance('1 hour');

        ($this->run)();
        ($this->run)();

        expect([$over->refresh()->status, $empty->refresh()->status, $open->refresh()->status, $saved->refresh()->status])->toBe(['expired', 'expired', 'reduced', 'confirmed'])
            ->and($over->pages()->count())->toBe(0)
            ->and($open->pages()->count())->toBe(1)
            ->and(VaultItem::query()->sole()->pages()->count())->toBe(1)
            ->and(StoredFile::query()->whereNull('deleted_at')->count())->toBe(2);
    });

    it('empties a refused upload', function (): void {
        $upload = VaultPapers::upload($this->user, $this->person, [1], ['status' => 'refused', 'refuse_reason' => 'wrong_type']);

        ($this->run)();

        expect([$upload->refresh()->status, $upload->pages()->count(), StoredFile::query()->whereNull('deleted_at')->count()])->toBe(['refused', 0, 0]);
    });

    it('ends the upload of a switched-off account and leaves its files', function (): void {
        $upload = VaultPapers::upload($this->user, $this->person);
        DeletionFixtures::off($this->person);
        $this->clock->advance('25 hours');

        ($this->run)();

        expect([$upload->refresh()->status, $upload->pages()->count(), StoredFile::query()->whereNull('deleted_at')->count()])->toBe(['expired', 1, 1]);
    });

    it('deletes about 300 files a run, and people who must wait never fill it', function (): void {
        [$heldUser, $held] = PeopleFixtures::patient('Kamal Hossain');
        LegalHold::factory()->create(['person_id' => $held->id]);
        for ($i = 0; $i < 7; $i++) {
            VaultPapers::upload($heldUser, $held, range(1, 50), ['status' => 'abandoned']);
        }
        $free = [];
        for ($i = 0; $i < 7; $i++) {
            $free[] = VaultPapers::upload($this->user, $this->person, range(1, 50), ['status' => 'abandoned']);
        }

        ($this->run)();
        $left = VaultItemPage::query()->whereIn('upload_session_id', array_map(fn (UploadSession $upload): string => $upload->id, $free))->count();
        expect($left)->toBe(50)
            ->and(VaultItemPage::query()->count())->toBe(400);

        ($this->run)();
        expect(VaultItemPage::query()->count())->toBe(350);
    });

    it('passes over an upload it cannot empty', function (): void {
        $broken = VaultPapers::upload($this->user, $this->person, [1], ['status' => 'abandoned']);
        $whole = VaultPapers::upload($this->user, $this->person, [1], ['status' => 'abandoned']);
        ErasureFixtures::storageRefuses($broken->pages[0]->file_id);

        ($this->run)();

        expect([$broken->pages()->count(), $whole->pages()->count()])->toBe([1, 0]);
    });
});

describe('sending the pages', function (): void {
    beforeEach(function (): void {
        // A page as the browser posts it, on the website or in the app.
        $this->send = function (User $user, UploadSession $upload, array $data, bool $app = false, string $to = 'pages'): TestResponse {
            if ($app) {
                return PeopleFixtures::api('POST', "/api/v1/profiles/{$upload->person_id}/uploads/{$upload->id}/{$to}", $data, PeopleFixtures::app($user));
            }
            PeopleFixtures::web($user);
            app()->forgetScopedInstances();

            return $this->post("/app/people/{$upload->person_id}/vault/uploads/{$upload->id}/{$to}", $data, ['Accept' => 'application/json']);
        };
        $this->picture = fn (): UploadedFile => UploadPictures::upload(CmsFixtures::jpeg(), 'rahim-hiv-report.jpg');
    });

    it('takes them one by one, twice is no harm, and then the paper is there', function (bool $app): void {
        $upload = VaultPapers::upload($this->user, $this->person, [], ['page_count' => 2]);

        foreach ([1, 1, 2] as $page) {
            $kept = ($this->send)($this->user, $upload, ['page_no' => $page, 'file' => ($this->picture)()], $app)->assertOk();
            expect($kept->json())->toBe(['page' => $page])->and((string) $kept->headers->get('Cache-Control'))->toContain('no-store');
        }
        uflSave($this->user, $this->person, $upload)->assertStatus(303)->assertSessionHasNoErrors();

        expect(VaultItem::query()->sole()->pages()->count())->toBe(2)
            ->and(StoredFile::query()->whereNull('deleted_at')->count())->toBe(2)
            ->and(DB::table('audit_logs')->selectRaw('audit_logs::text AS line')->pluck('line')->implode("\n"))->not->toContain('rahim');
    })->with(['website' => [false], 'app' => [true]]);

    it('keeps the original PDF beside them', function (bool $app): void {
        $upload = VaultPapers::upload($this->user, $this->person, [1], ['from_pdf' => true]);

        $kept = ($this->send)($this->user, $upload, ['file' => UploadPictures::upload(UploadPdfs::report(1), 'rahim.pdf')], $app, 'original')->assertOk();

        expect($kept->json())->toBe(['kept' => true])
            ->and((string) $kept->headers->get('Cache-Control'))->toContain('no-store')
            ->and($upload->refresh()->original_file_id)->not->toBeNull();
    })->with(['website' => [false], 'app' => [true]]);

    it('says why a page is not taken, and the code is the one the page knows', function (Closure $file, int $status, string $code): void {
        $upload = VaultPapers::upload($this->user, $this->person, [], ['page_count' => 2, 'target_bytes' => 1024 * 1024]);

        $refused = ($this->send)($this->user, $upload, ['page_no' => 1, 'file' => UploadPictures::upload($file())]);

        $refused->assertStatus($status)->assertJsonPath('code', $code)->assertJsonStructure(['errors' => ['file']]);
        expect(StoredFile::query()->count())->toBe(0);
    })->with([
        'too large' => [fn (): string => UploadPictures::heavyJpeg(2 * 1048576), 422, 'page_too_large'],
        'too wide' => [fn (): string => UploadPictures::plainJpeg(2001, 1000), 422, 'page_too_wide'],
        'a text' => [fn (): string => 'Dear doctor', 422, 'wrong_type'],
    ]);

    it('says why the original PDF was not kept, with the limit', function (): void {
        app(SettingsService::class)->asSystem()->set('vault.pdf_original_max_mb', 1, SettingScope::global(), 'Test');
        $upload = VaultPapers::upload($this->user, $this->person, [1], ['from_pdf' => true]);

        ($this->send)($this->user, $upload, ['file' => UploadPictures::upload(str_pad(UploadPdfs::report(1), 1048577), 'a.pdf')], to: 'original')
            ->assertStatus(422)->assertJsonPath('code', 'pdf_not_kept')->assertJsonPath('reason', 'size')->assertJsonPath('mb', 1);

        ($this->send)($this->user, VaultPapers::upload($this->user, $this->person), ['file' => UploadPictures::upload(UploadPdfs::report(1), 'a.pdf')], to: 'original')
            ->assertStatus(409)->assertJsonPath('code', 'not_from_pdf');
    });

    it('takes one file of a login at a time and says when to come back', function (): void {
        $upload = VaultPapers::upload($this->user, $this->person, [], ['page_count' => 1]);

        $second = app(OneUploadAtATime::class)->run($this->user->id, fn (): TestResponse => ($this->send)($this->user, $upload, ['page_no' => 1, 'file' => ($this->picture)()]));

        $second->assertStatus(429)->assertJsonPath('code', 'one_upload_at_a_time');
        expect((int) $second->headers->get('Retry-After'))->toBeGreaterThan(0);
    });

    it('knows only the announced pages', function (mixed $page): void {
        $upload = VaultPapers::upload($this->user, $this->person, [], ['page_count' => 2]);

        ($this->send)($this->user, $upload, ['page_no' => $page, 'file' => ($this->picture)()])->assertStatus(422)->assertJsonPath('code', 'validation_failed')->assertJsonStructure(['errors' => ['page_no']]);
    })->with([0, 3, 'one']);

    it('takes nothing for an upload that has ended, or that somebody else opened', function (): void {
        $caregiver = ActingFor::asCaregiver($this->person, ['vault_all']);
        $theirs = VaultPapers::upload($caregiver, $this->person, [], ['from_pdf' => true]);
        $over = VaultPapers::upload($this->user, $this->person, [], ['expires_at' => $this->clock->now()]);

        ($this->send)($this->user, $over, ['page_no' => 1, 'file' => ($this->picture)()])->assertStatus(409)->assertJsonPath('code', 'upload_closed');
        ($this->send)($this->user, $theirs, ['page_no' => 1, 'file' => ($this->picture)()])->assertNotFound();
        ($this->send)($this->user, $theirs, ['file' => UploadPictures::upload(UploadPdfs::report(1), 'a.pdf')], to: 'original')->assertNotFound();

        expect(StoredFile::query()->count())->toBe(0);
    });
});

it('hands on every refusal of the upload core as it is, with the seconds to wait', function (string $reason, int $status): void {
    try {
        UploadProblem::answer(fn () => throw UploadRefused::because($reason, retryAfter: 5));
    } catch (VaultProblem $problem) {
        expect([$problem->problem, $problem->status, $problem->field, $problem->retryAfter])->toBe([$reason, $status, 'file', 5])
            ->and($problem->words())->not->toStartWith('vault_errors.');
        $answer = $problem->render(Request::create('/', server: ['HTTP_ACCEPT' => 'application/json']));

        expect([$answer->getStatusCode(), $answer->headers->get('Retry-After')])->toBe([$status, '5']);

        return;
    }
    $this->fail('it was not refused');
})->with(fn (): array => array_map(fn (string $reason, array $answer): array => [$reason, $answer[0]], array_keys(UploadRefused::REASONS), UploadRefused::REASONS));
