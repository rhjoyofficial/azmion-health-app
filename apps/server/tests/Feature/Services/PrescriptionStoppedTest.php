<?php

declare(strict_types=1);

use App\Modules\Services\Actions\Partner\OfferPrice;
use App\Modules\Services\Actions\Partner\WorkOnOrder;
use App\Modules\Services\Jobs\StopOrdersOfEndedPapersJob;
use App\Modules\Services\Models\ServiceOrder;
use App\Modules\Services\Support\OrderPurpose;
use App\Modules\Services\Support\ServiceProblem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Support\BookingFixtures;
use Tests\Support\OfficeFixtures;
use Tests\Support\PayFixtures as Pay;
use Tests\Support\PeopleFixtures;
use Tests\Support\PharmacyFixtures as Rx;
use Tests\Support\RefundFixtures as Back;
use Tests\Support\RxFixtures;
use Tests\Support\ServiceFixtures as Svc;

uses(RefreshDatabase::class);

/*
 * The doctor cancels or changes a prescription whose medicines are ordered (plan-WP-22 decision 6): what has not left the pharmacy ends with
 * all of the money back, and about a parcel on its way our office phones.
 */

beforeEach(function (): void {
    $this->clock = Rx::boot();
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->pharmacy = Rx::pharmacy($this->person);
    $this->desk = Svc::partnerLogin($this->pharmacy);
    [$this->paper, $this->doctor] = Rx::paper($this->person);
});

afterEach(function (): void {
    Pay::commitChecks();
});

/** @return list<string|null> */
function stopped22_notes(ServiceOrder $order): array
{
    return array_values($order->events()->orderBy('at')->orderBy('id')->pluck('note')->filter()->all());
}

it('ends an order that has not left the pharmacy, and all of the money goes back', function (bool $isPacked): void {
    $order = Rx::paid($this->user, $this->desk, $this->paper, $this->pharmacy);
    if ($isPacked) {
        app(WorkOnOrder::class)->packed($this->desk, $order->id);
    }
    Rx::cancelled($this->doctor, $this->paper);

    $order->refresh();
    expect([$order->status, $order->refund_bp, $order->refund_reason])->toBe(['cancelled', 10000, 'prescription_stopped'])
        ->and(stopped22_notes($order))->toContain('prescription_stopped')->and($order->contact_hidden_at)->not->toBeNull();
})->with(['paid' => false, 'packed' => true]);

it('ends an order without a price or without a payment, and no money is owed', function (bool $isPriced): void {
    $order = Rx::sent($this->user, $this->paper, $this->pharmacy);
    if ($isPriced) {
        Rx::priced($this->desk, $order);
    }
    Rx::cancelled($this->doctor, $this->paper);

    expect([$order->refresh()->status, $order->refund_bp])->toBe(['cancelled', null]);
})->with(['waits for the price' => false, 'waits for the payment' => true]);

it('stops with a change of the doctor as well', function (): void {
    $order = Rx::paid($this->user, $this->desk, $this->paper, $this->pharmacy);
    RxFixtures::freshLogin($this->doctor);
    $changed = RxFixtures::post("/console/prescriptions/{$this->paper->id}/change", ['reason' => 'The dose was too high'])->assertCreated();
    expect($order->refresh()->status)->toBe('accepted');
    $consult = $this->paper->refresh()->consult_id;
    $version = test()->getJson("/console/consults/{$consult}/prescription")->assertOk()->json('draft.version');
    $saved = test()->putJson("/console/consults/{$consult}/prescription", RxFixtures::draftInput([RxFixtures::lineInput()], $version))->assertOk();
    $hash = test()->postJson("/console/consults/{$consult}/prescription/preview", ['version' => $saved->json('version')])->assertOk()->json('wordsHash');
    RxFixtures::post("/console/prescriptions/{$this->paper->id}/sign", ['wordsHash' => $hash])->assertOk();
    Pay::commitChecks();

    expect($changed->status())->toBe(201)->and([$order->refresh()->status, $order->refund_reason])->toBe(['cancelled', 'prescription_stopped']);
});

it('asks the office to phone about a parcel that is on its way, once', function (): void {
    $order = Rx::paid($this->user, $this->desk, $this->paper, $this->pharmacy);
    app(WorkOnOrder::class)->packed($this->desk, $order->id);
    app(WorkOnOrder::class)->onTheWay($this->desk, $order->id);
    Rx::cancelled($this->doctor, $this->paper);
    app()->call([new StopOrdersOfEndedPapersJob, 'handle']);
    expect([$order->refresh()->status, $order->call_due_at === null])->toBe(['in_progress', false])
        ->and(array_count_values(stopped22_notes($order))['paper_changed_on_the_way'])->toBe(1);

    Back::signIn(OfficeFixtures::office(['OPS'], 'Omar Office'));
    [, $list] = PeopleFixtures::page('/admin/service-orders?filter[state]=call');
    expect([$list['toCall'], array_column($list['orders']['data'], 'id')])->toBe([1, [$order->id]]);
    [, $page] = PeopleFixtures::page("/admin/service-orders/{$order->id}");
    OfficeFixtures::post($page['details']['handledUrl'], [], "/admin/service-orders/{$order->id}")->assertRedirect("/admin/service-orders/{$order->id}");
    expect($order->refresh()->call_due_at)->toBeNull();

    // It is not asked for again, and the pharmacy can still finish the order.
    app()->call([new StopOrdersOfEndedPapersJob, 'handle']);
    expect($order->refresh()->call_due_at)->toBeNull();
    app()->forgetScopedInstances();
    app(WorkOnOrder::class)->complete($this->desk, $order->id);
    expect($order->refresh()->status)->toBe('completed');
});

it('finds with the round what was not heard, and lets nothing go out before that', function (): void {
    $priced = Rx::sent($this->user, $this->paper, $this->pharmacy);
    [$second, $doctor] = Rx::paper($this->person, isSecond: true);
    $paid = Rx::paid($this->user, $this->desk, $second, $this->pharmacy);
    // The job is lost on its way.
    Queue::fake([StopOrdersOfEndedPapersJob::class]);
    Rx::cancelled($this->doctor, $this->paper);
    Rx::cancelled($doctor, $second);
    Queue::assertPushed(StopOrdersOfEndedPapersJob::class, 2);
    $said = function (Closure $do): string {
        try {
            return $do()->status;
        } catch (ServiceProblem $problem) {
            return $problem->problem;
        }
    };
    expect($said(fn () => app(OfferPrice::class)->handle($this->desk, $priced->id, Rx::answers($priced))))->toBe('paper_stopped')
        ->and($said(fn () => app(WorkOnOrder::class)->packed($this->desk, $paid->id)))->toBe('paper_stopped');

    app()->call([new StopOrdersOfEndedPapersJob, 'handle']);
    expect([$priced->refresh()->status, $paid->refresh()->status, $paid->refund_bp])->toBe(['cancelled', 'cancelled', 10000]);
});

it('takes no payment for a prescription that has ended', function (): void {
    $order = Rx::priced($this->desk, Rx::sent($this->user, $this->paper, $this->pharmacy));
    expect(app(OrderPurpose::class)->facts($order->id)->wanted)->toBeTrue();
    Queue::fake([StopOrdersOfEndedPapersJob::class]);
    Rx::cancelled($this->doctor, $this->paper);

    expect(app(OrderPurpose::class)->facts($order->id)->wanted)->toBeFalse();
});

it('leaves the orders of other prescriptions alone', function (): void {
    [$second] = Rx::paper($this->person, isSecond: true);
    $order = Rx::paid($this->user, $this->desk, $second, $this->pharmacy);
    Rx::cancelled($this->doctor, $this->paper);
    app()->call([new StopOrdersOfEndedPapersJob, 'handle']);

    expect($order->refresh()->status)->toBe('accepted');
});
