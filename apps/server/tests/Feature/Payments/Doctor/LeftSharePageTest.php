<?php

declare(strict_types=1);

use App\Core\Ui\Words;
use App\Modules\Payments\Actions\Refunds\SettleBookingDebts;
use App\Modules\Payments\Models\DoctorEarning;
use App\Modules\Payments\Models\MoneyApproval;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\DoctorMoneyFixtures as Earn;
use Tests\Support\OfficeFixtures;
use Tests\Support\PayFixtures as Pay;
use Tests\Support\PeopleFixtures;
use Tests\Support\RefundFixtures as Back;

/* The list "needs a decision" on the page of refunds (plan-WP-13 decision 37, departure of 29 Dec 2026), as real requests. */

const LEFT13_NOTE = 'We spoke to both of them on the phone.';

beforeEach(function (): void {
    $this->clock = Pay::boot();
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->doctor = CalendarFixtures::doctor();
    $booking = Pay::booked($this->user, $this->person->id, BookingFixtures::slot($this->doctor, '2027-01-17 09:00'));
    $this->payment = Pay::paid($this->user, $booking->id);
    DB::table('bookings')->where('id', $booking->id)->update(['status' => 'no_show_doctor', 'refund_bp' => 5000, 'refund_reason' => 'doctor_no_show', 'refund_decided_at' => '2027-01-17 04:00:00+00', 'refund_to' => 'wallet']);
    $this->clock->set('2027-01-17 05:00:00');
    app(SettleBookingDebts::class)->handle($booking->id);
    Earn::release();
    $this->earning = DoctorEarning::query()->where('booking_id', $booking->id)->sole();
    $this->ann = OfficeFixtures::office(['FIN'], 'Ann Office');
    Back::signIn($this->ann);
    $this->rows = function (): array {
        app()->forgetScopedInstances();

        return Back::page('/admin/money/refunds', 'admin/money/refunds')['leftShares']['rows'];
    };
    $this->ask = function (array $change = []) {
        app()->forgetScopedInstances();

        return Back::write("/admin/money/left-shares/{$this->earning->id}", ['to' => 'patient', 'note' => LEFT13_NOTE, ...$change]);
    };
});

it('stands there with the doctor and the sum, until somebody asks', function (): void {
    expect(($this->rows)())->toBe([['id' => $this->earning->id, 'doctorName' => ($this->rows)()[0]['doctorName'], 'leftTaka' => 200, 'hasDiscount' => false, 'since' => $this->earning->needs_decision_at->toIso8601ZuluString(),
        'paymentUrl' => "/admin/money/payments/{$this->payment->id}", 'askUrl' => "/admin/money/left-shares/{$this->earning->id}", 'whyNot' => null]]);

    ($this->ask)()->assertStatus(303)->assertSessionHasNoErrors();

    expect(($this->rows)()[0])->toMatchArray(['askUrl' => null, 'whyNot' => 'waits'])->and(MoneyApproval::query()->sole()->only(['kind', 'status', 'amount_taka']))
        ->toBe(['kind' => 'left_share', 'status' => 'pending', 'amount_taka' => 200]);
});

it('shows the second person whose share it is', function (string $to, string $asks): void {
    $name = ($this->rows)()[0]['doctorName'];
    ($this->ask)(['to' => $to]);
    Back::signIn(OfficeFixtures::office(['FIN'], 'Ben Office'));

    expect(Back::page('/admin/money/refunds', 'admin/money/refunds')['waiting']['rows'][0])->toMatchArray(['asks' => $asks, 'whose' => $name, 'amountTaka' => 200, 'note' => LEFT13_NOTE, 'whyNot' => null]);
})->with([['patient', 'share_to_patient'], ['doctor', 'share_to_doctor']]);

it('has no button for the side of the doctor or of the patient', function (string $side): void {
    Pay::samePhone($this->ann, $side === 'doctor' ? Earn::login($this->doctor) : $this->user);
    expect(($this->rows)()[0])->toMatchArray(['askUrl' => null, 'whyNot' => 'own_side']);

    expect(PeopleFixtures::errors(($this->ask)())['form'])->toBe(Words::get('payment_errors.own_money'))->and(MoneyApproval::query()->exists())->toBeFalse();
})->with(['doctor', 'patient']);

it('asks for the PIN, a reason and one of the two ways', function (): void {
    expect(array_keys(PeopleFixtures::errors(($this->ask)(['note' => 'short']))))->toBe(['note'])
        ->and(array_keys(PeopleFixtures::errors(($this->ask)(['to' => 'us']))))->toBe(['to']);
    Back::signIn($this->ann, stepUp: false);
    ($this->ask)()->assertSessionHas('auth_problem.code', 'step_up_required');

    expect(MoneyApproval::query()->exists())->toBeFalse();
});

it('knows no other share', function (): void {
    expect(Back::write('/admin/money/left-shares/'.Str::uuid7(), ['to' => 'doctor', 'note' => LEFT13_NOTE])->status())->toBe(404);
});
