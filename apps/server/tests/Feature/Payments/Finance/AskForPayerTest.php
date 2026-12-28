<?php

declare(strict_types=1);

use App\Core\Ui\Words;
use App\Models\User;
use App\Modules\Payments\Actions\Refunds\AskRefund;
use App\Modules\Payments\Models\Checkout;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\RefundRequest;
use App\Modules\Payments\Support\MoneyNotices;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\OfficeFixtures;
use Tests\Support\PayFixtures as Pay;
use Tests\Support\PeopleFixtures;
use Tests\Support\RefundFixtures as Back;

uses(RefreshDatabase::class);

/*
 * A patient calls and wants money back: a colleague of support writes it down (plan-WP-13 decision 26). No money moves, so no PIN is asked.
 * Finance answers it as if the patient had pressed.
 */

const PAY13_CALLED = 'The patient called: the line broke and the fever is still there.';

beforeEach(function (): void {
    Pay::boot();
    $this->finance = OfficeFixtures::office(['FIN'], 'Ann Office');
    $this->support = OfficeFixtures::office(['OPS'], 'Cem Office');
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->booking = Pay::booked($this->user, $this->person->id, BookingFixtures::slot(CalendarFixtures::doctor(), '2027-01-17 09:00'));
    $this->ask = function (?User $by = null, ?string $id = null): RefundRequest {
        app()->forgetScopedInstances();

        return app(AskRefund::class)->forPayer($by ?? $this->support, $id ?? Payment::query()->sole()->checkout_id, PAY13_CALLED);
    };
});

it('stands for the payer, says who wrote it, and finance hears of it', function (): void {
    Pay::paid($this->user, $this->booking->id);
    expect(($this->ask)()->refresh()->only(['asked_by', 'for_user_id', 'reason', 'status']))
        ->toBe(['asked_by' => $this->support->id, 'for_user_id' => $this->user->id, 'reason' => PAY13_CALLED, 'status' => 'open'])
        ->and(Back::told($this->finance))->toContain(MoneyNotices::FOR_FINANCE_REQUEST)->and(Pay::refunds())->toBe([]);
});

it('says no while another request is open: what the colleague wrote would be kept nowhere', function (string $whose): void {
    $payment = Pay::paid($this->user, $this->booking->id);
    match ($whose) {
        'of the patient' => app(AskRefund::class)->byPayer($this->user, $payment->checkout_id, 'I could not hear the doctor.'),
        'of another colleague' => app(AskRefund::class)->forPayer(OfficeFixtures::office(['OPS'], 'Dora Office'), $payment->checkout_id, 'I could not hear the doctor.'),
        'their own, with other words' => app(AskRefund::class)->forPayer($this->support, $payment->checkout_id, 'I could not hear the doctor.'),
    };
    $problem = Pay::problem($this->ask);
    expect([$problem->problem, $problem->status])->toBe(['asked_already', 409])->and(RefundRequest::query()->sole()->reason)->toBe('I could not hear the doctor.')
        ->and(Back::told($this->finance))->toBe([MoneyNotices::FOR_FINANCE_REQUEST]);
})->with(['of the patient', 'of another colleague', 'their own, with other words']);

it('is one request when the colleague presses twice', function (): void {
    Pay::paid($this->user, $this->booking->id);
    expect(($this->ask)()->id)->toBe(($this->ask)()->id)->and(RefundRequest::query()->count())->toBe(1)->and(Back::told($this->finance))->toBe([MoneyNotices::FOR_FINANCE_REQUEST]);
});

it('is not written by a patient or somebody without the right', function (): void {
    Pay::paid($this->user, $this->booking->id);
    expect(fn () => ($this->ask)($this->user))->toThrow(AuthorizationException::class)
        ->and(fn () => ($this->ask)(OfficeFixtures::office(['CE'], 'Dora Office')))->toThrow(AuthorizationException::class)
        ->and(fn () => ($this->ask)(id: (string) Str::uuid7()))->toThrow(NotFoundHttpException::class);
    expect(RefundRequest::query()->count())->toBe(0);
});

it('is not written by a colleague for their own side, by login and by phone number', function (string $side): void {
    $checkoutId = Pay::paid($this->user, $this->booking->id)->checkout_id;
    match ($side) {
        'the login' => $checkoutId = Checkout::factory()->paid()->create(['payer_user_id' => $this->support->id])->id,
        'the phone number' => Pay::samePhone($this->support, $this->user),
        'the phone number of a caregiver' => Pay::samePhone($this->support, BookingFixtures::caregiver($this->person, ['bookings'])),
        default => throw new LogicException($side),
    };
    expect(Pay::problem(fn () => ($this->ask)(id: $checkoutId))->problem)->toBe('own_money')->and(RefundRequest::query()->count())->toBe(0);
})->with(['the login', 'the phone number', 'the phone number of a caregiver']);

it('comes in by its door without a PIN, and its words stay in the row', function (): void {
    $url = '/admin/money/checkouts/'.Pay::paid($this->user, $this->booking->id)->checkout_id.'/refund-request';
    Back::signIn($this->support, stepUp: false);
    expect(array_keys(PeopleFixtures::errors(Back::write($url, ['reason' => '  ']))))->toBe(['reason'])->and(array_keys(PeopleFixtures::errors(Back::write($url, ['reason' => str_repeat('a', 501)]))))->toBe(['reason']);
    Back::write($url, ['reason' => PAY13_CALLED])->assertStatus(303)->assertSessionHasNoErrors();
    expect(RefundRequest::query()->sole()->reason)->toBe(PAY13_CALLED)
        ->and((string) json_encode(session()->all(), JSON_UNESCAPED_UNICODE))->toContain(Words::get('money_office.toast.asked'))->not->toContain('fever')
        ->and(Back::written())->toContain('refund_request.asked')->not->toContain('fever');
    Back::write('/admin/money/checkouts/'.Str::uuid7().'/refund-request', ['reason' => PAY13_CALLED])->assertNotFound();
});

it('says a no where the button stood, not among the words of the cancel', function (): void {
    $payment = Pay::paid($this->user, $this->booking->id);
    app(AskRefund::class)->byPayer($this->user, $payment->checkout_id, 'I could not hear the doctor.');
    Back::signIn($this->support, stepUp: false);
    $answer = Back::write("/admin/money/checkouts/{$payment->checkout_id}/refund-request", ['reason' => PAY13_CALLED], "/admin/bookings/{$this->booking->id}");
    expect(PeopleFixtures::errors($answer))->toBe(['ask' => [Words::get('payment_errors.asked_already')]])->and(Words::get('payment_errors.asked_already'))->not->toContain('payment_errors')
        ->and((string) json_encode(session()->all(), JSON_UNESCAPED_UNICODE))->not->toContain(Words::get('money_office.toast.asked'));
});
