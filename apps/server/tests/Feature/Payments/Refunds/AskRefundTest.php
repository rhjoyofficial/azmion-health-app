<?php

declare(strict_types=1);

use App\Core\Notify\Models\Notification;
use App\Models\User;
use App\Modules\Payments\Actions\Refunds\AskRefund;
use App\Modules\Payments\Models\Checkout;
use App\Modules\Payments\Models\Refund;
use App\Modules\Payments\Models\RefundRequest;
use App\Modules\Payments\Support\MoneyNotices;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\OfficeFixtures;
use Tests\Support\PayFixtures as Pay;

uses(RefreshDatabase::class);

/*
 * "Please give me my money back" (plan-WP-13 decision 26), the half of the patient: one row that waits for finance. No money moves by it.
 * What the patient wrote may name an illness, so it stands in the row and nowhere else.
 */

const ASK_WORDS = 'My diabetes got worse and I could not hear the doctor';

beforeEach(function (): void {
    Pay::boot();
    $this->finance = OfficeFixtures::office(['FIN'], 'Ann Office');
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->booking = Pay::booked($this->user, $this->person->id, BookingFixtures::slot(CalendarFixtures::doctor(), '2027-01-17 09:00'));
    $this->ask = function (?User $who = null, ?string $id = null, string $reason = ASK_WORDS): RefundRequest {
        app()->forgetScopedInstances();

        return app(AskRefund::class)->byPayer($who ?? $this->user, $id ?? Checkout::query()->sole()->id, $reason);
    };
});

it('writes one request, tells finance, and moves no money', function (): void {
    $payment = Pay::paid($this->user, $this->booking->id);
    $books = Pay::balances();

    $row = ($this->ask)()->refresh();

    expect($row->only(['checkout_id', 'asked_by', 'for_user_id', 'reason', 'status', 'refund_id', 'answer']))->toBe(['checkout_id' => $payment->checkout_id,
        'asked_by' => $this->user->id, 'for_user_id' => $this->user->id, 'reason' => ASK_WORDS, 'status' => 'open', 'refund_id' => null, 'answer' => null])
        ->and(Pay::balances())->toBe($books)->and(Pay::refunds())->toBe([])->and(Pay::basket()[0])->toBe('paid')
        ->and(Notification::query()->where('template_key', MoneyNotices::FOR_FINANCE_REQUEST)->sole()->only(['user_id', 'data']))
        ->toBe(['user_id' => $this->finance->id, 'data' => ['id' => $row->id, 'type' => 'refund_request']])
        ->and(DB::table('audit_logs')->where('action', 'refund_request.asked')->sole())->subject_id->toBe($row->id)->reason->toBeNull();
});

it('gives the open request back to a second press, and tells nobody again', function (): void {
    Pay::paid($this->user, $this->booking->id);
    $first = ($this->ask)();
    $again = ($this->ask)(reason: 'The same once more');

    expect($again->id)->toBe($first->id)->and(RefundRequest::query()->sole()->reason)->toBe(ASK_WORDS)
        ->and(Notification::query()->where('template_key', MoneyNotices::FOR_FINANCE_REQUEST)->count())->toBe(1)
        ->and(DB::table('audit_logs')->where('action', 'refund_request.asked')->count())->toBe(1);
});

it('takes a new one when the last was answered', function (): void {
    Pay::paid($this->user, $this->booking->id);
    ($this->ask)()->forceFill(['status' => 'answered', 'answer' => 'The consult took place.'])->save();

    expect(($this->ask)()->status)->toBe('open')->and(RefundRequest::query()->count())->toBe(2);
});

it('is for the login that paid: everybody else gets the 404 of an unknown payment', function (): void {
    Pay::paid($this->user, $this->booking->id);
    $caregiver = BookingFixtures::caregiver($this->person, ['bookings', 'payments']);

    expect(fn () => ($this->ask)($caregiver))->toThrow(NotFoundHttpException::class)
        ->and(fn () => ($this->ask)($this->finance))->toThrow(NotFoundHttpException::class)
        ->and(fn () => ($this->ask)(id: (string) Str::uuid7()))->toThrow(NotFoundHttpException::class)
        ->and(RefundRequest::query()->count())->toBe(0);
});

it('has nothing to ask for when no money is there: not paid yet, or all of it went back', function (): void {
    Pay::start($this->user, $this->booking->id);
    expect(Pay::problem($this->ask)->problem)->toBe('nothing_to_give_back');

    $payment = Pay::paid($this->user, $this->booking->id);
    $payment->checkout->forceFill(['status' => 'partially_refunded', 'refunded_taka' => 499])->save();
    expect(($this->ask)()->status)->toBe('open');

    RefundRequest::query()->delete();
    $payment->checkout->forceFill(['status' => 'refunded', 'refunded_taka' => 500])->save();
    $problem = Pay::problem($this->ask);
    expect([$problem->problem, $problem->status, RefundRequest::query()->count()])->toBe(['nothing_to_give_back', 409, 0])
        ->and($problem->words())->not->toContain('payment_errors');
});

it('keeps the words of the patient out of the audit log, the notices and the refunds', function (): void {
    Pay::paid($this->user, $this->booking->id);
    ($this->ask)();

    foreach (['audit_logs', 'notifications', 'jobs', 'failed_jobs'] as $table) {
        $text = DB::table($table)->selectRaw("string_agg(t::text, ' ') AS all_of_it")->from("{$table} as t")->value('all_of_it');
        expect((string) $text)->not->toContain('diabetes', $table);
    }
    expect(Refund::query()->count())->toBe(0);
});
