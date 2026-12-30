<?php

declare(strict_types=1);

use App\Modules\Payments\Jobs\SettleSaleDebtsJob;
use App\Modules\Services\Models\PartnerUser;
use App\Modules\Services\Models\ServiceOrder;
use App\Modules\Services\Models\ServiceOrderEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\Support\BookingFixtures;
use Tests\Support\OfficeFixtures;
use Tests\Support\PayFixtures as Pay;
use Tests\Support\PeopleFixtures;
use Tests\Support\ServiceFixtures as Svc;
use Tests\Support\ServicePagesContract;

uses(RefreshDatabase::class);

/*
 * The page of a lab (plan-WP-22 decisions 2, 10 and 11): it sees the orders that were sent to it and no other, of the person only what the
 * order needs, and after the end no phone and no address. Every foreign, unsent or unknown id is the same 404 on every route.
 */

beforeEach(function (): void {
    $this->clock = Svc::boot();
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->lab = Svc::lab(['upazila_id' => $this->person->upazila_id, 'areas_served' => [$this->person->upazila_id]]);
    $this->order = Svc::sent($this->user, $this->person->id, $this->lab);
    ServiceOrder::query()->whereKey($this->order->id)->update(['wanted_from' => '2027-01-16 02:00:00+00', 'wanted_to' => '2027-01-16 04:00:00+00', 'upazila_id' => $this->person->upazila_id]);
    $this->order->refresh()->update(['address_enc' => 'House 7, Road 3']);
    $this->desk = Svc::partnerLogin($this->lab);
    OfficeFixtures::signIn($this->desk);
});

afterEach(function (): void {
    Pay::commitChecks();
});

/** @return array<string, mixed> */
function desk22_page(string $path = ''): array
{
    [$component, $props] = PeopleFixtures::page('/admin/partner/orders'.$path);
    expect(ServicePagesContract::mismatches($component, $props))->toBe([]);

    return $props;
}

/** @param array<string, mixed> $data */
function desk22_press(string $step, array $data = [], ?string $id = null): TestResponse
{
    $id ??= test()->order->id;

    return OfficeFixtures::post("/admin/partner/orders/{$id}/{$step}", $data, "/admin/partner/orders/{$id}");
}

it('lists what was sent to it, without a name, and nothing that is not paid or of another lab', function (): void {
    Svc::unpaid($this->user, $this->person->id, 500, $this->lab);
    Svc::sent($this->user, $this->person->id, Svc::lab());
    OfficeFixtures::signIn($this->desk);
    $page = desk22_page();

    expect(array_column($page['orders']['data'], 'number'))->toBe([$this->order->number])
        ->and([$page['waiting'], $page['tab'], $page['isPaused'], $page['orders']['data'][0]['tests']])->toBe([1, 'new', false, 1])
        ->and((string) json_encode($page))->not->toContain('Rahima')->not->toContain('House 7');
});

it('shows of the person what the order needs, and writes each look into the access log', function (): void {
    $page = desk22_page("/{$this->order->id}");

    expect($page['patient'])->toBe(['name' => 'Rahima Begum', 'age' => 36, 'sex' => $this->person->sex])
        ->and([$page['contact']['address'], $page['contact']['phone']])->toBe(['House 7, Road 3', $this->user->phone_enc])
        ->and($page['shareTaka'])->toBe(900)
        ->and(array_keys($page))->not->toContain('prescription');
    $read = DB::table('access_logs')->where('basis', 'partner_order')->sole();
    expect([$read->person_id, $read->user_id, $read->subject_id])->toBe([$this->person->id, $this->desk->id, $this->order->id]);
});

it('is a 404 on every route for an order that is foreign, not sent or not there, and for a login that was taken off', function (): void {
    $foreign = Svc::sent($this->user, $this->person->id, Svc::lab());
    $unsent = Svc::unpaid($this->user, $this->person->id, 500, $this->lab);
    $all = function (string $id): void {
        PeopleFixtures::visit("/admin/partner/orders/{$id}")->assertNotFound();
        foreach (['accept' => [], 'decline' => ['reason' => 'other'], 'visitor' => ['name' => 'Karim'], 'sample' => [], 'complete' => []] as $step => $data) {
            desk22_press($step, $data, $id)->assertNotFound();
        }
    };
    OfficeFixtures::signIn($this->desk);
    foreach ([$foreign->id, $unsent->id, '01981111-1111-7111-8111-111111111111'] as $id) {
        $all($id);
    }
    expect([$foreign->refresh()->status, $unsent->refresh()->status])->toBe(['requested', 'requested']);

    DB::transaction(function (): void {
        PartnerUser::query()->where('user_id', $this->desk->id)->update(['revoked_at' => now()]);
        DB::table('user_roles')->where('user_id', $this->desk->id)->update(['revoked_at' => now()]);
    });
    app()->forgetScopedInstances();
    expect(PeopleFixtures::visit("/admin/partner/orders/{$this->order->id}")->status())->toBeIn([302, 403, 404])
        ->and($this->order->refresh()->status)->toBe('requested');
});

it('is closed to the logins of a partner that has ended, on every route, although nobody took them off', function (): void {
    desk22_press('accept')->assertSessionHasNoErrors();
    $this->lab->update(['status' => 'ended']);

    foreach (['', "/{$this->order->id}"] as $path) {
        app()->forgetScopedInstances();
        PeopleFixtures::visit('/admin/partner/orders'.$path)->assertNotFound();
    }
    foreach (['accept' => [], 'decline' => ['reason' => 'other'], 'visitor' => ['name' => 'Karim'], 'sample' => [], 'complete' => []] as $step => $data) {
        desk22_press($step, $data)->assertNotFound();
    }
    expect($this->order->refresh()->status)->toBe('accepted');
});

it('lets nobody of the office and no patient in', function (string $role): void {
    OfficeFixtures::signIn(OfficeFixtures::office([$role]));
    PeopleFixtures::visit('/admin/partner/orders')->assertForbidden();
    desk22_press('accept')->assertForbidden();
})->with(['OPS', 'FIN', 'ADM']);

it('goes from yes to done, each step seen by the patient, and then the phone and the address are gone', function (): void {
    desk22_press('accept')->assertStatus(303)->assertSessionHasNoErrors();
    desk22_press('visitor', ['name' => 'Karim Uddin', 'phone' => '01711000000'])->assertStatus(303)->assertSessionHasNoErrors();
    expect([$this->order->refresh()->status, $this->order->visitor_name_enc, $this->order->visitor_phone_enc])->toBe(['scheduled', 'Karim Uddin', '+8801711000000']);
    desk22_press('sample')->assertSessionHasNoErrors();
    expect(desk22_page("/{$this->order->id}")['contact'])->not->toBeNull();
    desk22_press('complete')->assertSessionHasNoErrors();

    $page = desk22_page("/{$this->order->id}");
    expect([$page['order']['status'], $page['contact'], $page['visitor'], array_filter($page['actions'])])->toBe(['completed', null, null, []])
        ->and((string) json_encode($page))->not->toContain('House 7')->not->toContain((string) $this->user->phone_enc);
    expect(ServiceOrderEvent::query()->where('order_id', $this->order->id)->orderBy('id')->pluck('to_status')->all())->toBe(['requested', 'accepted', 'scheduled', 'in_progress', 'completed']);
    $audit = DB::table('audit_logs')->where('action', 'service_order.visitor_named')->sole();
    expect((string) $audit->after)->not->toContain('Karim');

    PeopleFixtures::web($this->user);
    [, $seen] = PeopleFixtures::page("/app/people/{$this->person->id}/orders/{$this->order->id}");
    expect(array_column($seen['history'], 'status'))->toBe(['requested', 'accepted', 'scheduled', 'in_progress', 'completed'])->and($seen['cancelUrl'])->toBeNull();
});

it('says no with a reason of the list, and all of the money is on its way back', function (): void {
    desk22_press('decline', ['reason' => 'because of her illness'])->assertSessionHasErrors('reason');
    expect($this->order->refresh()->status)->toBe('requested');
    desk22_press('decline', ['reason' => 'too_far'])->assertSessionHasNoErrors();

    expect([$this->order->refresh()->status, $this->order->refund_bp, $this->order->refund_reason])->toBe(['rejected', 10000, 'partner_declined'])
        ->and($this->order->contact_hidden_at)->not->toBeNull()
        ->and(ServiceOrderEvent::query()->where('order_id', $this->order->id)->orderByDesc('id')->value('note'))->toBe('declined_too_far');
    Pay::commitChecks();
    Queue::assertPushed(SettleSaleDebtsJob::class, fn (SettleSaleDebtsJob $job): bool => $job->orderId === $this->order->id);
});

it('changes nothing when somebody was faster, and says so', function (Closure $before, string $step, array $data, string $stays): void {
    $before->call($this);
    desk22_press($step, $data)->assertSessionHasErrors('form');

    expect($this->order->refresh()->status)->toBe($stays);
})->with([
    'a yes after the no of a colleague' => [fn () => desk22_press('decline', ['reason' => 'no_time']), 'accept', [], 'rejected'],
    'a no after the yes of a colleague' => [fn () => desk22_press('accept'), 'decline', ['reason' => 'no_time'], 'accepted'],
    'a sample before the yes' => [fn (): null => null, 'sample', [], 'requested'],
    'done before the sample' => [fn () => desk22_press('accept'), 'complete', [], 'accepted'],
]);

it('refuses a phone that is none', function (): void {
    desk22_press('accept');
    desk22_press('visitor', ['name' => 'Karim', 'phone' => '12'])->assertSessionHasErrors('phone');

    expect($this->order->refresh()->status)->toBe('accepted');
});

it('lets a paused lab finish what it has, and says that nothing new comes', function (): void {
    $this->lab->update(['status' => 'paused']);
    expect(desk22_page()['isPaused'])->toBeTrue();
    desk22_press('accept')->assertSessionHasNoErrors();

    expect($this->order->refresh()->status)->toBe('accepted');
});
