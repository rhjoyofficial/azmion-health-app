<?php

declare(strict_types=1);

use App\Core\Audit\AuditContext;
use App\Core\Http\ETag;
use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Booking\Models\Booking;
use App\Modules\Calls\Models\Consult;
use App\Modules\Doctors\Models\Slot;
use App\Modules\Foundation\Models\DeviceSession;
use App\Modules\Prescriptions\Actions\CancelPrescription;
use App\Modules\Prescriptions\Actions\Drafts\PreviewPrescription;
use App\Modules\Prescriptions\Actions\Drafts\SaveDraft;
use App\Modules\Prescriptions\Actions\SignPrescription;
use App\Modules\Prescriptions\Models\Prescription;
use App\Modules\Services\Actions\Partner\OfferPrice;
use App\Modules\Services\Actions\Partner\WorkOnOrder;
use App\Modules\Services\Actions\SendToPharmacy;
use App\Modules\Services\Actions\StopOrdersOfPaper;
use App\Modules\Services\Models\ServiceOrder;
use App\Modules\Services\Support\OfferLine;
use App\Modules\Services\Support\ServiceProblem;
use Database\Factories\Prescriptions\IngredientFactory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\PayFixtures as Pay;
use Tests\Support\PharmacyFixtures as Rx;
use Tests\Support\RacePair;
use Tests\Support\RxFixtures;
use Tests\Support\ServiceFixtures as Svc;

/*
 * Medicines at a pharmacy, two at once (plan-WP-22 "Lock order"): the person, the doctor, the pharmacy and our own round. Two connections
 * that commit, at READ COMMITTED and at REPEATABLE READ. The jobs are held back, so each test says itself when the round runs.
 */

beforeEach(function (): void {
    Queue::fake();
    $this->pair = new RacePair;
    $this->clock = TestClock::install(RxFixtures::databaseNow());
    [$this->user, $this->person, $this->doctor, $this->device, $consult, $medicine] = $this->pair->committed(function (): array {
        BookingFixtures::shop();
        Pay::books();
        Svc::setting('services.enabled_kinds', ['lab_walk_in', 'medicine']);
        RxFixtures::rules(['paracetamol']);
        IngredientFactory::named('paracetamol');
        [$user, $person] = BookingFixtures::signedUp();
        $doctorId = CalendarFixtures::doctor();
        $booking = Booking::factory()->create(['person_id' => $person->id, 'slot_id' => Slot::factory()->create(['doctor_id' => $doctorId])->id]);
        $consult = Consult::factory()->inProgress()->create(['booking_id' => $booking->id, 'video_seconds' => 600]);
        $consult->update(['status' => 'ended', 'ended_at' => $this->clock->now(), 'service_outcome' => 'enough']);
        RxFixtures::ticked($consult);
        $doctor = User::query()->findOrFail(DB::table('doctors')->where('id', $doctorId)->value('user_id'));

        return [$user, $person, $doctor, (string) DeviceSession::factory()->create(['user_id' => $doctor->id])->getKey(), $consult->id, RxFixtures::lineInput()['medicineId']];
    });
    $this->clock->advance('1 second');
    $this->asDoctor = function (): void {
        app()->forgetScopedInstances();
        auth()->setUser($this->doctor);
        app(AuditContext::class)->setDeviceSessionId($this->device);
    };
    $version = $this->pair->committed(function () use ($consult, $medicine): string {
        ($this->asDoctor)();
        $draft = RxFixtures::draftInput([RxFixtures::lineInput(over: ['medicineId' => $medicine])]);
        unset($draft['version']);

        return (string) ETag::of('prescription_versions', app(SaveDraft::class)->handle($this->doctor, $consult, $draft, null)->version->id);
    });
    $hash = $this->pair->committed(fn (): string => app(PreviewPrescription::class)->handle($this->doctor, $consult, $version)->wordsHash);
    $this->paper = $this->pair->committed(function () use ($consult, $hash): Prescription {
        $id = Prescription::query()->where('consult_id', $consult)->sole()->id;
        app(SignPrescription::class)->handle($this->doctor, $id, $hash);

        return Prescription::query()->findOrFail($id);
    });
    [$this->pharmacy, $this->desk] = $this->pair->committed(function (): array {
        $pharmacy = Rx::pharmacy($this->person);

        return [$pharmacy, Svc::partnerLogin($pharmacy)];
    });

    $said = static function (Closure $do): string {
        app()->forgetScopedInstances();
        try {
            return $do()->status;
        } catch (ServiceProblem $problem) {
            return $problem->problem;
        }
    };
    $wish = $this->pair->on(fn () => Rx::wish($this->paper, $this->pharmacy));
    $this->send = fn (): string => $said(fn (): ServiceOrder => app(SendToPharmacy::class)->handle($this->user, $this->paper->id, $wish));
    $this->offer = fn (string $id, int $taka): Closure => fn (): string => $said(fn (): ServiceOrder => app(OfferPrice::class)->handle($this->desk, $id,
        [Rx::lines(ServiceOrder::query()->findOrFail($id))[0] => new OfferLine(true, 10, $taka)]));
    $this->work = fn (string $id, string $step): Closure => fn (): string => $said(fn (): ServiceOrder => app(WorkOnOrder::class)->{$step}($this->desk, $id));
    $this->cancel = function (): string {
        ($this->asDoctor)();
        app(CancelPrescription::class)->byDoctor($this->doctor, $this->paper->id, 'She must not take it any more');

        return 'cancelled';
    };
    $this->round = function (): string {
        app()->forgetScopedInstances();
        app(StopOrdersOfPaper::class)->ofVersion((string) $this->paper->current_version_id);

        return 'ran';
    };
    /** Paid at a pharmacy, up to this step. */
    $this->ordered = function (?string $step = null): string {
        return $this->pair->on(function () use ($step): string {
            ($this->send)();
            $id = ServiceOrder::query()->sole()->id;
            ($this->offer)($id, 120)();
            Svc::paid($this->user, $id, 120);
            foreach ($step === null ? [] : [$step] as $one) {
                app()->forgetScopedInstances();
                app(WorkOnOrder::class)->{$one}($this->desk, $id);
            }

            return $id;
        });
    };
    $this->now = fn (): array => $this->pair->on(function (): array {
        $order = ServiceOrder::query()->sole();

        return [$order->status, $order->step, $order->refund_bp, $order->call_due_at !== null];
    });
});

afterEach(function (): void {
    $this->pair->on(fn () => DB::table('ledger_balances')->delete());
    $this->pair->down();
});

it('one paper is sent from two windows: one order', function (string $level): void {
    expect($this->pair->raceThenAgain($level, $this->send, $this->send))->toBe(['waited' => true, 'value' => 'already_sent', 'error' => null])
        ->and($this->pair->on(fn (): array => [ServiceOrder::query()->count(), DB::table('prescription_shares')->where('partner_id', $this->pharmacy->id)->count()]))->toBe([1, 1]);
})->with(RacePair::LEVELS);

it('the doctor cancels while it is sent: nothing goes, or the round ends it', function (string $level, bool $sentFirst): void {
    $answer = $sentFirst ? $this->pair->raceThenAgain($level, $this->send, $this->cancel) : $this->pair->raceThenAgain($level, $this->cancel, $this->send);
    expect($answer)->toBe(['waited' => true, 'value' => $sentFirst ? 'cancelled' : 'paper_changed', 'error' => null]);

    $this->pair->on($this->round);
    expect($this->pair->on(fn (): array => ServiceOrder::query()->pluck('status')->all()))->toBe($sentFirst ? ['cancelled'] : []);
})->with(RacePair::LEVELS)->with(['sent first' => true, 'cancelled first' => false]);

it('two people of the pharmacy name a price: the first one stands', function (string $level): void {
    $id = $this->pair->on(function (): string {
        ($this->send)();

        return ServiceOrder::query()->sole()->id;
    });

    expect($this->pair->raceThenAgain($level, ($this->offer)($id, 120), ($this->offer)($id, 500)))->toBe(['waited' => true, 'value' => 'changed_meanwhile', 'error' => null])
        ->and($this->pair->on(fn (): int => ServiceOrder::query()->sole()->total_taka))->toBe(120);
})->with(RacePair::LEVELS);

it('the parcel leaves while the round stops it: it ends whole, or somebody phones', function (string $level, bool $leftFirst): void {
    $id = ($this->ordered)('packed');
    // The pharmacy read the paper a moment before the doctor cancelled it.
    $leaves = function () use ($id): string {
        app()->forgetScopedInstances();
        try {
            return app(WorkOnOrder::class)->onTheWay($this->desk, $id)->status;
        } catch (ServiceProblem $problem) {
            return $problem->problem;
        }
    };
    if ($leftFirst) {
        $answer = $this->pair->raceThenAgain($level, $leaves, $this->cancel);
        expect($answer['error'])->toBeNull();
        $this->pair->on($this->round);
        expect(($this->now)())->toBe(['in_progress', 'on_the_way', null, true]);
    } else {
        $this->pair->committed($this->cancel);
        expect($this->pair->raceThenAgain($level, $this->round, $leaves))->toBe(['waited' => true, 'value' => 'changed_meanwhile', 'error' => null])
            ->and(($this->now)())->toBe(['cancelled', 'packed', 10000, false]);
    }
})->with(RacePair::LEVELS)->with(['left first' => true, 'stopped first' => false]);
