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
use Illuminate\Support\Facades\DB;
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

it('is one request with that of the patient', function (): void {
    $payment = Pay::paid($this->user, $this->booking->id);
    $first = app(AskRefund::class)->byPayer($this->user, $payment->checkout_id, 'I could not hear the doctor.');
    expect(($this->ask)()->id)->toBe($first->id)->and(RefundRequest::query()->sole()->reason)->toBe('I could not hear the doctor.');
});

it('is not written by a patient or somebody without the right', function (): void {
    Pay::paid($this->user, $this->booking->id);
    expect(fn () => ($this->ask)($this->user))->toThrow(AuthorizationException::class)
        ->and(fn () => ($this->ask)(OfficeFixtures::office(['CNT'], 'Dora Office')))->toThrow(AuthorizationException::class)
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
        ->and((string) json_encode([DB::table('audit_logs')->get(), DB::table('notifications')->get()]))->not->toContain('fever');
    Back::write('/admin/money/checkouts/'.Str::uuid7().'/refund-request', ['reason' => PAY13_CALLED])->assertNotFound();
});
