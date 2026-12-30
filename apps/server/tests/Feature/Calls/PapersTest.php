<?php

declare(strict_types=1);

use App\Core\Files\FileStore;
use App\Core\Files\Models\StoredFile;
use App\Models\User;
use App\Modules\Booking\Actions\Booking\GiveBookingConsent;
use App\Modules\Calls\Events\ConsultFileShared;
use App\Modules\Calls\Models\CallInvite;
use App\Modules\Calls\Models\CallMessage;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Vault\Jobs\PurgeDeletedVaultFilesJob;
use App\Modules\Vault\Models\UploadSession;
use App\Modules\Vault\Models\VaultItem;
use App\Modules\Vault\Models\VaultItemPage;
use App\Modules\Vault\Support\FilesPointedAt;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Tests\Support\BookingFixtures;
use Tests\Support\CallPagesContract;
use Tests\Support\CallScene;
use Tests\Support\ContentFixtures;
use Tests\Support\DeletionFixtures;
use Tests\Support\ErasureFixtures;
use Tests\Support\MessageFixtures;
use Tests\Support\OfficeFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\RosterFixtures;
use Tests\Support\UploadPictures;
use Tests\Support\VaultFixtures;

uses(RefreshDatabase::class);

/*
 * plan-WP-16 decision 19: a paper sent beside a call goes through the file store into the record of the patient, marked with the consult.
 * What the patient hid stays hidden, and each opening stands in the access log.
 */

beforeEach(function (): void {
    $this->scene = CallScene::booked();
    $this->side = "/app/people/{$this->scene->person->id}/consults/{$this->scene->consultId}/call/papers";
    $this->desk = "/console/consults/{$this->scene->consultId}/call/papers";
});

afterEach(fn () => ContentFixtures::removeObjects());

function paper16_as(User $user, string $url): void
{
    app()->forgetScopedInstances();
    OfficeFixtures::signIn($user, str_contains($url, '/console/') ? Surface::Console : Surface::PatientWeb);
    test()->flushHeaders();
}

function paper16_list(User $user, string $url): TestResponse
{
    paper16_as($user, $url);

    return test()->getJson($url);
}

function paper16_send(User $user, string $url, ?string $bytes = null, string $name = 'rahim-hiv-report.jpg'): TestResponse
{
    paper16_as($user, $url);

    return test()->post($url, ['file' => UploadPictures::upload($bytes ?? UploadPictures::plainJpeg(900, 1200), $name)], ['Accept' => 'application/json']);
}

function paper16_guest(CallScene $scene): User
{
    $guest = PeopleFixtures::patient('Uncle Kamal')[0];
    CallInvite::factory()->create(['consult_id' => $scene->consultId, 'invited_user_id' => $guest->id, 'accepted_at' => now(), 'terms_version' => 1, 'invited_by' => $scene->patient->id]);

    return $guest;
}

/** How many files of the patient there are. The doctor of the scene has files of their own. */
function paper16_files(CallScene $scene): int
{
    return StoredFile::query()->where('owner_person_id', $scene->person->id)->whereNull('deleted_at')->count();
}

/** What stands instead of the title of a deleted paper, in Bangla: none of these logins chose a language. */
function paper16_gone(): string
{
    expect(trans('call.papers.removed', [], 'en'))->toBe('This paper is no longer shown')
        ->and(trans('call.papers.removed', [], 'bn'))->not->toBeIn(['call.papers.removed', 'This paper is no longer shown']);

    return trans('call.papers.removed', [], 'bn');
}

/** @return list<string> the papers this login sees */
function paper16_seen(User $user, string $url): array
{
    return array_column(paper16_list($user, $url)->assertOk()->json('papers'), 'id');
}

it('puts a paper of either side into the record of the patient, marked with the consult', function (): void {
    Event::fake([ConsultFileShared::class]);
    $mine = paper16_send($this->scene->patient, $this->side)->assertCreated()->assertHeader('Cache-Control', 'no-store, private');
    $theirs = paper16_send($this->scene->doctorLogin, $this->desk)->assertCreated();
    $seen = paper16_list($this->scene->doctorLogin, $this->desk)->assertOk();
    $items = VaultItem::query()->orderBy('created_at')->orderBy('id')->get();

    expect(CallPagesContract::mismatches('CallPaper', $mine->json()))->toBe([])->and(CallPagesContract::mismatches('CallPapers', $seen->json()))->toBe([])
        ->and(array_map(fn (array $one): array => [$one['id'], $one['name'], $one['kind']], $seen->json('papers')))
        ->toBe([[$theirs->json('id'), 'Dr. Farhana Haque', 'image'], [$mine->json('id'), 'Rahima Begum', 'image']])
        ->and($seen->json('isOpen'))->toBeTrue()
        ->and($items->map(fn (VaultItem $one): array => [$one->person_id, $one->getAttribute('consult_id'), $one->source, $one->uploaded_by, $one->pages()->count()])->all())->toBe([
            [$this->scene->person->id, $this->scene->consultId, 'upload', $this->scene->patient->id, 1],
            [$this->scene->person->id, $this->scene->consultId, 'consult', $this->scene->doctorLogin->id, 1],
        ]);
    Event::assertDispatchedTimes(ConsultFileShared::class, 2);
    Event::assertDispatched(ConsultFileShared::class, fn (ConsultFileShared $event): bool => $event->broadcastWith() === ['paper' => $mine->json('id')]
        && $event->broadcastAs() === 'consult.file_shared' && $event->broadcastOn()->name === "private-consults.{$this->scene->consultId}");
});

it('keeps nothing of the name the file had, and never the bytes that were sent', function (): void {
    $sent = UploadPictures::withComment(UploadPictures::plainJpeg(900, 1200), 'taken at home of Rahima');
    paper16_send($this->scene->patient, $this->side, $sent)->assertCreated();
    $item = VaultItem::query()->sole();
    $stored = app(FileStore::class)->read(StoredFile::query()->findOrFail($item->file_id));

    expect($stored)->not->toContain('taken at home')->not->toBe($sent)
        ->and($item->title)->not->toContain('hiv')
        ->and((string) DB::table('audit_logs')->selectRaw("string_agg(row_to_json(audit_logs)::text, ' ') AS line")->value('line'))->toContain('call.paper_sent')->not->toContain('hiv')
        ->and(DB::table('audit_logs')->where('action', 'call.paper_sent')->count())->toBe(1)
        ->and(DB::table('timeline_entries')->where('ref_id', $item->id)->count())->toBe(1);
});

it('opens a paper for whoever is in the call, and writes each opening into the access log', function (): void {
    $guest = paper16_guest($this->scene);
    paper16_send($this->scene->patient, $this->side)->assertCreated();
    $item = VaultItem::query()->sole();
    $guestUrl = "/app/calls/{$this->scene->consultId}/call/papers";
    foreach ([[$this->scene->patient, $this->side], [$guest, $guestUrl], [$this->scene->doctorLogin, $this->desk]] as [$user, $url]) {
        $this->scene->clock->advance('1 second');
        $link = paper16_list($user, $url)->json('papers.0.url');
        paper16_as($user, $url);
        $this->get($link)->assertOk()->assertHeader('Content-Type', 'image/jpeg');
    }

    expect(DB::table('access_logs')->where('subject_id', $item->id)->orderBy('occurred_at')->orderBy('id')->get()->map(fn (object $row): array => [$row->user_id, $row->basis])->all())
        ->toBe([[$this->scene->patient->id, 'own'], [$guest->id, 'consult'], [$this->scene->doctorLogin->id, 'consult']]);
});

it('gives the picture to nobody else, also with the link', function (): void {
    paper16_send($this->scene->patient, $this->side)->assertCreated();
    $link = paper16_list($this->scene->patient, $this->side)->json('papers.0.url');
    $deskLink = paper16_list($this->scene->doctorLogin, $this->desk)->json('papers.0.url');
    paper16_as(PeopleFixtures::patient('Kamal Hossain')[0], $this->side);
    $this->get($link)->assertNotFound();
    $this->get(strtok($link, '?'))->assertForbidden();
    paper16_as($this->scene->another()->doctorLogin, $this->desk);
    $this->get($deskLink)->assertNotFound();

    expect(DB::table('access_logs')->where('subject_type', 'vault_items')->count())->toBe(0);
});

it('serves no other file of the person at this address', function (): void {
    $other = VaultFixtures::item($this->scene->person);
    VaultItemPage::factory()->create(['upload_session_id' => null, 'vault_item_id' => $other->id, 'page_no' => 1, 'file_id' => $other->file_id]);
    StoredFile::query()->whereKey($other->file_id)->update(['owner_person_id' => $this->scene->person->id]);
    $link = app(FileStore::class)->link(StoredFile::query()->findOrFail($other->file_id), 'app.calls.papers.file');
    paper16_as($this->scene->patient, $this->side);

    $this->get($link)->assertNotFound();
});

it('shows a hidden paper to the own side alone, and of a deleted one only that it was there', function (): void {
    $guest = paper16_guest($this->scene);
    $guestUrl = "/app/calls/{$this->scene->consultId}/call/papers";
    $id = paper16_send($this->scene->patient, $this->side)->json('id');
    $item = VaultItem::query()->sole();
    $link = paper16_list($this->scene->doctorLogin, $this->desk)->json('papers.0.url');
    VaultFixtures::hide($item, $guest);
    expect(paper16_seen($guest, $guestUrl))->toBe([])->and(paper16_seen($this->scene->doctorLogin, $this->desk))->toBe([$id]);
    VaultFixtures::hide($item);
    expect(paper16_seen($this->scene->doctorLogin, $this->desk))->toBe([])->and(paper16_seen($this->scene->patient, $this->side))->toBe([$id]);
    paper16_as($this->scene->doctorLogin, $this->desk);
    $this->get($link)->assertNotFound();
    paper16_as($this->scene->patient, $this->side);
    DB::table('vault_items')->where('id', $item->id)->update(['status' => 'deleted', 'deleted_at' => $this->scene->clock->now()]);
    DB::table('privacy_rules')->delete();

    expect(CallPagesContract::mismatches('CallPapers', paper16_list($this->scene->patient, $this->side)->json()))->toBe([]);
    foreach ([[$this->scene->patient, $this->side], [$guest, $guestUrl], [$this->scene->doctorLogin, $this->desk]] as [$user, $url]) {
        expect(array_map(fn (array $one): array => [$one['id'], $one['title'], $one['url']], paper16_list($user, $url)->json('papers')))->toBe([[$id, paper16_gone(), null]]);
    }
    paper16_as($this->scene->doctorLogin, $this->desk);
    $this->get($link)->assertNotFound();
});

it('shows a guest only the papers since their own yes, and none once the consult is closed', function (): void {
    $guestUrl = "/app/calls/{$this->scene->consultId}/call/papers";
    paper16_send($this->scene->patient, $this->side)->assertCreated();
    $old = StoredFile::query()->findOrFail(VaultItem::query()->sole()->file_id);
    $this->scene->clock->advance('1 minute');
    $guest = paper16_guest($this->scene);
    $this->scene->clock->advance('1 minute');
    $new = paper16_send($this->scene->patient, $this->side)->json('id');
    $link = paper16_list($guest, $guestUrl)->json('papers.0.url');
    expect(paper16_seen($guest, $guestUrl))->toBe([$new])->and(paper16_seen($this->scene->patient, $this->side))->toHaveCount(2);
    paper16_as($guest, $guestUrl);
    $this->get(app(FileStore::class)->link($old, 'app.calls.papers.file'))->assertNotFound();
    DB::table('consults')->where('id', $this->scene->consultId)->update(['status' => 'cancelled']);

    expect(paper16_seen($guest, $guestUrl))->toBe([]);
    paper16_as($guest, $guestUrl);
    $this->get($link)->assertNotFound();
});

it('shows a guest no paper 61 minutes after the end, also not at an address they opened before', function (): void {
    $guest = paper16_guest($this->scene);
    $guestUrl = "/app/calls/{$this->scene->consultId}/call/papers";
    $this->scene->talking(15);
    $id = paper16_send($this->scene->patient, $this->side)->assertCreated()->json('id');
    $end = $this->scene->clock->now();
    DB::table('consults')->where('id', $this->scene->consultId)->update(['status' => 'ended', 'ended_at' => $end, 'service_outcome' => 'enough']);
    $this->scene->clock->set($end->addMinutes(59));
    expect(paper16_seen($guest, $guestUrl))->toBe([$id]);
    $link = paper16_list($guest, $guestUrl)->json('papers.0.url');
    $this->get($link)->assertOk();
    $this->scene->clock->set($end->addMinutes(61));
    expect(paper16_seen($guest, $guestUrl))->toBe([]);
    $this->get($link)->assertNotFound();
    // Nor at a fresh one: the consult is asked, not the age of the address.
    $this->get(app(FileStore::class)->link(StoredFile::query()->findOrFail(VaultItem::query()->sole()->file_id), 'app.calls.papers.file'))->assertNotFound();

    expect(paper16_seen($this->scene->patient, $this->side))->toBe([$id]);
});

it('writes down that a doctor looked at the papers, once in 15 minutes, beside the line of each paper', function (): void {
    paper16_send($this->scene->patient, $this->side)->assertCreated();
    paper16_list($this->scene->doctorLogin, $this->desk)->assertOk();
    $link = paper16_list($this->scene->doctorLogin, $this->desk)->json('papers.0.url');
    $this->scene->clock->advance('1 second');
    $this->get($link)->assertOk();
    $item = VaultItem::query()->sole();

    expect(OfficeFixtures::reads($this->scene->doctorLogin))->toBe([
        [$this->scene->person->id, 'consult', 'DOC', $this->scene->consultId], [$this->scene->person->id, 'consult', 'DOC', $item->id],
    ]);
});

it('hides a paper of the doctor from a caregiver only when the person said so', function (): void {
    $carer = BookingFixtures::caregiver($this->scene->person, ['consults']);
    $id = paper16_send($this->scene->doctorLogin, $this->desk)->json('id');
    expect(paper16_seen($carer, $this->side))->toBe([$id]);
    VaultFixtures::hide(VaultItem::query()->sole(), $carer);

    expect(paper16_seen($carer, $this->side))->toBe([]);
});

it('takes papers from 30 minutes before until the consult is closed, and shows them after that', function (): void {
    $this->scene->clock->set('2027-01-15 06:29:00');
    paper16_send($this->scene->patient, $this->side)->assertStatus(409)->assertJsonPath('code', 'chat_closed');
    $this->scene->clock->set('2027-01-15 06:30:00');
    $id = paper16_send($this->scene->patient, $this->side)->assertCreated()->json('id');
    DB::table('consults')->where('id', $this->scene->consultId)->update(['status' => 'cancelled']);
    paper16_send($this->scene->patient, $this->side)->assertStatus(409)->assertJsonPath('code', 'chat_closed');
    $seen = paper16_list($this->scene->patient, $this->side);

    expect($seen->json('isOpen'))->toBeFalse()->and(array_column($seen->json('papers'), 'id'))->toBe([$id])->and(paper16_files($this->scene))->toBe(1);
});

it('shows the next doctor no paper before the patient agreed to them', function (): void {
    paper16_send($this->scene->patient, $this->side)->assertCreated();
    $next = RosterFixtures::doctor(['DUT'], 'Nasrin Jahan');
    $login = RosterFixtures::login($next);
    $this->scene->passTo($next);
    $seen = paper16_list($login, $this->desk)->assertOk();
    expect([$seen->json('papers'), $seen->json('isOpen')])->toBe([[], false]);
    paper16_send($login, $this->desk)->assertStatus(409);
    app()->forgetScopedInstances();
    app(GiveBookingConsent::class)->handle($this->scene->patient, $this->scene->person->id, $this->scene->bookingId, 1, 'en');

    expect(paper16_seen($login, $this->desk))->toHaveCount(1);
});

it('refuses what is no picture, with the words of the record, and keeps nothing', function (string $what, string $code): void {
    $bytes = match ($what) {
        'a PDF' => "%PDF-1.4\n1 0 obj\n<<>>\nendobj\n%%EOF",
        'a virus' => UploadPictures::eicar(),
        'too small' => UploadPictures::plainJpeg(100, 100),
        'half a picture' => substr(UploadPictures::plainJpeg(900, 1200), 0, 400),
    };
    paper16_send($this->scene->patient, $this->side, $bytes)->assertStatus(422)->assertJsonPath('code', $code)->assertJsonStructure(['errors' => ['file']]);

    expect(VaultItem::query()->count())->toBe(0)->and(DB::table('call_messages')->count())->toBe(0)->and(paper16_files($this->scene))->toBe(0);
})->with([['a PDF', 'wrong_type'], ['a virus', 'wrong_type'], ['too small', 'image_too_small'], ['half a picture', 'image_unreadable']]);

it('keeps neither paper nor file when the consult is over before the picture is ready', function (): void {
    StoredFile::created(fn () => DB::table('consults')->where('id', $this->scene->consultId)->update(['status' => 'cancelled']));
    paper16_send($this->scene->patient, $this->side)->assertStatus(409)->assertJsonPath('code', 'chat_closed');

    expect(VaultItem::query()->count())->toBe(0)->and(paper16_files($this->scene))->toBe(0);
});

it('lists the newest 50, the newest first', function (): void {
    $file = VaultFixtures::item($this->scene->person)->file_id;
    $ids = array_map(fn (int $second): string => CallMessage::factory()->create(['consult_id' => $this->scene->consultId, 'sender_user_id' => $this->scene->patient->id,
        'body_enc' => null, 'file_id' => $file, 'sent_at' => $this->scene->clock->now()->addSeconds($second)])->id, range(1, 52));

    expect(paper16_seen($this->scene->patient, $this->side))->toBe(array_slice(array_reverse($ids), 0, 50));
});

it('asks for a file', function (): void {
    paper16_as($this->scene->patient, $this->side);

    $this->postJson($this->side, ['file' => 'text'])->assertStatus(422)->assertJsonValidationErrors(['file']);
});

it('takes no paper into a record that is full', function (): void {
    MessageFixtures::setting('vault.max_stored_mb', 100);
    paper16_send($this->scene->patient, $this->side)->assertCreated();
    StoredFile::query()->update(['size_bytes' => 100 * 1024 * 1024]);

    paper16_send($this->scene->doctorLogin, $this->desk)->assertStatus(409)->assertJsonPath('code', 'vault_full');
    expect(VaultItem::query()->count())->toBe(1);
});

it('holds no file of the record by itself: when the record lets it go, the bytes go and the line stays', function (): void {
    paper16_send($this->scene->patient, $this->side)->assertCreated();
    $item = VaultItem::query()->sole();

    expect(app(FilesPointedAt::class)->among([$item->file_id], ['vault_items' => [$item->id], 'vault_item_pages' => $item->pages()->pluck('id')->all(), 'upload_sessions' => UploadSession::query()->pluck('id')->all()]))->toBe([]);
    // What belongs to a consult waits for the years of the record (plan-WP-18 decision 52). The day it may go, the hourly job takes it.
    DB::table('vault_items')->where('id', $item->id)->update(['status' => 'deleted', 'deleted_at' => $this->scene->clock->now()]);
    app()->call([new PurgeDeletedVaultFilesJob, 'handle']);
    expect(StoredFile::query()->findOrFail($item->file_id)->isDeleted())->toBeFalse();
    DB::table('vault_items')->where('id', $item->id)->update(['consult_id' => null]);
    app()->call([new PurgeDeletedVaultFilesJob, 'handle']);

    expect(StoredFile::query()->findOrFail($item->file_id)->isDeleted())->toBeTrue()
        ->and(array_map(fn (array $one): array => [$one['title'], $one['url']], paper16_list($this->scene->patient, $this->side)->json('papers')))->toBe([[paper16_gone(), null]]);
});

it('keeps the file of a paper with its consult at a deletion of the person, and opens it to nobody any more', function (): void {
    DeletionFixtures::everythingIsBuilt();
    paper16_send($this->scene->patient, $this->side)->assertCreated();
    $item = VaultItem::query()->sole();
    $this->scene->talking(15);
    $now = $this->scene->clock->now();
    DB::table('call_sessions')->where('consult_id', $this->scene->consultId)->update(['ended_at' => $now, 'closed_at' => $now, 'end_reason' => 'normal']);
    DB::table('consults')->where('id', $this->scene->consultId)->update(['status' => 'ended', 'ended_at' => $now, 'service_outcome' => 'enough']);
    DB::table('bookings')->where('id', $this->scene->bookingId)->update(['status' => 'in_call']);
    DB::table('bookings')->where('id', $this->scene->bookingId)->update(['status' => 'completed']);
    ErasureFixtures::run(ErasureFixtures::due($this->scene->clock, $this->scene->person));
    app()->call([new PurgeDeletedVaultFilesJob, 'handle']);

    // plan-WP-18 decision 52: what is tied to a consult is part of the health record and waits for its years. The test above lets it go.
    expect(StoredFile::query()->findOrFail($item->file_id)->isDeleted())->toBeFalse()
        ->and(paper16_list($this->scene->doctorLogin, $this->desk)->assertOk()->json('papers'))->toBe([]);
});

it('stops a picture that is open at the doctor once the account of the patient is switched off', function (): void {
    paper16_send($this->scene->patient, $this->side)->assertCreated();
    $link = paper16_list($this->scene->doctorLogin, $this->desk)->json('papers.0.url');
    $this->get($link)->assertOk();
    DeletionFixtures::off($this->scene->person);

    $this->get($link)->assertNotFound();
    expect(paper16_list($this->scene->doctorLogin, $this->desk)->assertOk()->json('papers'))->toBe([]);
});

it('writes no more papers than the limit of uploads', function (): void {
    foreach (['app.people.consults.call.papers.store', 'app.calls.papers.store', 'console.consults.call.papers.store'] as $name) {
        expect(Route::getRoutes()->getByName($name)?->gatherMiddleware())->toContain('throttle:upload')->toContain('can:calls.chat.use');
    }
});
