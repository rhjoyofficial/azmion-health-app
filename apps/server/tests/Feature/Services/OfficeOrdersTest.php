<?php

declare(strict_types=1);

use App\Core\Notify\Models\Notification;
use App\Core\Ui\Words;
use App\Modules\Payments\Jobs\SettleSaleDebtsJob;
use App\Modules\Services\Actions\Partner\AnswerOrder;
use App\Modules\Services\Actions\Partner\WorkOnOrder;
use App\Modules\Services\Models\Partner;
use App\Modules\Services\Models\ServiceOrder;
use App\Modules\Services\Models\ServiceOrderEvent;
use App\Modules\Vault\Models\VaultItem;
use Database\Seeders\Core\NotificationTemplateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\BookingFixtures;
use Tests\Support\OfficeFixtures;
use Tests\Support\PayFixtures as Pay;
use Tests\Support\PeopleFixtures;
use Tests\Support\RefundFixtures as Back;
use Tests\Support\ServiceFixtures as Svc;
use Tests\Support\ServicePagesContract;

uses(RefreshDatabase::class);

/*
 * All orders at the partners for the office (AD-49; plan-WP-22 decisions 13, 14, 22 and 23): who is late, what stands on an order for
 * whom, the end by hand with its money, and what we owe each partner. Finance sees money and nothing about what was ordered.
 */

const OFFICE22_ORDERS = '/admin/service-orders';

beforeEach(function (): void {
    $this->clock = Svc::boot();
    $this->seed(NotificationTemplateSeeder::class);
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->lab = Svc::lab(['name' => 'Green Lab', 'phone' => '02-9876543', 'upazila_id' => $this->person->upazila_id, 'areas_served' => [$this->person->upazila_id]]);
    $this->desk = Svc::partnerLogin($this->lab);
    $this->order = Svc::sent($this->user, $this->person->id, $this->lab);
    $this->office = OfficeFixtures::office(['OPS'], 'Omar Office');
    Back::signIn($this->office);
});

afterEach(function (): void {
    Pay::commitChecks();
});

/** @return array<string, mixed> */
function office22_page(string $path = ''): array
{
    [$component, $props] = PeopleFixtures::page(OFFICE22_ORDERS.$path);
    expect(ServicePagesContract::mismatches($component, $props))->toBe([]);

    return $props;
}

/** @param array<string, mixed> $data */
function office22_press(string $path, array $data = [], ?string $order = null): TestResponse
{
    $page = OFFICE22_ORDERS.'/'.($order ?? test()->order->id);
    $answer = OfficeFixtures::post("{$page}/{$path}", $data, $page);
    Pay::commitChecks();

    return $answer;
}

/** @return list<string> */
function office22_numbers(string $query = ''): array
{
    return array_column(office22_page($query)['orders']['data'], 'number');
}

/** The partner takes the order, and the sample too when it has begun. */
function office22_accepts(bool $begins = false): void
{
    app()->forgetScopedInstances();
    app(AnswerOrder::class)->accept(test()->desk, test()->order->id);
    if ($begins) {
        OfficeFixtures::signIn(test()->desk);
        $page = '/admin/partner/orders/'.test()->order->id;
        OfficeFixtures::post("{$page}/sample", [], $page)->assertSessionHasNoErrors();
        Back::signIn(test()->office);
    }
    Pay::commitChecks();
}

/** A report of the lab in the record of the patient of the order. */
function office22_report(): VaultItem
{
    return VaultItem::factory()->create(['person_id' => test()->person->id, 'service_order_id' => test()->order->id, 'source' => 'partner_lab', 'kind' => 'report', 'uploaded_by' => test()->desk->id, 'original_file_id' => null]);
}

describe('who', function (): void {
    it('is a 403 on every route for whoever may not follow the orders', function (string $role): void {
        Back::signIn($role === 'PU' ? $this->desk : OfficeFixtures::office([$role], 'Other Office'));
        foreach (['', '/owed', "/{$this->order->id}"] as $path) {
            PeopleFixtures::visit(OFFICE22_ORDERS.$path)->assertForbidden();
        }
        foreach (['phone', 'stop', 'report/'.Str::uuid7().'/withdraw'] as $path) {
            office22_press($path, ['reason' => 'other'])->assertForbidden();
        }
        expect($this->order->refresh()->status)->toBe('requested');
    })->with(['CE', 'ML', 'PU']);

    it('shows finance the money, and neither what was ordered nor a button', function (): void {
        $finance = OfficeFixtures::office(['FIN'], 'Fatema Finance');
        Back::signIn($finance);
        $page = office22_page("/{$this->order->id}");

        expect([$page['details'], $page['stop'], $page['order']['kind'], $page['partner']['url']])->toBe([null, null, null, null])
            ->and($page['money'])->toMatchArray(['totalTaka' => 1000, 'backBp' => null])
            ->and((string) json_encode($page))->not->toContain($this->order->items()->sole()->name_snapshot)
            ->and(OfficeFixtures::reads($finance))->toBe([])
            ->and(office22_page()['orders']['data'][0]['kind'])->toBeNull();
        // Not even by asking the list for a kind.
        test()->get(OFFICE22_ORDERS.'?filter[kind]=medicine', ['Accept' => 'application/json'])->assertStatus(422);
        foreach (['phone', 'stop', 'report/'.Str::uuid7().'/withdraw'] as $path) {
            office22_press($path, ['reason' => 'other'])->assertForbidden();
        }
    });

    it('answers 404 for an order that does not exist', function (): void {
        $none = (string) Str::uuid7();
        PeopleFixtures::visit(OFFICE22_ORDERS."/{$none}")->assertNotFound();
        office22_press('stop', ['reason' => 'other'], $none)->assertNotFound();
        office22_press('phone', order: $none)->assertNotFound();
        office22_press("report/{$none}/withdraw", ['reason' => 'wrong_person'])->assertNotFound();
    });
});

describe('the list', function (): void {
    it('says who is late, finds an order by its number, partner, day and state, and names no patient', function (): void {
        $blue = Svc::lab(['name' => 'Blue Lab', 'upazila_id' => $this->person->upazila_id, 'areas_served' => [$this->person->upazila_id]]);
        $this->clock->set('2027-01-15 12:00:00');
        $second = Svc::sent($this->user, $this->person->id, $blue);
        Back::signIn($this->office);
        $page = office22_page();

        expect(array_map(static fn (array $row): array => [$row['number'], $row['partner'], $row['isLate']], $page['orders']['data']))
            ->toBe([[$second->number, 'Blue Lab', false], [$this->order->number, 'Green Lab', true]])
            ->and($page['late'])->toBe(1)->and($page['seesOrders'])->toBeTrue()
            ->and((string) json_encode($page))->not->toContain('Rahima')
            ->and(OfficeFixtures::reads($this->office))->toBe([]);

        expect(office22_numbers('?filter[state]=late'))->toBe([$this->order->number])
            ->and(office22_numbers('?filter[state]=open'))->toHaveCount(2)
            ->and(office22_numbers('?filter[state]=over'))->toBe([])
            ->and(office22_numbers('?filter[partner]=blue'))->toBe([$second->number])
            ->and(office22_numbers('?filter[partner]=%25'))->toBe([])
            ->and(office22_numbers('?filter[number]='.mb_strtolower($this->order->number)))->toBe([$this->order->number])
            ->and(office22_numbers('?filter[day]=2027-01-15'))->toHaveCount(2)
            ->and(office22_numbers('?filter[day]=2027-01-14'))->toBe([]);
        test()->get(OFFICE22_ORDERS.'?filter[day]=yesterday', ['Accept' => 'application/json'])->assertStatus(422);
        test()->get(OFFICE22_ORDERS.'?filter[state]=lost', ['Accept' => 'application/json'])->assertStatus(422);
    });
});

describe('one order', function (): void {
    it('shows what was ordered and how it went, and writes the look into the access log', function (): void {
        $page = office22_page("/{$this->order->id}");

        expect($page['details']['lines'])->toBe([['name' => $this->order->items()->sole()->name_snapshot, 'quantity' => 1]])
            ->and(array_column($page['details']['history'], 'note'))->toContain('sent')
            ->and($page['partner'])->toBe(['name' => 'Green Lab', 'phone' => '02-9876543', 'url' => "/admin/partners/{$this->lab->id}"])
            ->and($page['money']['partnerTaka'] + $page['money']['ourTaka'])->toBe(1000)
            ->and(array_column($page['stop']['reasons'], 'givesBack', 'reason'))->toBe(['patient_asked' => true, 'partner_failed' => true, 'sample_spoiled' => true, 'other' => true])
            // Neither the name nor the phone of the patient is on the page.
            ->and((string) json_encode($page))->not->toContain('Rahima')->not->toContain((string) $this->user->phone_enc)
            ->and(OfficeFixtures::reads($this->office))->toBe([[$this->person->id, 'staff_permission', 'OPS', $this->order->id]]);
    });

    it('gives the phone of the patient only when it is asked for, and writes it down', function (): void {
        $answer = office22_press('phone')->assertOk();

        expect($answer->json('data.number'))->toBe((string) $this->user->phone_enc)->and($answer->headers->get('Cache-Control'))->toContain('no-store')
            ->and(OfficeFixtures::reads($this->office))->toBe([[$this->person->id, 'staff_permission', 'OPS', $this->order->id]]);
    });
});

describe('the end by hand', function (): void {
    it('stops an order that the partner has begun, gives all of the money back and tells both sides', function (): void {
        office22_accepts(begins: true);
        office22_press('stop', ['reason' => 'sample_spoiled'])->assertRedirect(OFFICE22_ORDERS."/{$this->order->id}")->assertSessionHasNoErrors();
        $order = $this->order->refresh();

        expect([$order->status, $order->refund_bp, $order->refund_reason])->toBe(['cancelled', 10000, 'order_cancelled'])
            ->and($order->contact_hidden_at)->not->toBeNull()
            ->and(ServiceOrderEvent::query()->where('order_id', $order->id)->where('note', 'stopped_sample_spoiled')->sole()->by_user_id)->toBe($this->office->id)
            ->and(Notification::query()->where('user_id', $this->user->id)->where('template_key', 'order.ended')->count())->toBe(1)
            ->and(Notification::query()->where('user_id', $this->desk->id)->where('template_key', 'order.stopped')->count())->toBe(1);

        app()->call([new SettleSaleDebtsJob($order->id), 'handle']);
        Pay::commitChecks();
        expect($order->refresh()->refund_settled_at)->not->toBeNull()->and($order->partner_back_taka)->toBe($order->partner_share_taka);

        // A second tap finds nothing to stop, and the page has no button.
        office22_press('stop', ['reason' => 'other'])->assertSessionHasErrors('form');
        expect(office22_page("/{$order->id}")['stop'])->toBeNull()->and(Pay::refunds())->toHaveCount(1);
    });

    it('keeps the money only when the patient asks after the partner has begun', function (): void {
        office22_accepts(begins: true);
        $reasons = array_column(office22_page("/{$this->order->id}")['stop']['reasons'], 'givesBack', 'reason');
        expect($reasons)->toBe(['patient_asked' => false, 'partner_failed' => true, 'sample_spoiled' => true, 'other' => true]);

        office22_press('stop', ['reason' => 'patient_asked'])->assertSessionHasNoErrors();
        expect([$this->order->refresh()->status, $this->order->refund_bp])->toBe(['cancelled', 0]);
    });

    it('gives it back when the patient asks before that', function (): void {
        office22_press('stop', ['reason' => 'patient_asked'])->assertSessionHasNoErrors();
        expect([$this->order->refresh()->status, $this->order->refund_bp])->toBe(['cancelled', 10000]);
    });

    it('asks for the password again and takes only the fixed reasons', function (): void {
        office22_press('stop', ['reason' => 'She has diabetes.'])->assertSessionHasErrors('reason');
        office22_press('stop')->assertSessionHasErrors('reason');
        Back::signIn($this->office, stepUp: false);
        office22_press('stop', ['reason' => 'other'])->assertSessionHas('auth_problem.code', 'step_up_required');
        office22_press('report/'.Str::uuid7().'/withdraw', ['reason' => 'wrong_person'])->assertSessionHas('auth_problem.code', 'step_up_required');
        expect($this->order->refresh()->status)->toBe('requested');
    });

    it('is refused for an order of the own side: the money would come to the one who presses', function (): void {
        Pay::samePhone($this->office, $this->user);
        $answer = office22_press('stop', ['reason' => 'other']);

        expect(PeopleFixtures::errors($answer)['form'])->toBe(Words::get('service_errors.own_order'))
            ->and($this->order->refresh()->status)->toBe('requested')
            ->and(office22_page("/{$this->order->id}")['stop'])->toBeNull();
    });
});

describe('a wrong report', function (): void {
    it('is taken back by the office at any time, without a look into it', function (): void {
        office22_accepts(begins: true);
        $report = office22_report();
        $this->clock->set('2027-01-29 06:00:00');
        Back::signIn($this->office);
        $line = office22_page("/{$this->order->id}")['details']['reports'][0];
        expect($line['withdrawUrl'])->toBe(OFFICE22_ORDERS."/{$this->order->id}/report/{$report->id}/withdraw")
            ->and((string) json_encode($line))->not->toContain($report->title);

        office22_press("report/{$report->id}/withdraw", ['reason' => 'wrong_person'])->assertRedirect(OFFICE22_ORDERS."/{$this->order->id}")->assertSessionHasNoErrors();
        expect([$report->refresh()->status, $report->withdrawn_reason])->toBe(['deleted', 'wrong_person'])
            ->and(office22_page("/{$this->order->id}")['details']['reports'][0]['withdrawUrl'])->toBeNull();
    });

    it('is not found under another order, and a paper of the patient is never taken', function (): void {
        $other = Svc::sent($this->user, $this->person->id, $this->lab);
        $report = office22_report();
        $own = VaultItem::factory()->create(['person_id' => $this->person->id]);
        Back::signIn($this->office);

        office22_press("report/{$report->id}/withdraw", ['reason' => 'wrong_person'], $other->id)->assertNotFound();
        office22_press("report/{$own->id}/withdraw", ['reason' => 'wrong_person'])->assertNotFound();
        expect([$report->refresh()->status, $own->refresh()->status])->toBe(['active', 'active']);
    });
});

describe('what we owe', function (): void {
    it('lists the part of each partner, ready and waiting, with the sum, for finance too', function (): void {
        $blue = Svc::lab(['name' => 'Blue Lab', 'upazila_id' => $this->person->upazila_id, 'areas_served' => [$this->person->upazila_id]]);
        Svc::lab(['name' => 'Empty Lab']);
        $done = Svc::sent($this->user, $this->person->id, $blue, 500);
        $open = $this->order->partner_share_taka;
        $desk = Svc::partnerLogin($blue);
        foreach ([[AnswerOrder::class, 'accept'], [WorkOnOrder::class, 'sampleTaken'], [WorkOnOrder::class, 'complete']] as [$step, $does]) {
            app()->forgetScopedInstances();
            app($step)->{$does}($desk, $done->id);
        }
        Back::signIn(OfficeFixtures::office(['FIN'], 'Fatema Finance'));
        $page = office22_page('/owed');

        expect($open)->toBeGreaterThan(0)->and($done->partner_share_taka)->toBeGreaterThan(0)
            ->and(array_map(static fn (array $row): array => [$row['name'], $row['readyTaka'], $row['waitingTaka'], $row['url']], $page['partners']['data']))
            ->toBe([['Blue Lab', $done->partner_share_taka, 0, null], ['Green Lab', 0, $open, null]])
            ->and([$page['readyTaka'], $page['waitingTaka']])->toBe([$done->partner_share_taka, $open]);
    });

    it('takes away what went back to a patient', function (): void {
        office22_press('stop', ['reason' => 'partner_failed'])->assertSessionHasNoErrors();
        app()->call([new SettleSaleDebtsJob($this->order->id), 'handle']);
        Pay::commitChecks();
        $page = office22_page('/owed');

        expect(ServiceOrder::query()->sole()->partner_back_taka)->toBeGreaterThan(0)
            ->and([$page['readyTaka'], $page['waitingTaka'], $page['partners']['data'][0]['readyTaka']])->toBe([0, 0, 0])
            ->and(Partner::query()->count())->toBe(1);
    });
});
