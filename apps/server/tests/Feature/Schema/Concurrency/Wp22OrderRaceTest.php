<?php

declare(strict_types=1);

use App\Core\Auth\Contracts\PermissionLookup;
use App\Core\Http\ETag;
use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Services\Actions\CancelOrder;
use App\Modules\Services\Actions\Office\SetPartnerStatus;
use App\Modules\Services\Actions\Partner\AnswerOrder;
use App\Modules\Services\Actions\PlaceLabOrder;
use App\Modules\Services\Jobs\EndUnpaidOrdersJob;
use App\Modules\Services\Jobs\SilentPartnersJob;
use App\Modules\Services\Models\PartnerService;
use App\Modules\Services\Models\ServiceOrder;
use App\Modules\Services\Support\LabOrder;
use App\Modules\Services\Support\ServicePermissions;
use App\Modules\Services\Support\ServiceProblem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\BookingFixtures;
use Tests\Support\FactorsFixtures;
use Tests\Support\OfficeFixtures;
use Tests\Support\PayFixtures as Pay;
use Tests\Support\RacePair;
use Tests\Support\ServiceFixtures as Svc;

/*
 * What two people do at once with one order (plan-WP-22 "Lock order"): two connections that commit, at READ COMMITTED and at REPEATABLE
 * READ. The first one wins, and the other one hears how it stands; nothing ends twice and no money goes back twice.
 */

beforeEach(function (): void {
    $this->clock = TestClock::install('2027-01-15 06:00:00');
    Queue::fake();
    $this->pair = new RacePair;
    [$this->user, $this->person, $this->lab, $this->desk] = $this->pair->committed(function (): array {
        BookingFixtures::shop();
        Pay::books();
        [$user, $person] = BookingFixtures::signedUp();
        $lab = Svc::lab(['upazila_id' => $person->upazila_id, 'areas_served' => [$person->upazila_id]]);

        return [$user, $person, $lab, Svc::partnerLogin($lab)];
    });
    $said = function (Closure $do): string {
        app()->forgetScopedInstances();
        try {
            return $do()->status;
        } catch (ServiceProblem $problem) {
            return $problem->problem;
        }
    };
    $this->accept = fn (string $id): Closure => fn (): string => $said(fn (): ServiceOrder => app(AnswerOrder::class)->accept($this->desk, $id));
    $this->decline = fn (string $id): Closure => fn (): string => $said(fn (): ServiceOrder => app(AnswerOrder::class)->decline($this->desk, $id, 'no_time'));
    $this->cancel = fn (string $id): Closure => fn (): string => $said(fn (): ServiceOrder => app(CancelOrder::class)->handle($this->user, $id));
    $this->end = fn (string $id): array => $this->pair->on(function () use ($id): array {
        $order = ServiceOrder::query()->findOrFail($id);

        return [$order->status, $order->refund_bp, $order->refund_reason, DB::table('service_order_events')->where('order_id', $id)->whereIn('to_status', ['cancelled', 'rejected'])->count()];
    });
});

afterEach(function (): void {
    $this->pair->on(fn () => DB::table('ledger_balances')->delete());
    $this->pair->down();
});

it('two people of one lab press yes and no: the first one counts', function (string $level, bool $yesFirst): void {
    $id = $this->pair->on(fn (): string => Svc::sent($this->user, $this->person->id, $this->lab)->id);
    [$first, $second] = $yesFirst ? [($this->accept)($id), ($this->decline)($id)] : [($this->decline)($id), ($this->accept)($id)];

    expect($this->pair->raceThenAgain($level, $first, $second))->toBe(['waited' => true, 'value' => 'changed_meanwhile', 'error' => null])
        ->and(($this->end)($id))->toBe($yesFirst ? ['accepted', null, null, 0] : ['rejected', 10000, 'partner_declined', 1]);
})->with(RacePair::LEVELS)->with(['yes first' => true, 'no first' => false]);

it('the patient cancels while the lab says no: the money goes back once', function (string $level, bool $patientFirst): void {
    $id = $this->pair->on(fn (): string => Svc::sent($this->user, $this->person->id, $this->lab)->id);
    [$first, $second] = $patientFirst ? [($this->cancel)($id), ($this->decline)($id)] : [($this->decline)($id), ($this->cancel)($id)];

    expect($this->pair->raceThenAgain($level, $first, $second))->toBe(['waited' => true, 'value' => $patientFirst ? 'changed_meanwhile' : 'over', 'error' => null])
        ->and(($this->end)($id))->toBe($patientFirst ? ['cancelled', 10000, 'order_cancelled', 1] : ['rejected', 10000, 'partner_declined', 1]);
})->with(RacePair::LEVELS)->with(['patient first' => true, 'lab first' => false]);

it('the money comes while the time to pay runs out: it is paid, or it goes back whole', function (string $level, bool $paidFirst): void {
    [$id, $payment] = $this->pair->on(function (): array {
        $order = Svc::unpaid($this->user, $this->person->id, 1000, $this->lab);
        $payment = (string) Svc::start($this->user, $order->id, 1000)->paymentId;
        Pay::press($payment);

        return [$order->id, $payment];
    });
    $this->clock->set('2027-01-15 06:30:00');
    $pays = static fn (): string => Pay::check($payment)->status;
    $ends = static function (): string {
        app()->call([new EndUnpaidOrdersJob, 'handle']);

        return 'ran';
    };
    $answer = $paidFirst ? $this->pair->raceThenAgain($level, $pays, $ends) : $this->pair->raceThenAgain($level, $ends, $pays);

    expect($answer['error'])->toBeNull()->and(($this->end)($id)[0])->toBe($paidFirst ? 'requested' : 'cancelled')
        ->and($this->pair->on(fn (): array => array_column(Pay::refunds(), 0)))->toBe($paidFirst ? [] : ['hold_expired_paid']);
})->with(RacePair::LEVELS)->with(['paid first' => true, 'over first' => false]);

it('a late yes meets the end of the time to answer: the first one counts', function (string $level, bool $yesFirst): void {
    $id = $this->pair->on(fn (): string => Svc::sent($this->user, $this->person->id, $this->lab)->id);
    $this->clock->set('2027-01-16 06:00:00');
    $ends = static function (): string {
        app()->forgetScopedInstances();
        app()->call([new SilentPartnersJob, 'handle']);

        return 'ran';
    };
    $answer = $yesFirst ? $this->pair->raceThenAgain($level, ($this->accept)($id), $ends) : $this->pair->raceThenAgain($level, $ends, ($this->accept)($id));

    expect($answer)->toBe(['waited' => true, 'value' => $yesFirst ? 'ran' : 'changed_meanwhile', 'error' => null])
        ->and(($this->end)($id))->toBe($yesFirst ? ['accepted', null, null, 0] : ['cancelled', 10000, 'partner_silent', 1]);
})->with(RacePair::LEVELS)->with(['yes first' => true, 'over first' => false]);

it('one page is sent twice at the same moment: one order', function (string $level): void {
    $test = $this->pair->committed(fn (): PartnerService => PartnerService::factory()->create(['partner_id' => $this->lab->id, 'price_taka' => 400]));
    $places = function () use ($test): string {
        app()->forgetScopedInstances();

        return app(PlaceLabOrder::class)->handle($this->user, $this->person->id, new LabOrder(LabOrder::WALK_IN, $this->lab->id, [$test->id], 400, formId: '01981111-1111-7111-8111-111111111111'))->id;
    };
    $answer = $this->pair->raceThenAgain($level, $places, $places);

    expect($answer['error'])->toBeNull()->and($this->pair->on(fn (): array => ServiceOrder::query()->pluck('id')->all()))->toBe([$answer['value']]);
})->with(RacePair::LEVELS);

it('an order is placed while the office ends the lab: one of them hears of the other', function (string $level, bool $orderFirst): void {
    // Rights are not what is raced, and this database holds no roles.
    app()->bind(PermissionLookup::class, fn (): PermissionLookup => new class implements PermissionLookup
    {
        public function permissionsFor(User $user): array
        {
            return [ServicePermissions::PARTNERS];
        }
    });
    [$test, $admin] = $this->pair->committed(fn (): array => [PartnerService::factory()->create(['partner_id' => $this->lab->id, 'price_taka' => 400]), OfficeFixtures::office(['OPS'], 'Omar Office')]);
    $said = static function (Closure $do): string {
        app()->forgetScopedInstances();
        try {
            return $do();
        } catch (ServiceProblem $problem) {
            return $problem->problem;
        }
    };
    $places = fn (): string => $said(fn (): string => app(PlaceLabOrder::class)->handle($this->user, $this->person->id, new LabOrder(LabOrder::WALK_IN, $this->lab->id, [$test->id], 400))->status);
    $ends = fn (): string => $said(function () use ($admin): string {
        FactorsFixtures::actWithStepUp($admin);
        app(SetPartnerStatus::class)->end($admin, $this->lab->id, 'They close their doors.', ETag::forModel($this->lab));

        return 'ended';
    });
    $answer = $orderFirst ? $this->pair->raceThenAgain($level, $places, $ends) : $this->pair->raceThenAgain($level, $ends, $places);

    expect($answer)->toBe(['waited' => true, 'value' => $orderFirst ? 'orders_open' : 'lab_gone', 'error' => null])
        ->and($this->pair->on(fn (): array => [DB::table('partners')->where('id', $this->lab->id)->value('status'), ServiceOrder::query()->count()]))->toBe($orderFirst ? ['active', 1] : ['ended', 0]);
})->with(RacePair::LEVELS)->with(['order first' => true, 'end first' => false]);
