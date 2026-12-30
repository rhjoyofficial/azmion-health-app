<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Doctors\Models\DutyShift;
use App\Modules\Foundation\Models\DeviceSession;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Payments\Actions\Payouts\ItemFailed;
use App\Modules\Payments\Actions\Payouts\PayItem;
use App\Modules\Payments\Actions\Withdrawals\DecideWithdrawal;
use App\Modules\Payments\Models\DoctorEarning;
use App\Modules\Payments\Models\WithdrawalRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\Support\AccessFixtures;
use Tests\Support\BookingFixtures;
use Tests\Support\DoctorMoneyFixtures as Earn;
use Tests\Support\DoctorMoneyPagesContract;
use Tests\Support\FlowsFixtures;
use Tests\Support\IndexPlan;
use Tests\Support\PaperFixtures;
use Tests\Support\PayFixtures as Pay;
use Tests\Support\SettingsFixtures;

/*
 * The page about the own money (plan-WP-13 decisions 37 and 38, FR-DPT-05): sums, the way to withdraw, and the paper of each payment. It never
 * says which consult waits: the money would tell a doctor who complained.
 */

beforeEach(function (): void {
    $this->clock = Pay::boot();
    Queue::fake();
    $this->finance = AccessFixtures::staff(['FIN']);
    $this->second = AccessFixtures::staff(['FIN', 'ADM']);
    $this->doctor = Earn::doctor(5000);
    $this->login = Earn::working($this->doctor);
    $this->open = function (User $login, bool $hasStepUp = true): void {
        app('auth')->forgetGuards();
        $session = FlowsFixtures::webSession($login, Surface::Console);
        DeviceSession::query()->where('user_id', $login->id)->update(['step_up_at' => $hasStepUp ? Carbon::now() : null]);
        $this->actingAs($login)->withSession($session);
    };
    $this->page = function (string $address = '/console/earnings'): TestResponse {
        app()->forgetScopedInstances();

        return $this->withHeaders(SettingsFixtures::inertia())->get($address);
    };
    $this->props = fn (): array => ($this->page)()->assertOk()->json('props');
    ($this->open)($this->login);
});

it('shows a doctor the sums of the own money, never cached, and nothing of a consult', function (): void {
    Earn::ask($this->doctor, 2000);
    $answer = ($this->page)()->assertOk();
    $props = $answer->json('props');

    expect($answer->json('component'))->toBe('console/earnings/index')->and($answer->json('encryptHistory'))->toBeTrue()
        ->and((string) $answer->headers->get('Cache-Control'))->toContain('no-store')
        ->and(DoctorMoneyPagesContract::mismatches('console/earnings/index', $props))->toBe([])
        ->and($props)->toMatchArray(['readyTaka' => 5000, 'waitingTaka' => 0, 'inPayoutTaka' => 0, 'paidTaka' => 0, 'minimumTaka' => 1000, 'missingTaka' => 0, 'hasOpenRequest' => true,
            'withdrawUrl' => null, 'account' => ['method' => 'bank', 'provider' => 'City Bank', 'last4' => '0123']])
        ->and($props['withdrawals']['data'])->toHaveCount(1)->and($props['withdrawals']['data'][0])->toMatchArray(['amountTaka' => 2000, 'state' => 'requested', 'statementUrl' => null])
        ->and($answer->getContent())->not->toContain(Earn::NUMBER);
});

it('counts a share that waits, and names neither the consult nor its patient', function (): void {
    [$user, $person] = BookingFixtures::signedUp();
    $booking = Pay::booked($user, $person->id, BookingFixtures::slot($this->doctor, '2027-01-17 09:00'));
    Pay::paid($user, $booking->id);
    ($this->open)($this->login);
    $answer = ($this->page)()->assertOk();

    expect($answer->json('props.waitingTaka'))->toBe(400)->and($answer->json('props.readyTaka'))->toBe(5000)
        ->and($answer->getContent())->not->toContain($booking->id)->not->toContain($person->id);
});

it('says below zero what a refund took, and how much is missing until the next withdrawal', function (): void {
    Earn::ready($this->doctor, -5300);

    expect(($this->props)())->toMatchArray(['readyTaka' => -300, 'missingTaka' => 1300, 'withdrawUrl' => null]);
});

it('takes a request and takes it back', function (): void {
    $this->postJson('/console/earnings/withdrawals', ['amount_taka' => 2000])->assertRedirect('/console/earnings');
    $request = WithdrawalRequest::query()->sole();
    expect($request->only(['doctor_id', 'amount_taka', 'status']))->toBe(['doctor_id' => $this->doctor, 'amount_taka' => 2000, 'status' => 'requested']);

    app()->forgetScopedInstances();
    $this->postJson("/console/earnings/withdrawals/{$request->id}/cancel")->assertRedirect('/console/earnings');
    expect($request->refresh()->status)->toBe('cancelled');
});

it('refuses a sum that is not there, on its field', function (mixed $sum): void {
    $this->postJson('/console/earnings/withdrawals', ['amount_taka' => $sum])->assertUnprocessable()->assertJsonValidationErrors('amount_taka');
    expect(WithdrawalRequest::query()->exists())->toBeFalse();
})->with([[5001], [0], [-5], ['1e3'], [null], [12.5]]);

it('asks for the second step before every write', function (string $method, string $address): void {
    ($this->open)($this->login, false);

    $this->{$method}($address, ['amount_taka' => 1000])->assertForbidden()->assertJsonPath('code', 'step_up_required');
    expect(WithdrawalRequest::query()->exists())->toBeFalse();
})->with([['postJson', '/console/earnings/withdrawals'], ['postJson', '/console/earnings/withdrawals/0194b3a0-0000-7000-8000-0000000000aa/cancel'], ['putJson', '/console/earnings/account']]);

it('is closed to staff, to patients and to a login that is no doctor', function (): void {
    foreach ([$this->finance, BookingFixtures::signedUp()[0], User::factory()->kind('doctor')->create()] as $login) {
        ($this->open)($login);
        expect(($this->page)()->status())->toBeIn([302, 303, 403, 404, 409]);
    }
});

it('does not take back the request of another doctor', function (): void {
    $other = Earn::ask(Earn::doctor(3000), 1000);

    $this->postJson("/console/earnings/withdrawals/{$other->id}/cancel")->assertNotFound();
    expect(Earn::status($other))->toBe('requested');
});

it('says in our words when the money was gone, and in the words of finance when finance said no', function (): void {
    $request = Earn::ask($this->doctor, 5000);
    Earn::ready($this->doctor, -1000);
    app()->forgetScopedInstances();
    app(DecideWithdrawal::class)->approve($this->finance, $request->id);
    expect(($this->props)()['withdrawals']['data'][0])->toMatchArray(['state' => 'rejected', 'reason' => 'not_covered', 'isOurReason' => true]);

    $this->clock->advance('1 minute');
    $second = Earn::ask($this->doctor, 2000);
    app(DecideWithdrawal::class)->reject($this->finance, $second->id, 'The name of the account is not your name.');
    expect(($this->props)()['withdrawals']['data'][0])->toMatchArray(['state' => 'rejected', 'reason' => 'The name of the account is not your name.', 'isOurReason' => false]);
});

describe('the paper of a payment', function (): void {
    beforeEach(function (): void {
        $this->maker = PaperFixtures::maker();
        $this->item = Earn::sent($this->finance, $this->second, Earn::approved($this->finance, $this->doctor, 2000));
        app()->forgetScopedInstances();
        app(PayItem::class)->handle($this->finance, $this->item->id, 'BANK-77');
        $this->address = fn (): ?string => ($this->props)()['withdrawals']['data'][0]['statementUrl'];
    });

    it('goes to the doctor who was paid, with date, account and reference, and never the whole number', function (): void {
        $row = ($this->props)()['withdrawals']['data'][0];
        expect($row)->toMatchArray(['state' => 'paid', 'accountLast4' => '0123', 'reference' => 'BANK-77', 'cancelUrl' => null]);

        $answer = $this->get((string) $row['statementUrl'])->assertOk()->assertHeader('Content-Type', 'application/pdf')->assertHeader('X-Content-Type-Options', 'nosniff');
        expect((string) $answer->headers->get('Cache-Control'))->toContain('no-store')->and($answer->getContent())->toBe(PaperFixtures::pdf('paper 1'))
            ->and($this->maker->pages[0]->html)->toContain('BANK-77')->toContain('0123')->not->toContain(Earn::NUMBER);
    });

    it('is a 404 to another doctor, and a 403 without the signature', function (): void {
        $address = (string) ($this->address)();
        $this->get(strtok($address, '?'))->assertForbidden();
        ($this->open)(Earn::working(Earn::doctor(2000)));
        $this->get($address)->assertNotFound();
        expect($this->maker->pages)->toBe([]);
    });

    it('is not there any more when the bank sent the money back', function (): void {
        $address = (string) ($this->address)();
        $asked = app(ItemFailed::class)->ask($this->finance, $this->item->id, ItemFailed::RETURNED, 'The bank sent it back: wrong branch.');
        app(ItemFailed::class)->decide($this->second, $asked, true);
        ($this->open)($this->login);

        expect(($this->props)()['withdrawals']['data'][0])->toMatchArray(['state' => 'failed', 'statementUrl' => null]);
        $this->get($address)->assertNotFound();
    });
});

it('lists the last duty hours with their pay', function (): void {
    DoctorEarning::factory()->create(['doctor_id' => $this->doctor, 'kind' => 'shift', 'booking_id' => null, 'duty_shift_id' => DutyShift::factory()]);

    expect(($this->props)()['shifts'])->toHaveCount(1);
});

it('finds the withdrawals of a doctor by an index', function (): void {
    expect(IndexPlan::of('SELECT * FROM withdrawal_requests WHERE doctor_id = ? ORDER BY id DESC LIMIT 21', [$this->doctor]))->not->toContain('Seq Scan');
});
