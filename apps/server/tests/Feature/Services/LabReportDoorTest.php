<?php

declare(strict_types=1);

use App\Core\Database\InTransaction;
use App\Core\Notify\Models\Notification;
use App\Models\User;
use App\Modules\Accounts\Support\DoctorShares;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Services\Models\ServiceOrder;
use App\Modules\Services\Models\ServiceOrderEvent;
use App\Modules\Vault\Contracts\PartnerOrderRight;
use App\Modules\Vault\Contracts\ReportOrder;
use App\Modules\Vault\Events\LabReportKept;
use App\Modules\Vault\Events\LabReportWithdrawn;
use App\Modules\Vault\Http\Resources\ObservationResource;
use App\Modules\Vault\Models\Observation;
use App\Modules\Vault\Models\TimelineEntry;
use App\Modules\Vault\Models\UploadSession;
use App\Modules\Vault\Models\VaultItem;
use App\Modules\Vault\Support\ShownValue;
use App\Modules\Vault\Support\WithdrawnReports;
use Carbon\CarbonImmutable;
use Database\Seeders\Core\NotificationTemplateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use Tests\Support\BookingFixtures;
use Tests\Support\ContentFixtures;
use Tests\Support\NoticeFixtures;
use Tests\Support\OfficeFixtures;
use Tests\Support\PayFixtures as Pay;
use Tests\Support\PeopleFixtures;
use Tests\Support\ServiceFixtures as Svc;
use Tests\Support\ServicePagesContract;
use Tests\Support\UploadPictures;
use Tests\Support\VaultFixtures;
use Tests\Support\VaultPagesContract;

uses(RefreshDatabase::class);

/*
 * The door of a lab into the record (plan-WP-22 decisions 15 to 18): it adds a report to the person of its order and reads nothing. The
 * checks are those of every upload: type, size, drawn again from the pixels, the own path of the person in the bucket.
 */

beforeEach(function (): void {
    VaultFixtures::boot();
    $this->clock = Svc::boot();
    Svc::setting('services.lab_reports_open', true);
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->lab = Svc::lab();
    $this->order = Svc::sent($this->user, $this->person->id, $this->lab);
    $this->desk = Svc::partnerLogin($this->lab);
    OfficeFixtures::signIn($this->desk);
    rep22_press('accept');
    rep22_press('sample');
});

afterEach(function (): void {
    Pay::commitChecks();
    ContentFixtures::removeObjects();
});

/** @param array<string, mixed> $data */
function rep22_press(string $path, array $data = [], ?string $order = null): TestResponse
{
    $page = '/admin/partner/orders/'.($order ?? test()->order->id);

    return OfficeFixtures::post("{$page}/{$path}", $data, $page);
}

/** @param array<string, mixed> $data */
function rep22_json(string $path, array $data = [], string $method = 'POST', ?string $order = null): TestResponse
{
    app()->forgetScopedInstances();

    return test()->json($method, '/admin/partner/orders/'.($order ?? test()->order->id)."/report/{$path}", $data);
}

/** The upload with its pages. @param list<string> $pictures the bytes of each page */
function rep22_upload(array $pictures = []): string
{
    $pictures = $pictures === [] ? [UploadPictures::plainJpeg(900, 1200)] : $pictures;
    $id = (string) rep22_json('uploads', ['page_count' => count($pictures), 'from_pdf' => true, 'original_bytes' => 5000])->assertCreated()->assertJson(['originalUrl' => null])->json('uploadId');
    foreach ($pictures as $index => $bytes) {
        rep22_json("uploads/{$id}/pages", ['page_no' => $index + 1, 'file' => UploadPictures::upload($bytes)])->assertOk();
    }

    return $id;
}

function rep22_sent(): VaultItem
{
    rep22_press('report', ['upload_id' => rep22_upload()])->assertStatus(303)->assertSessionHasNoErrors();

    return VaultItem::query()->where('service_order_id', test()->order->id)->latest('id')->firstOrFail();
}

/** Shared by the patient, whose right the share asks for. */
function rep22_share(VaultItem $item, string $doctorId): void
{
    $paper = clone $item;
    $paper->uploaded_by = test()->user->id;
    VaultFixtures::shareWithDoctor($paper, $doctorId);
}

/** A doctor who has opened this paper through a share. @return array{0: User, 1: string} */
function rep22_readByDoctor(VaultItem $item): array
{
    [$doctor, $doctorId] = VaultFixtures::doctor();
    rep22_share($item, $doctorId);
    OfficeFixtures::signIn($doctor, Surface::Console);
    PeopleFixtures::visit("/console/shared-records/{$item->person_id}/items/{$item->id}")->assertOk();
    app()->forgetScopedInstances();

    return [$doctor, $doctorId];
}

it('puts the report into the record of exactly the person of the order, drawn again, with the name of the lab', function (): void {
    Event::fake([LabReportKept::class]);
    [$component, $page] = PeopleFixtures::page("/admin/partner/orders/{$this->order->id}/report");
    expect($component)->toBe('admin/partner/report')->and(ServicePagesContract::mismatches($component, $page))->toBe([])
        ->and([$page['patient'], $page['number'], $page['partner']])->toBe([['name' => 'Rahima Begum', 'age' => 36], $this->order->number, $this->lab->name]);

    $sent = UploadPictures::withComment(UploadPictures::plainJpeg(900, 1200), 'made by the camera of the lab');
    rep22_press('report', ['upload_id' => rep22_upload([$sent, UploadPictures::plainPng(900, 1200)])])->assertSessionHasNoErrors();

    $item = VaultItem::query()->sole();
    expect([$item->person_id, $item->service_order_id, $item->source, $item->kind, $item->status, $item->original_file_id, $item->uploaded_by])
        ->toBe([$this->person->id, $this->order->id, 'partner_lab', 'report', 'active', null, $this->desk->id])
        ->and($item->title)->toBe($this->order->items()->sole()->name_snapshot)
        ->and($item->pages()->count())->toBe(2)
        ->and(TimelineEntry::query()->where('person_id', $this->person->id)->where('ref_id', $item->id)->count())->toBe(1)
        ->and(ServiceOrderEvent::query()->where('order_id', $this->order->id)->orderByDesc('id')->value('note'))->toBe('report_added');
    $files = DB::table('files')->whereIn('id', $item->pages()->pluck('file_id'))->get();
    expect($files->pluck('owner_person_id')->unique()->all())->toBe([$this->person->id])
        ->and($files->pluck('sha256'))->not->toContain(hash('sha256', $sent))
        ->and($files->every(fn (object $file): bool => str_contains($file->object_key, $this->person->id)))->toBeTrue();
    Event::assertDispatched(fn (LabReportKept $event): bool => $event->itemId === $item->id && $event->personId === $this->person->id);

    PeopleFixtures::web($this->user);
    [, $paper] = PeopleFixtures::page("/app/people/{$this->person->id}/vault/items/{$item->id}");
    expect([$paper['own']['uploadedByName'], $paper['own']['change'], $paper['own']['original']])->toBe([$this->lab->name, null, null]);
    [, $order] = PeopleFixtures::page("/app/people/{$this->person->id}/orders/{$this->order->id}");
    expect($order['reports'])->toBe([['title' => $item->title, 'url' => "/app/people/{$this->person->id}/vault/items/{$item->id}"]]);
});

/** The right of the lab as it is, with a list of who asked inside a transaction and who outside. @param Closure(): void|null $afterLook */
function rep22_listen(?Closure $afterLook = null): object
{
    $listener = new class(app(PartnerOrderRight::class), $afterLook) implements PartnerOrderRight
    {
        /** @var list<string> */
        public array $asked = [];

        public function __construct(private readonly PartnerOrderRight $right, private readonly ?Closure $afterLook) {}

        public function mayAdd(User $user, string $orderId): ?ReportOrder
        {
            $this->asked[] = InTransaction::isOpen() ? 'look inside' : 'look';
            $order = $this->right->mayAdd($user, $orderId);
            ($this->afterLook ?? static fn () => null)();

            return $order;
        }

        public function toAdd(User $user, string $orderId): ?ReportOrder
        {
            $this->asked[] = InTransaction::isOpen() ? 'hold' : 'hold outside';

            return $this->right->toAdd($user, $orderId);
        }

        public function toShow(User $user, string $orderId): ?ReportOrder
        {
            return $this->right->toShow($user, $orderId);
        }

        public function toWithdraw(User $user, string $orderId, CarbonImmutable $keptAt): ?bool
        {
            return $this->right->toWithdraw($user, $orderId, $keptAt);
        }

        public function note(string $orderId, string $word, User $by): void
        {
            $this->right->note($orderId, $word, $by);
        }

        public function partnerNames(array $orderIds): array
        {
            return $this->right->partnerNames($orderIds);
        }
    };
    app()->instance(PartnerOrderRight::class, $listener);

    return $listener;
}

it('holds the order only inside the transaction that writes, at every step of a report', function (): void {
    $right = rep22_listen();
    $id = rep22_upload();
    expect($right->asked)->toBe(['look', 'hold', 'look', 'look', 'hold']);

    $right->asked = [];
    rep22_press('report', ['upload_id' => $id])->assertStatus(303)->assertSessionHasNoErrors();
    expect($right->asked)->toBe(['look', 'hold']);

    $right->asked = [];
    $second = (string) rep22_json('uploads', ['page_count' => 1, 'from_pdf' => false, 'original_bytes' => 5000])->assertCreated()->json('uploadId');
    rep22_json("uploads/{$second}", [], 'DELETE')->assertNoContent();
    expect($right->asked)->toBe(['look', 'hold', 'look', 'hold']);
});

it('writes nothing for a lab that loses the order between the look and the write', function (string $step): void {
    $id = $step === 'open' ? null : (string) rep22_json('uploads', ['page_count' => 2, 'from_pdf' => false, 'original_bytes' => 5000])->assertCreated()->json('uploadId');
    $before = [UploadSession::query()->count(), DB::table('vault_item_pages')->count(), VaultItem::query()->count()];
    rep22_listen(fn () => DB::table('partner_users')->where('user_id', $this->desk->id)->update(['revoked_at' => $this->clock->now()->utc()]));

    $answer = match ($step) {
        'open' => rep22_json('uploads', ['page_count' => 1, 'from_pdf' => false, 'original_bytes' => 5000]),
        'page' => rep22_json("uploads/{$id}/pages", ['page_no' => 1, 'file' => UploadPictures::upload(UploadPictures::plainJpeg(900, 1200))]),
        'give up' => rep22_json("uploads/{$id}", [], 'DELETE'),
    };
    $answer->assertNotFound();

    expect([UploadSession::query()->count(), DB::table('vault_item_pages')->count(), VaultItem::query()->count()])->toBe($before)
        ->and($id === null ? 'received' : UploadSession::query()->findOrFail($id)->status)->toBe('received');
})->with(['open', 'page', 'give up']);

it('shows the lab that its report is there and opens nothing of the record, not even that report', function (): void {
    $item = rep22_sent();
    [, $page] = PeopleFixtures::page("/admin/partner/orders/{$this->order->id}");
    expect($page['reports'])->toHaveCount(1)->and($page['reports'][0]['pages'])->toBe(1)
        ->and((string) json_encode($page))->not->toContain('vault')->not->toContain('signature');
    foreach (["/app/people/{$this->person->id}/vault", "/app/people/{$this->person->id}/vault/items/{$item->id}", "/console/shared-records/{$this->person->id}/items/{$item->id}", "/app/vault/files/{$item->file_id}"] as $address) {
        expect(PeopleFixtures::visit($address)->status())->not->toBe(200, $address);
    }
});

it('refuses what is no picture, one that is a virus, one that is too small and one that is too large', function (Closure $bytes, string $code): void {
    $id = (string) rep22_json('uploads', ['page_count' => 1, 'from_pdf' => false, 'original_bytes' => 5000])->json('uploadId');
    rep22_json("uploads/{$id}/pages", ['page_no' => 1, 'file' => UploadPictures::upload($bytes())])->assertStatus(422)->assertJson(['code' => $code]);
    rep22_press('report', ['upload_id' => $id])->assertSessionHasErrors('form');

    expect(VaultItem::query()->count())->toBe(0);
})->with([
    'text' => [fn (): string => 'no picture at all', 'wrong_type'],
    'a virus' => [fn (): string => UploadPictures::eicar(), 'wrong_type'],
    'a PDF' => [fn (): string => "%PDF-1.7\n%%EOF", 'wrong_type'],
    'too small' => [fn (): string => UploadPictures::plainJpeg(90, 120), 'image_too_small'],
    'too large' => [fn (): string => UploadPictures::heavyJpeg(3 * 1024 * 1024), 'page_too_large'],
]);

it('keeps one report when the button is pressed twice, and none before every page is there', function (): void {
    $id = (string) rep22_json('uploads', ['page_count' => 2, 'from_pdf' => false, 'original_bytes' => 5000])->json('uploadId');
    rep22_json("uploads/{$id}/pages", ['page_no' => 1, 'file' => UploadPictures::upload(UploadPictures::plainJpeg(900, 1200))])->assertOk();
    rep22_press('report', ['upload_id' => $id])->assertSessionHasErrors('form');
    expect(VaultItem::query()->count())->toBe(0);
    rep22_json("uploads/{$id}/pages", ['page_no' => 2, 'file' => UploadPictures::upload(UploadPictures::plainJpeg(900, 1200))])->assertOk();
    rep22_press('report', ['upload_id' => $id])->assertSessionHasNoErrors();
    rep22_press('report', ['upload_id' => $id])->assertSessionHasNoErrors();

    expect(VaultItem::query()->count())->toBe(1);
});

it('is not there for an order that is foreign, not that far, over for too long or of a login that was taken off', function (Closure $change): void {
    $id = rep22_upload();
    $order = $change->call($this) ?? $this->order->id;
    app()->forgetScopedInstances();
    $gone = fn (int $status): bool => in_array($status, [302, 403, 404], true);

    expect($gone(PeopleFixtures::visit("/admin/partner/orders/{$order}/report")->status()))->toBeTrue()
        ->and($gone(rep22_json('uploads', ['page_count' => 1, 'from_pdf' => false, 'original_bytes' => 5000], order: $order)->status()))->toBeTrue()
        ->and($gone(rep22_json("uploads/{$id}/pages", ['page_no' => 1, 'file' => UploadPictures::upload(UploadPictures::plainJpeg(900, 1200))], order: $order)->status()))->toBeTrue();
    rep22_press('report', ['upload_id' => $id], $order);
    expect(VaultItem::query()->count())->toBe(0);
})->with([
    'another lab' => [function (): string {
        $order = Svc::sent($this->user, $this->person->id, Svc::lab());
        OfficeFixtures::signIn($this->desk);

        return $order->id;
    }],
    'no sample yet' => [function (): string {
        $order = Svc::sent($this->user, $this->person->id, $this->lab);
        OfficeFixtures::signIn($this->desk);

        return $order->id;
    }],
    'over for too long' => [function (): ?string {
        rep22_press('complete');
        ServiceOrder::query()->whereKey($this->order->id)->update(['contact_hidden_at' => $this->clock->now()->subDays(15)]);

        return null;
    }],
    'taken off the lab' => [function (): ?string {
        DB::transaction(function (): void {
            DB::table('partner_users')->where('user_id', $this->desk->id)->update(['revoked_at' => now()]);
            DB::table('user_roles')->where('user_id', $this->desk->id)->update(['revoked_at' => now()]);
        });

        return null;
    }],
    'the lab has ended' => [function (): ?string {
        $this->lab->update(['status' => 'ended']);

        return null;
    }],
    'labs send none' => [function (): ?string {
        Svc::setting('services.lab_reports_open', false);

        return null;
    }],
]);

it('takes a late report for some days after the end', function (): void {
    rep22_press('complete');
    rep22_sent();

    expect(VaultItem::query()->count())->toBe(1);
});

it('never takes an upload of the patient for the lab, nor the one of the lab for the patient', function (): void {
    $lab = rep22_upload();
    $own = UploadSession::factory()->create(['person_id' => $this->person->id, 'user_id' => $this->desk->id, 'service_order_id' => null]);
    rep22_press('report', ['upload_id' => $own->id])->assertNotFound();
    PeopleFixtures::web($this->user);
    $this->post("/app/people/{$this->person->id}/vault/items", ['upload_id' => $lab, 'kind' => 'report', 'title' => 'Mine', 'occurred_on' => '2027-01-14'])->assertNotFound();

    expect(VaultItem::query()->count())->toBe(0);
});

it('takes a wrong report back: out of the record, the shares, the timeline and the copy, with its files kept', function (): void {
    Event::fake([LabReportWithdrawn::class]);
    $item = rep22_sent();
    [$doctor, $doctorId] = VaultFixtures::doctor();
    rep22_share($item, $doctorId);
    OfficeFixtures::signIn($this->desk);
    rep22_press("report/{$item->id}/withdraw", ['reason' => 'it was Karim'])->assertSessionHasErrors('reason');
    rep22_press("report/{$item->id}/withdraw", ['reason' => 'wrong_person'])->assertSessionHasNoErrors();
    rep22_press("report/{$item->id}/withdraw", ['reason' => 'unreadable'])->assertSessionHasNoErrors();

    $item->refresh();
    expect([$item->status, $item->withdrawn_reason])->toBe(['deleted', 'wrong_person'])
        ->and(DB::table('files')->where('id', $item->file_id)->value('deleted_at'))->toBeNull()
        ->and(app(DoctorShares::class)->live($this->person->id))->toBe([])
        ->and(TimelineEntry::query()->where('ref_id', $item->id)->count())->toBe(0)
        ->and(ServiceOrderEvent::query()->where('order_id', $this->order->id)->where('note', 'report_withdrawn')->count())->toBe(1);
    Event::assertDispatchedTimes(LabReportWithdrawn::class, 1);

    PeopleFixtures::web($this->user);
    PeopleFixtures::visit("/app/people/{$this->person->id}/vault/items/{$item->id}")->assertNotFound();
    [, $list] = PeopleFixtures::page("/app/people/{$this->person->id}/vault");
    // Nobody but the own side could have read it: it is simply gone.
    expect([$list['items']['data'], $list['own']['withdrawn']])->toBe([[], []])
        ->and(VaultPagesContract::mismatchesFor('patient/vault/index', $list, true))->toBe([]);
    OfficeFixtures::signIn($doctor, Surface::Console);
    PeopleFixtures::visit("/console/shared-records/{$this->person->id}/items/{$item->id}")->assertNotFound();
});

it('leaves a line for the patient and for the doctor who had read it, and no picture', function (): void {
    $item = rep22_sent();
    [$doctor] = rep22_readByDoctor($item);
    [$other] = VaultFixtures::doctor();
    OfficeFixtures::signIn($this->desk);
    rep22_press("report/{$item->id}/withdraw", ['reason' => 'wrong_file'])->assertSessionHasNoErrors();

    $line = ['title' => $item->title, 'lab' => $this->lab->name, 'withdrawnAt' => $item->refresh()->withdrawn_at->toIso8601ZuluString()];
    PeopleFixtures::web($this->user);
    [, $list] = PeopleFixtures::page("/app/people/{$this->person->id}/vault");
    expect($list['own']['withdrawn'])->toBe([$line])->and(VaultPagesContract::mismatchesFor('patient/vault/index', $list, true))->toBe([]);

    OfficeFixtures::signIn($doctor, Surface::Console);
    [, $shared] = PeopleFixtures::page('/console/shared-records');
    expect($shared['withdrawn'])->toBe([[...$line, 'person' => 'Rahima Begum']])->and(VaultPagesContract::mismatchesFor('console/shared-records/index', $shared, false))->toBe([]);
    PeopleFixtures::visit("/console/shared-records/{$this->person->id}/items/{$item->id}")->assertNotFound();

    OfficeFixtures::signIn($other, Surface::Console);
    expect(PeopleFixtures::page('/console/shared-records')[1]['withdrawn'])->toBe([]);
});

it('keeps the values that were typed from it, and says beside each that its report was withdrawn', function (): void {
    $item = rep22_sent();
    $typed = Observation::factory()->create(['person_id' => $this->person->id, 'source' => 'report', 'vault_item_id' => $item->id]);
    $home = Observation::factory()->create(['person_id' => $this->person->id, 'code' => 'glucose', 'label' => 'Glucose', 'source' => 'wellness', 'vault_item_id' => null]);
    rep22_press("report/{$item->id}/withdraw", ['reason' => 'wrong_person'])->assertSessionHasNoErrors();
    $marks = collect(ShownValue::of([$typed->refresh(), $home->refresh()]));

    PeopleFixtures::web($this->user);
    // No doctor has read it: the line is there because of the values.
    expect(PeopleFixtures::page("/app/people/{$this->person->id}/vault")[1]['own']['withdrawn'])->toHaveCount(1);
    [, $page] = PeopleFixtures::page("/app/people/{$this->person->id}/vault/values");
    expect($typed->deleted_at)->toBeNull()->and(array_column($page['values'], 'isReportWithdrawn'))->toContain(true)
        ->and(VaultPagesContract::mismatchesFor('patient/vault/values', $page, true))->toBe([])
        // For the app, and for the doctor on duty who sees such a value.
        ->and($marks->map(fn (ShownValue $one): bool => ObservationResource::api($one)['is_report_withdrawn'])->all())->toBe([true, false])
        ->and($marks->map(fn (ShownValue $one): bool => ObservationResource::duty($one)['is_report_withdrawn'])->all())->toBe([true, false]);
});

it('tells the patient and the doctor who had read it, in the app, with a way to the values and no word about what it was', function (): void {
    $this->seed(NotificationTemplateSeeder::class);
    $item = rep22_sent();
    [$doctor] = rep22_readByDoctor($item);
    VaultFixtures::doctor();
    OfficeFixtures::signIn($this->desk);
    foreach (['wrong_file', 'unreadable'] as $reason) {
        // The second press changes nothing and tells nobody.
        rep22_press("report/{$item->id}/withdraw", ['reason' => $reason])->assertSessionHasNoErrors();
    }

    $told = Notification::query()->where('template_key', 'like', 'vault.report_withdrawn%')->get()->keyBy('user_id');
    expect($told->map->template_key->all())->toEqual([$this->user->id => 'vault.report_withdrawn', $doctor->id => 'vault.report_withdrawn.doctor'])
        ->and($told->map->person_id->unique()->values()->all())->toBe([$this->person->id])
        ->and(DB::table('message_logs')->whereIn('template_key', ['vault.report_withdrawn', 'vault.report_withdrawn.doctor'])->count())->toBe(0);
    $body = (string) $told[$this->user->id]->body_enc;
    expect($body)->not->toContain($item->title)->not->toContain($this->lab->name)->not->toContain('Rahima');
    $shown = static fn (User $reader): array => collect(NoticeFixtures::page($reader)['list']['data'])->sole(static fn (array $row): bool => $row['title'] === $told[$reader->id]->title);
    expect($shown($this->user))->toMatchArray(['body' => $body, 'href' => "/app/people/{$this->person->id}/vault/values"])
        ->and($shown($doctor)['href'])->toBe('/console/shared-records');
});

it('says nothing of it to a doctor who may not read records any more', function (): void {
    $item = rep22_sent();
    [$doctor, $doctorId] = rep22_readByDoctor($item);
    OfficeFixtures::signIn($this->desk);
    rep22_press("report/{$item->id}/withdraw", ['reason' => 'wrong_file'])->assertSessionHasNoErrors();
    DB::table('doctors')->where('id', $doctorId)->update(['status' => 'suspended', 'is_bookable' => false]);

    // The class answers for itself: a page that forgets to ask shows nothing either.
    expect(app(WithdrawnReports::class)->readBy($doctor))->toBe([]);
    OfficeFixtures::signIn($doctor, Surface::Console);
    [, $shared] = PeopleFixtures::page('/console/shared-records');
    expect([$shared['mayRead'], $shared['withdrawn']])->toBe([false, []]);
});

it('lets the lab take it back for some hours only, and another lab never', function (): void {
    $item = rep22_sent();
    OfficeFixtures::signIn(Svc::partnerLogin(Svc::lab()));
    rep22_press("report/{$item->id}/withdraw", ['reason' => 'wrong_file'])->assertNotFound();

    OfficeFixtures::signIn($this->desk);
    $this->clock->set('2027-01-16 07:00:00');
    OfficeFixtures::signIn($this->desk);
    rep22_press("report/{$item->id}/withdraw", ['reason' => 'wrong_file'])->assertSessionHasErrors('form');
    expect($item->refresh()->status)->toBe('active');
    [, $page] = PeopleFixtures::page("/admin/partner/orders/{$this->order->id}");
    expect($page['reports'][0]['withdrawUrl'])->toBeNull();
});

it('stays closed outside sample mode until a dangerous value reaches a doctor', function (): void {
    Svc::setting('services.lab_reports_open', false);
    DB::table('doctors')->update(['is_bookable' => false]);
    DB::table('rule_sets')->where('sample_mode', true)->update(['status' => 'retired']);
    Svc::setting('system.sample_mode', false);

    expect(fn () => Svc::setting('services.lab_reports_open', true))->toThrow(Exception::class, 'WP-18b');
});
