<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Payments\Jobs\SettleSaleDebtsJob;
use App\Modules\Services\Actions\CancelOrder;
use App\Modules\Services\Actions\PlaceLabOrder;
use App\Modules\Services\Jobs\EndUnpaidOrdersJob;
use App\Modules\Services\Models\Partner;
use App\Modules\Services\Models\PartnerService;
use App\Modules\Services\Models\ServiceOrder;
use App\Modules\Services\Models\ServiceOrderEvent;
use App\Modules\Services\Models\ServiceOrderItem;
use App\Modules\Services\Support\LabOrder;
use App\Modules\Services\Support\ServiceProblem;
use App\Modules\Services\Support\VisitTimes;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Support\BookingFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\PayFixtures as Pay;
use Tests\Support\PeopleFixtures;
use Tests\Support\ServiceFixtures as Svc;

uses(RefreshDatabase::class);

/*
 * Ordering tests at a lab, leaving the order, and the order nobody pays (plan-WP-22 decisions 1, 2 and 23). It is noon of 15 January
 * 2027 in Dhaka. After a refusal nothing is left: no order, no line, no audit row.
 */

beforeEach(function (): void {
    $this->clock = Svc::boot();
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->lab = Svc::lab(['upazila_id' => $this->person->upazila_id, 'areas_served' => [$this->person->upazila_id]]);
    $this->tests = PartnerService::factory()->count(2)->sequence(['price_taka' => 400, 'name_en' => 'CBC'], ['price_taka' => 600, 'name_en' => 'Lipid profile'])->create(['partner_id' => $this->lab->id]);
});

/** @param array<string, mixed> $values arguments of LabOrder */
function lab22_wish(array $values = []): LabOrder
{
    return new LabOrder(...[
        'kind' => LabOrder::HOME, 'partnerId' => test()->lab->id, 'serviceIds' => test()->tests->pluck('id')->all(), 'shownTaka' => 1000,
        'upazilaId' => test()->person->upazila_id, 'address' => 'House 7, Road 3, Dhanmondi', 'day' => '2027-01-16', 'window' => '08:00-10:00', ...$values,
    ]);
}

/** @param array<string, mixed> $values */
function lab22_place(array $values = [], ?User $user = null, ?string $personId = null): ServiceOrder
{
    app()->forgetScopedInstances();

    return app(PlaceLabOrder::class)->handle($user ?? test()->user, $personId ?? test()->person->id, lab22_wish($values));
}

function lab22_no(Closure $do): ServiceProblem
{
    $count = static fn (): array => [ServiceOrder::query()->count(), ServiceOrderItem::query()->count(), ServiceOrderEvent::query()->count(),
        DB::table('audit_logs')->where('action', 'like', 'service_order.%')->count()];
    $before = $count();
    try {
        $do();
    } catch (ServiceProblem $problem) {
        expect($count())->toBe($before);

        return $problem;
    }
    test()->fail('it went through');
}

function lab22_cancel(ServiceOrder $order, ?User $user = null): ServiceOrder
{
    app()->forgetScopedInstances();

    return app(CancelOrder::class)->handle($user ?? test()->user, $order->id);
}

it('copies the lines and the price of now, waits half an hour for the payment, and the lab sees nothing yet', function (): void {
    $order = lab22_place();

    expect($order->number)->toMatch('/^SO-2027-\d{6}$/')
        ->and([$order->kind, $order->status, $order->person_id, $order->ordered_by, $order->partner_id])->toBe(['lab_home_collection', 'requested', $this->person->id, $this->user->id, $this->lab->id])
        ->and($order->total_taka)->toBe(1000)->and($order->priced_at)->not->toBeNull()->and($order->sent_at)->toBeNull()->and($order->checkout_id)->toBeNull()
        ->and($order->pay_by?->toIso8601ZuluString())->toBe('2027-01-15T06:30:00Z')
        ->and([$order->wanted_from?->toIso8601ZuluString(), $order->wanted_to?->toIso8601ZuluString()])->toBe(['2027-01-16T02:00:00Z', '2027-01-16T04:00:00Z'])
        ->and($order->address_enc)->toBe('House 7, Road 3, Dhanmondi')
        ->and((string) DB::table('service_orders')->value('address_enc'))->not->toContain('Dhanmondi')
        ->and($order->items->map(fn (ServiceOrderItem $line): array => [$line->name_snapshot, $line->quantity, $line->line_total_taka])->sortBy(0)->values()->all())->toBe([['CBC', 1, 400], ['Lipid profile', 1, 600]])
        ->and(ServiceOrderEvent::query()->sole()->only(['from_status', 'to_status', 'note', 'by_user_id']))->toBe(['from_status' => null, 'to_status' => 'requested', 'note' => 'placed', 'by_user_id' => $this->user->id]);

    $audit = DB::table('audit_logs')->where('action', 'service_order.placed')->sole();
    expect($audit->subject_id)->toBe($order->id)->and((string) $audit->after)->not->toContain('Dhanmondi')->not->toContain('CBC');
});

it('keeps the old price when the lab changes its list afterwards', function (): void {
    $order = lab22_place();
    $this->tests[0]->update(['price_taka' => 900]);

    expect($order->refresh()->total_taka)->toBe(1000)->and((int) $order->items()->sum('line_total_taka'))->toBe(1000);
});

it('needs no address and no time for a visit at the lab', function (): void {
    $order = lab22_place(['kind' => LabOrder::WALK_IN, 'upazilaId' => null, 'address' => null, 'day' => null, 'window' => null]);

    expect([$order->kind, $order->address_enc, $order->upazila_id, $order->wanted_from])->toBe(['lab_walk_in', null, null, null]);
});

it('finds the order of the first tap when the same page is sent twice, and never that of another login', function (): void {
    $form = (string) Str::uuid();
    $first = lab22_place(['formId' => $form]);

    expect(lab22_place(['formId' => $form])->id)->toBe($first->id)->and(ServiceOrder::query()->count())->toBe(1);

    [$other, $person] = BookingFixtures::signedUp();
    expect(lab22_place(['formId' => $form], $other, $person->id)->id)->not->toBe($first->id)->and(ServiceOrder::query()->count())->toBe(2);
});

it('refuses with the reason, and leaves nothing behind', function (Closure $before, array $values, string $code, array $facts = []): void {
    $before->call($this);
    $no = lab22_no(fn () => lab22_place($values));

    expect([$no->problem, $no->status, $no->facts])->toBe([$code, 409, $facts])->and($no->words())->not->toStartWith('service_errors.');
})->with([
    'the price is another one now' => [fn () => $this->tests[0]->update(['price_taka' => 450]), [], 'price_changed', ['total_taka' => 1050]],
    'the page showed too little' => [fn (): null => null, ['shownTaka' => 1], 'price_changed', ['total_taka' => 1000]],
    'the lab is paused' => [fn () => $this->lab->update(['status' => 'paused']), [], 'lab_gone'],
    'the lab does not come here' => [fn () => $this->lab->update(['areas_served' => []]), [], 'lab_gone'],
    'it is a pharmacy' => [function (): void {
        $this->lab = Partner::factory()->kind('pharmacy')->create(['areas_served' => [$this->person->upazila_id]]);
    }, [], 'lab_gone'],
    'a test left the list' => [fn () => $this->tests[1]->update(['is_active' => false]), [], 'tests_gone'],
    'a test of another lab' => [function (): void {
        $this->tests[1] = PartnerService::factory()->create();
    }, [], 'tests_gone'],
    'the part of the day has begun' => [fn (): null => null, ['day' => '2027-01-15', 'window' => '10:00-12:00'], 'window_gone'],
    'too far ahead' => [fn (): null => null, ['day' => '2027-01-30'], 'window_gone'],
    'a time nobody offers' => [fn (): null => null, ['window' => '03:00-04:00'], 'window_gone'],
    'ordering at home is closed' => [fn () => Pay::set('services.enabled_kinds', ['lab_walk_in']), [], 'kind_closed'],
]);

it('refuses while the terms of today are not agreed to', function (): void {
    FlowsFixtures::consent($this->user, $this->person->id, 'withdrawn');

    expect(lab22_no(fn () => lab22_place())->problem)->toBe('consent_due');
});

it('offers no part of the day that begins before the order can be paid', function (): void {
    $this->clock->set('2027-01-15 09:40:00');
    expect(array_column(app(VisitTimes::class)->offered(), 'day'))->not->toContain('2027-01-15');

    $this->clock->set('2027-01-15 09:30:00');
    expect(app(VisitTimes::class)->offered()[0])->toMatchArray(['day' => '2027-01-15'])->and(app(VisitTimes::class)->offered()[0]['windows'])->toHaveCount(1);
});

it('orders for a child and for somebody who gave the scope, and for nobody else', function (): void {
    $child = BookingFixtures::child($this->person);
    PeopleFixtures::sync($this->person);
    expect(lab22_place(personId: $child->id)->person_id)->toBe($child->id);

    $helper = BookingFixtures::caregiver($this->person, ['bookings']);
    expect(lab22_place(user: $helper)->ordered_by)->toBe($helper->id);

    $reader = BookingFixtures::caregiver($this->person, ['payments']);
    [$stranger] = BookingFixtures::signedUp();
    expect(fn () => lab22_place(user: $reader))->toThrow(NotFoundHttpException::class)
        ->and(fn () => lab22_place(user: $stranger))->toThrow(NotFoundHttpException::class);
});

it('cancels an order that is not paid: nothing goes back, and a second tap changes nothing', function (): void {
    $order = lab22_cancel(lab22_place());

    expect([$order->status, $order->refund_bp])->toBe(['cancelled', null]);
    lab22_cancel($order);
    expect(ServiceOrderEvent::query()->where('order_id', $order->id)->pluck('note')->sort()->values()->all())->toBe(['cancelled_by_patient', 'placed']);
});

it('gives all of the money back until the partner has begun', function (): void {
    $order = lab22_place();
    Svc::paid($this->user, $order->id, 1000);
    Queue::assertNotPushed(SettleSaleDebtsJob::class);
    ServiceOrder::query()->whereKey($order->id)->update(['status' => 'accepted']);
    $order = lab22_cancel($order);
    Pay::commitChecks();

    expect([$order->status, $order->refund_bp, $order->refund_reason])->toBe(['cancelled', 10000, 'order_cancelled'])->and($order->refund_decided_at)->not->toBeNull();
    Queue::assertPushed(SettleSaleDebtsJob::class, fn (SettleSaleDebtsJob $job): bool => $job->orderId === $order->id);
});

it('cancels nothing by itself once the partner has begun, or said yes when the setting is stricter', function (): void {
    $order = lab22_place();
    Svc::paid($this->user, $order->id, 1000);
    ServiceOrder::query()->whereKey($order->id)->update(['status' => 'accepted']);
    Pay::set('services.free_cancel_until', 'partner_yes');
    expect(lab22_no(fn () => lab22_cancel($order))->problem)->toBe('too_late_to_cancel');

    Pay::set('services.free_cancel_until', 'partner_started');
    ServiceOrder::query()->whereKey($order->id)->update(['status' => 'in_progress']);
    expect(lab22_no(fn () => lab22_cancel($order))->problem)->toBe('too_late_to_cancel')->and($order->refresh()->status)->toBe('in_progress');
});

it('lets nobody else cancel', function (): void {
    $order = lab22_place();
    [$stranger] = BookingFixtures::signedUp();
    $reader = BookingFixtures::caregiver($this->person, ['payments']);

    expect(fn () => lab22_cancel($order, $stranger))->toThrow(NotFoundHttpException::class)
        ->and(fn () => lab22_cancel($order, $reader))->toThrow(NotFoundHttpException::class)
        ->and($order->refresh()->status)->toBe('requested');
});

it('ends an order whose time to pay is over, and no other one', function (): void {
    $late = lab22_place();
    $paid = lab22_place();
    Svc::paid($this->user, $paid->id, 1000);
    $this->clock->set('2027-01-15 06:20:00');
    $fresh = lab22_place();
    $this->clock->set('2027-01-15 06:30:00');
    app()->call([new EndUnpaidOrdersJob, 'handle']);

    expect([$late->refresh()->status, $paid->refresh()->status, $fresh->refresh()->status])->toBe(['cancelled', 'requested', 'requested'])
        ->and(ServiceOrderEvent::query()->where('order_id', $late->id)->orderByDesc('at')->value('note'))->toBe('not_paid');
});
