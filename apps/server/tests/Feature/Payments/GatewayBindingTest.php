<?php

declare(strict_types=1);

use App\Modules\Payments\Contracts\BankRefund;
use App\Modules\Payments\Contracts\BankState;
use App\Modules\Payments\Contracts\GatewayFailed;
use App\Modules\Payments\Contracts\PaymentOrder;
use App\Modules\Payments\Contracts\RefundOrder;
use App\Modules\Payments\Gateway\GatewayBinding;
use App\Modules\Payments\Gateway\GatewayOff;
use App\Modules\Payments\Gateway\PracticeButton;
use App\Modules\Payments\Gateway\PracticeGateway;
use App\Modules\Payments\Gateway\PracticeRefund;
use App\Modules\Payments\Support\GatewayDoor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\PayFixtures as Pay;

uses(RefreshDatabase::class);

/*
 * Which bank the app talks to (plan-WP-13 decision 2, threat T23): the practice bank never works on a real website, and nothing in this
 * step can reach the real company.
 */

beforeEach(function (): void {
    $this->clock = Pay::boot();
});

it('takes the practice bank only on a computer of ours and in sample mode', function (string $environment, bool $isSample, string $gateway, bool $isOpen): void {
    app()->detectEnvironment(fn (): string => $environment);
    config(['payments.gateway' => $gateway]);
    if (! $isSample) {
        Pay::sampleModeOff();
    }
    $binding = app(GatewayBinding::class);

    expect($binding->current() !== null)->toBe($isOpen)->and(app(GatewayDoor::class)->isOpen())->toBe($isOpen)
        // A payment of before keeps its name and its facts; its bank answers "nothing is known" where it may not be used.
        ->and($binding->for('practice'))->toBeInstanceOf(in_array($environment, ['local', 'testing'], true) && $isSample ? PracticeGateway::class : GatewayOff::class)
        ->and($binding->for('sslcommerz'))->toBeInstanceOf(GatewayOff::class)->and($binding->for('sslcommerz')->name())->toBe('sslcommerz');
})->with([
    'a developer' => ['local', true, 'practice', true],
    'a test' => ['testing', true, 'practice', true],
    'staging' => ['staging', true, 'practice', false],
    'the website' => ['production', true, 'practice', false],
    'the website, sample mode off' => ['production', false, 'practice', false],
    'a developer without sample mode' => ['local', false, 'practice', false],
    'switched off' => ['local', true, 'off', false],
    'the real company, not built yet' => ['local', true, 'sslcommerz', false],
    'the real company on the website' => ['production', false, 'sslcommerz', false],
    'a wrong word' => ['local', true, 'Practice', false],
]);

it('is shut by the switch of the office, and while no list of danger signs was published', function (): void {
    expect(app(GatewayDoor::class)->isOpen())->toBeTrue();
    Pay::set('payments.enabled', false);
    app()->forgetScopedInstances();
    expect(app(GatewayDoor::class)->isOpen())->toBeFalse()->and(app(GatewayBinding::class)->for('practice'))->toBeInstanceOf(PracticeGateway::class);
    Pay::set('payments.enabled', true);
    app()->forgetScopedInstances();
    expect(app(GatewayDoor::class)->isOpen())->toBeTrue();
});

it('answers every call with "nothing is known" when it is off', function (): void {
    $off = new GatewayOff('sslcommerz');
    $refund = new RefundOrder('R1', 'BANK1', 100);
    foreach ([fn () => $off->open(new PaymentOrder('id', 'P1', 100, 'Rahima', null)), fn () => $off->ask('P1'), fn () => $off->refund($refund), fn () => $off->refundState($refund)] as $call) {
        expect($call)->toThrow(GatewayFailed::class);
    }
    expect([$off->minimumTaka(), $off->clearingAccount()])->toBe([10, '1100-gateway-clearing']);
});

it('has a memory of its own: what a button did is what it says later', function (PracticeButton $button, array $tries): void {
    $bank = app(PracticeGateway::class);
    $bank->open(new PaymentOrder('id', 'P1', 500, 'Rahima', null));
    expect($bank->ask('P1')[0]->state)->toBe(BankState::Unattempted)->and($bank->ask('P2'))->toBe([]);

    $bank->press('P1', $button, $this->clock->now()->addMinutes(20));
    expect(array_map(fn ($try): array => [$try->state->value, $try->paisa, $try->isRisky], $bank->ask('P1')))->toBe($tries);
})->with([
    [PracticeButton::Paid, [['valid', 50000, false]]], [PracticeButton::Failed, [['failed', 50000, false]]],
    [PracticeButton::Twice, [['valid', 50000, false], ['valid', 50000, false]]], [PracticeButton::Risky, [['valid', 50000, true]]],
    [PracticeButton::WrongAmount, [['valid', 49900, false]]], [PracticeButton::Late, [['unattempted', 0, false]]],
]);

it('says late only after the kept time, and nothing at all when it is silent', function (): void {
    $bank = app(PracticeGateway::class);
    $bank->open(new PaymentOrder('id', 'P1', 500, 'Rahima', null));
    $bank->press('P1', PracticeButton::Late, $this->clock->now()->addMinutes(20));
    $this->clock->advance('21 minutes');
    expect($bank->ask('P1')[0]->state)->toBe(BankState::Valid);

    $bank->open(new PaymentOrder('id', 'P3', 500, 'Rahima', null));
    $bank->press('P3', PracticeButton::SaysNothing);
    expect(fn () => $bank->ask('P3'))->toThrow(GatewayFailed::class);
});

it('knows a payment half a year later: a consult is booked weeks ahead, and its refund may come long after', function (): void {
    $bank = app(PracticeGateway::class);
    $bank->open(new PaymentOrder('id', 'P1', 500, 'Rahima', null));
    $bank->press('P1', PracticeButton::Paid);
    $number = $bank->ask('P1')[0]->bankTranId;
    $this->clock->advance('180 days');

    expect($bank->ask('P1')[0]->state)->toBe(BankState::Valid)->and($bank->refund(new RefundOrder('R1', $number, 500))->state)->toBe('processing');
});

it('gives back once under one number, and never more than was paid', function (): void {
    $bank = app(PracticeGateway::class);
    $bank->open(new PaymentOrder('id', 'P1', 500, 'Rahima', null));
    $bank->press('P1', PracticeButton::Paid);
    $number = $bank->ask('P1')[0]->bankTranId;

    // "Taken" is not "done": the bank's own page says so of its first answer (decision 24).
    expect($bank->refund(new RefundOrder('R1', $number, 300)))->toEqual(new BankRefund('processing', 'PRACTICE-R1'))->and($bank->refund(new RefundOrder('R1', $number, 300))->state)->toBe('processing')
        ->and($bank->refund(new RefundOrder('R2', $number, 201))->state)->toBe('refused')->and($bank->refund(new RefundOrder('R3', $number, 200))->state)->toBe('processing')
        ->and($bank->refundsTaken($number))->toBe(2)->and($bank->refundState(new RefundOrder('R1', $number, 300))->state)->toBe('done')
        ->and($bank->refundState(new RefundOrder('R4', $number, 1))->state)->toBe('refused');
});

it('plays every end of a refund: given back, cancelled, long on its way, no answer, lost, not taken', function (string $plays, string $taken, string $later, int $count): void {
    $how = PracticeRefund::from($plays);
    $bank = app(PracticeGateway::class);
    $bank->open(new PaymentOrder('id', 'P1', 500, 'Rahima', null));
    $bank->press('P1', PracticeButton::Paid);
    $number = $bank->ask('P1')[0]->bankTranId;
    $bank->playRefunds($number, $how);
    $said = static function (Closure $ask): string {
        try {
            return $ask()->state;
        } catch (GatewayFailed $e) {
            return $e->why;
        }
    };

    expect($said(fn () => $bank->refund(new RefundOrder('R1', $number, 500))))->toBe($taken)->and($said(fn () => $bank->refundState(new RefundOrder('R1', $number, 500))))->toBe($later)
        ->and($bank->refundsTaken($number))->toBe($count);
    // An end that was told stays; one that is open may still come.
    $bank->playRefunds($number, PracticeRefund::Refunded);
    expect($said(fn () => $bank->refundState(new RefundOrder('R1', $number, 500))))->toBe(match ($how) {
        PracticeRefund::Cancelled => 'refund_cancelled', PracticeRefund::Lost, PracticeRefund::Refused => 'refused', default => 'done',
    });
})->with([
    ['refunded', 'processing', 'done', 1], ['cancelled', 'processing', 'refund_cancelled', 1], ['on_its_way', 'processing', 'processing', 1],
    ['no_answer', 'no answer', 'no answer', 1], ['lost', 'no answer', 'refused', 0], ['refused', 'refused', 'refused', 0],
]);
