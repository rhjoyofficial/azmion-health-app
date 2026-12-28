<?php

declare(strict_types=1);

use App\Modules\Payments\Actions\Papers\IssuePaper;
use App\Modules\Payments\Actions\Papers\RenderPaper;
use App\Modules\Payments\Models\Payment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\OfficeFixtures;
use Tests\Support\PaperFixtures as Papers;
use Tests\Support\PayFixtures as Pay;
use Tests\Support\PaymentPagesContract;
use Tests\Support\PeopleFixtures;
use Tests\Support\RefundFixtures as Back;

uses(RefreshDatabase::class);

/*
 * The papers on the pages that show a payment (plan-WP-13 decision 36): as soon as the file is there and not before, those of this payment
 * and of no other.
 */

beforeEach(function (): void {
    Pay::boot();
    Queue::fake();
    Papers::maker();
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $doctor = CalendarFixtures::doctor();
    $this->paid = fn (string $at): Payment => Pay::paid($this->user, Pay::booked($this->user, $this->person->id, BookingFixtures::slot($doctor, $at))->id);
});

afterEach(fn () => Papers::cleanBucket());

it('shows finance the papers of this payment, once their files are made, with an address that opens', function (): void {
    $payment = ($this->paid)('2027-01-17 09:00');
    $other = ($this->paid)('2027-01-18 09:00');
    $paper = app(IssuePaper::class)->ofBasket($payment->checkout_id)[0];
    app(RenderPaper::class)->handle(app(IssuePaper::class)->ofBasket($other->checkout_id)[0]->id);
    Back::signIn(OfficeFixtures::office(['FIN'], 'Ann Office'));
    $papers = static fn (): array => Back::page("/admin/money/payments/{$payment->id}", 'admin/money/payment')['papers'];

    expect($papers())->toBe([]);

    app(RenderPaper::class)->handle($paper->id);
    $shown = $papers();
    expect($shown)->toHaveCount(1)->and($shown[0])->toMatchArray(['kind' => 'receipt', 'number' => $paper->number])
        ->and((string) parse_url($shown[0]['url'], PHP_URL_PATH))->toBe("/admin/money/papers/{$paper->id}");
    $this->get($shown[0]['url'])->assertOk()->assertHeader('Content-Type', 'application/pdf');
});

it('shows whoever paid the papers of this payment, and says so while one is being made', function (): void {
    $payment = ($this->paid)('2027-01-17 09:00');
    $other = ($this->paid)('2027-01-18 09:00');
    app(RenderPaper::class)->handle(app(IssuePaper::class)->ofBasket($other->checkout_id)[0]->id);
    PeopleFixtures::web($this->user);
    $seen = static function () use ($payment): array {
        [$component, $props] = PeopleFixtures::page("/app/payments/{$payment->checkout_id}");
        expect($component)->toBe('patient/payments/show')->and(PaymentPagesContract::mismatches($component, $props))->toBe([]);

        return [$props['papers'], $props['isPaperBeingMade']];
    };

    expect($seen())->toBe([[], true]);
    $paper = app(IssuePaper::class)->ofBasket($payment->checkout_id)[0];
    expect($seen())->toBe([[], true]);

    app(RenderPaper::class)->handle($paper->id);
    [$papers, $isBeingMade] = $seen();
    expect($isBeingMade)->toBeFalse()->and($papers)->toHaveCount(1)->and($papers[0])->toMatchArray(['kind' => 'receipt', 'number' => $paper->number])
        ->and((string) parse_url($papers[0]['url'], PHP_URL_PATH))->toBe("/app/payments/papers/{$paper->id}");
    $this->get($papers[0]['url'])->assertOk()->assertHeader('Content-Type', 'application/pdf');
});
