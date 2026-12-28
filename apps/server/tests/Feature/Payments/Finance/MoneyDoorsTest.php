<?php

declare(strict_types=1);

use App\Core\Ui\Words;
use App\Models\User;
use App\Modules\Booking\Actions\Booking\CancelBooking;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Support\CancelBy;
use App\Modules\Payments\Actions\Refunds\SettleBookingDebts;
use App\Modules\Payments\Gateway\PracticeButton;
use App\Modules\Payments\Gateway\PracticeRefund;
use App\Modules\Payments\Models\Checkout;
use App\Modules\Payments\Models\MoneyApproval;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\Refund;
use App\Modules\Payments\Models\RefundRequest;
use App\Modules\Payments\Support\MoneyNotices;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\MyBookingFixtures;
use Tests\Support\OfficeFixtures;
use Tests\Support\PayFixtures as Pay;
use Tests\Support\PeopleFixtures;
use Tests\Support\RefundFixtures as Back;

uses(RefreshDatabase::class);

/*
 * Every button of finance as a real request (plan-WP-13, "Routes", decisions 15, 24 to 27 and 44): the PIN is asked for, an unknown id is
 * a 404, a refusal comes back in words, and a second press changes nothing.
 */

const PAY13_NOTE = 'The line broke down twice.';

beforeEach(function (): void {
    $this->clock = Pay::boot();
    [$this->ann, $this->ben] = [OfficeFixtures::office(['FIN'], 'Ann Office'), OfficeFixtures::office(['FIN'], 'Ben Office')];
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->booked = fn (string $at = '2027-01-17 09:00'): Booking => Pay::booked($this->user, $this->person->id, BookingFixtures::slot(CalendarFixtures::doctor(), $at));
    $this->paid = function (int $feeTaka = 500): Payment {
        $booking = ($this->booked)();
        DB::table('bookings')->where('id', $booking->id)->update(['fee_taka' => $feeTaka]);

        return Pay::paid($this->user, $booking->id, shown: $feeTaka);
    };
    $this->held = function (PracticeButton $button = PracticeButton::Risky): Payment {
        $id = (string) Pay::start($this->user, ($this->booked)()->id)->paymentId;
        Pay::press($id, $button);

        return Pay::check($id);
    };
    /** A refund on its way or refused by the bank as often as we try. */
    $this->stopped = function (PracticeRefund $how): Refund {
        $booking = ($this->booked)();
        Pay::paid($this->user, $booking->id);
        MyBookingFixtures::cancel($this->user, $booking->id, 10000, 'original_method');
        app()->forgetScopedInstances();
        app(SettleBookingDebts::class)->handle($booking->id);
        Pay::set('refunds.retry_count', 1);
        Back::play($how);
        $this->clock->advance('10 minutes');
        $sent = Back::send(Refund::query()->sole()->id);
        if ($how === PracticeRefund::Cancelled) {
            $this->clock->advance('6 hours');
            Back::ask($sent->id);
        }
        Back::play(PracticeRefund::Refunded);

        return Refund::query()->whereIn('status', ['approved', 'initiated'])->sole();
    };
    $this->request = fn (Payment $payment): RefundRequest => RefundRequest::factory()->create(['checkout_id' => $payment->checkout_id, 'reason' => 'I had a fever.']);
    $this->hand = fn (Payment $payment, array $data = []): array => ['checkout' => $payment->checkout_id, 'reason' => 'complaint', 'note' => PAY13_NOTE, 'taka' => null, 'we_alone' => true, 'left' => 500, ...$data];
    $this->press = function (string $path, array $data = [], ?User $by = null): TestResponse {
        Back::signIn($by ?? $this->ann);

        return Back::write("/admin/money/{$path}", $data);
    };
    /** Done, and the page says so. */
    $this->said = fn (TestResponse $answer, string $toast): bool => $answer->assertStatus(303)->assertSessionHasNoErrors() instanceof TestResponse
        && str_contains((string) json_encode(session()->all(), JSON_UNESCAPED_UNICODE), Words::get("money_office.toast.{$toast}"));
    $this->refused = fn (TestResponse $answer): string => (string) (PeopleFixtures::errors($answer->assertStatus(303))['form'] ?? '');
});

/** @return list<array{0: string, 1: array<string, mixed>}> every write of these pages, with a body that could be right */
function pay13_writes(): array
{
    $id = (string) Str::uuid7();
    $note = ['note' => PAY13_NOTE];

    return [
        ["payments/{$id}/release", $note], ["payments/{$id}/refuse", $note],
        ['refunds', ['checkout' => $id, 'reason' => 'admin', 'note' => PAY13_NOTE, 'taka' => null, 'we_alone' => true, 'left' => 500]],
        ["refunds/{$id}/approve", []], ["refunds/{$id}/refuse", []], ["refunds/{$id}/again", []], ["refunds/{$id}/to-wallet", $note],
        ["refunds/{$id}/panel", [...$note, 'arrived' => true]], ["refund-requests/{$id}/answer", $note], ["approvals/{$id}/approve", []], ["approvals/{$id}/refuse", []],
    ];
}

it('says the same 404 for an id that is not there, at every door', function (): void {
    foreach (pay13_writes() as [$path, $data]) {
        expect(($this->press)($path, $data)->status())->toBe(404, $path);
    }
});

it('asks for the PIN at every door, and does nothing before', function (): void {
    foreach (pay13_writes() as [$path, $data]) {
        Back::signIn($this->ann, stepUp: false);
        Back::write("/admin/money/{$path}", $data)->assertSessionHas('auth_problem.code', 'step_up_required');
    }
});

it('is shut for the office and for a patient, at every door', function (): void {
    $office = OfficeFixtures::office(['OPS'], 'Cem Office');
    foreach (pay13_writes() as [$path, $data]) {
        expect(($this->press)($path, $data, $office)->status())->toBeIn([403, 404], $path);
    }
});

describe('a held payment', function (): void {
    it('is let through', function (): void {
        $payment = ($this->held)();
        expect(($this->said)(($this->press)("payments/{$payment->id}/release", ['note' => PAY13_NOTE]), 'released'))->toBeTrue()->and($payment->refresh()->status)->toBe('paid');
        // The other tab, or a second press.
        expect(($this->refused)(($this->press)("payments/{$payment->id}/refuse", ['note' => PAY13_NOTE], $this->ben)))->toBe(Words::get('payment_errors.nothing_waits'));
    });

    it('is sent back', function (): void {
        $payment = ($this->held)();
        expect(($this->said)(($this->press)("payments/{$payment->id}/refuse", ['note' => PAY13_NOTE]), 'sent_back'))->toBeTrue()->and(Pay::refunds())->toHaveCount(1);
    });

    it('of a wrong amount is not let through by a made up request', function (): void {
        $payment = ($this->held)(PracticeButton::WrongAmount);
        expect(($this->refused)(($this->press)("payments/{$payment->id}/release", ['note' => PAY13_NOTE])))->toBe(Words::get('payment_errors.not_released'))->and($payment->refresh()->status)->toBe('on_hold');
    });
});

describe('a refund by hand', function (): void {
    it('goes out, and the second press is told', function (): void {
        $payment = ($this->paid)();
        expect(($this->said)(($this->press)('refunds', ($this->hand)($payment)), 'refunded'))->toBeTrue()->and(Pay::refunds())->toBe([['complaint', 'approved', 500, 0, 500]])
            ->and(($this->refused)(($this->press)('refunds', ($this->hand)($payment))))->not->toBe('')->and(Refund::query()->count())->toBe(1);
    });

    it('above the sum of one waits, and the second person gives it once', function (): void {
        $payment = ($this->paid)(3000);
        expect(($this->said)(($this->press)('refunds', ($this->hand)($payment, ['left' => 3000])), 'waits'))->toBeTrue();
        $id = Refund::query()->sole()->id;
        expect(($this->refused)(($this->press)("refunds/{$id}/approve")))->toBe(Words::get('payment_errors.second_person_same'))
            ->and(($this->said)(($this->press)("refunds/{$id}/approve", [], $this->ben), 'agreed'))->toBeTrue()->and(Pay::refunds())->toBe([['complaint', 'approved', 3000, 0, 3000]])
            ->and(($this->refused)(($this->press)("refunds/{$id}/refuse", [], $this->ben)))->toBe(Words::get('payment_errors.nothing_waits'));
    });

    it('is not given when the second person says no', function (): void {
        ($this->press)('refunds', ($this->hand)(($this->paid)(3000), ['left' => 3000]));
        expect(($this->said)(($this->press)('refunds/'.Refund::query()->sole()->id.'/refuse', [], $this->ben), 'refused'))->toBeTrue()->and(Pay::refunds())->toBe([['complaint', 'rejected', 3000, 0, 0]]);
    });

    it('reads its form before anything is touched', function (string $field, mixed $value): void {
        $answer = ($this->press)('refunds', ($this->hand)(($this->paid)(), [$field => $value]));
        expect(array_keys(PeopleFixtures::errors($answer)))->toBe([$field])->and(Refund::query()->count())->toBe(0);
    })->with([
        'no payment' => ['checkout', 'x'], 'another reason' => ['reason', 'office_cancel'], 'a short why' => ['note', '  too short '], 'a long why' => ['note', str_repeat('a', 501)],
        'nothing' => ['taka', 0], 'less than nothing' => ['taka', -5], 'half a taka' => ['taka', '10.5'], 'more than money' => ['taka', 99999999999], 'who bears it' => ['we_alone', 'maybe'], 'no sum shown' => ['left', null],
    ]);
});

describe('more money back than the rule for a cancelled booking', function (): void {
    beforeEach(function (): void {
        $this->booking = Booking::query()->findOrFail(Checkout::query()->findOrFail(($this->paid)(2500)->checkout_id)->purpose_id);
        // 1,000 are open: they are closed first, so the second person is shown 2,500.
        Pay::pass($this->booking, 3500);
        $this->clock->set('2027-01-16 17:00:00');
        $office = OfficeFixtures::office(['OPS', 'FIN'], 'Cem Office');
        app()->forgetScopedInstances();
        app(CancelBooking::class)->handle($this->booking->id, CancelBy::office($office, true, null, 'The patient called.', MyBookingFixtures::version($this->booking->id)));
        app()->forgetScopedInstances();
        app(SettleBookingDebts::class)->handle($this->booking->id);
        $this->shown = function (): array {
            Back::signIn($this->ben);

            return array_map(static fn (array $row): array => [$row['id'], $row['asks'], $row['amountTaka']], Back::page('/admin/money', 'admin/money/index')['waiting']['rows']);
        };
    });

    it('is given with one yes', function (): void {
        [[$id, $asks, $taka]] = ($this->shown)();
        expect([$asks, $taka])->toBe(['office_cancel', 2500])->and(($this->said)(($this->press)("refunds/{$id}/approve", [], $this->ben), 'agreed'))->toBeTrue()
            ->and(Pay::refunds())->toBe([['office_cancel', 'approved', 2500, 0, 2500]]);
    });

    it('is asked anew when the sum has grown: the page shows the new one, and only a yes to that one counts', function (): void {
        [[$old]] = ($this->shown)();
        Pay::paid($this->user, ($this->booked)('2027-01-18 09:00')->id, shown: 1500);
        $books = Pay::balances();
        expect(($this->refused)(($this->press)("refunds/{$old}/approve", [], $this->ben)))->toBe(Words::get('payment_errors.refund_changed', ['taka' => 3500]))->and(Pay::balances())->toBe($books);
        [[$new, , $taka]] = $rows = ($this->shown)();
        expect($rows)->toHaveCount(1)->and($new)->not->toBe($old)->and($taka)->toBe(3500);
        // The button of before, pressed in another tab.
        expect(($this->refused)(($this->press)("refunds/{$old}/approve", [], $this->ben)))->toBe(Words::get('payment_errors.nothing_waits'))->and(Pay::balances())->toBe($books)
            ->and(($this->said)(($this->press)("refunds/{$new}/approve", [], $this->ben), 'agreed'))->toBeTrue()->and(Pay::balances()[2210])->toBe(3500)->and(($this->shown)())->toBe([]);
    });
});

describe('a refund that stands still', function (): void {
    it('is sent again, once', function (): void {
        $refund = ($this->stopped)(PracticeRefund::Refused);
        expect(($this->said)(($this->press)("refunds/{$refund->id}/again"), 'again'))->toBeTrue()->and(Back::taken())->toBe(1)
            ->and(($this->refused)(($this->press)("refunds/{$refund->id}/again", [], $this->ben)))->toBe(Words::get('payment_errors.refund_not_parked'))->and(Back::taken())->toBe(1);
    });

    it('goes into the wallet with the yes of the patient', function (): void {
        $refund = ($this->stopped)(PracticeRefund::Refused);
        expect(($this->said)(($this->press)("refunds/{$refund->id}/to-wallet", ['note' => 'The patient said yes on the phone.']), 'to_wallet'))->toBeTrue()->and(Pay::balances())->toBe([1100 => 500, 2200 => 500]);
    });

    it('ends with the word of the panel and two people', function (): void {
        $refund = ($this->stopped)(PracticeRefund::Cancelled);
        expect(($this->said)(($this->press)("refunds/{$refund->id}/panel", ['arrived' => true, 'note' => 'Seen in the panel today.']), 'waits'))->toBeTrue();
        $approval = MoneyApproval::query()->sole()->id;
        expect(($this->refused)(($this->press)("approvals/{$approval}/approve")))->toBe(Words::get('payment_errors.second_person_same'))
            ->and(($this->said)(($this->press)("approvals/{$approval}/approve", [], $this->ben), 'agreed'))->toBeTrue()->and($refund->refresh()->status)->toBe('succeeded')->and(Pay::balances())->toBe([]);
    });

    it('needs an answer, not only a note', function (): void {
        $refund = ($this->stopped)(PracticeRefund::Cancelled);
        expect(array_keys(PeopleFixtures::errors(($this->press)("refunds/{$refund->id}/panel", ['note' => 'Seen in the panel today.']))))->toBe(['arrived']);
    });
});

describe('the answer to a patient', function (): void {
    it('is a sentence on their page, a notice without it, and an audit line without it', function (): void {
        $request = ($this->request)(($this->paid)());
        expect(($this->said)(($this->press)("refund-requests/{$request->id}/answer", ['note' => '  We called you, all is well now.  ']), 'answered'))->toBeTrue()
            ->and($request->refresh()->only(['status', 'answer', 'refund_id']))->toBe(['status' => 'answered', 'answer' => 'We called you, all is well now.', 'refund_id' => null])
            ->and(Back::told($this->user))->toContain(MoneyNotices::REQUEST_ANSWERED);
        expect(Back::written())->toContain('refund_request.answered')->not->toContain('all is well')->not->toContain('fever');
    });

    it('is given once: the later one is told, also when the refund was the answer', function (): void {
        $payment = ($this->paid)();
        $request = ($this->request)($payment);
        ($this->press)('refunds', ($this->hand)($payment));
        expect($request->refresh()->only(['status', 'refund_id']))->toBe(['status' => 'answered', 'refund_id' => Refund::query()->sole()->id])
            ->and(($this->refused)(($this->press)("refund-requests/{$request->id}/answer", ['note' => 'We called you, all is well now.'], $this->ben)))->toBe(Words::get('payment_errors.nothing_waits'))
            ->and($request->refresh()->answer)->toBeNull();
    });

    it('is not given by the side of the patient', function (): void {
        $request = ($this->request)(($this->paid)());
        Pay::samePhone($this->ann, BookingFixtures::caregiver($this->person, ['bookings']));
        expect(($this->refused)(($this->press)("refund-requests/{$request->id}/answer", ['note' => PAY13_NOTE])))->toBe(Words::get('payment_errors.own_money'))->and($request->refresh()->status)->toBe('open');
    });
});

it('writes no word of a patient or of the office into a log', function (): void {
    $payment = ($this->paid)();
    ($this->request)($payment);
    $lines = [];
    app('log')->listen(static function ($line) use (&$lines): void {
        $lines[] = $line->message.json_encode($line->context);
    });
    ($this->press)('refunds', ($this->hand)($payment, ['left' => 499]));
    ($this->press)('refunds', ($this->hand)($payment));
    expect(implode("\n", $lines))->not->toContain('fever')->not->toContain('broke down')->not->toContain('Rahima');
});
