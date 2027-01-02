<?php

declare(strict_types=1);

use App\Core\Settings\SettingsService;
use App\Modules\Payments\Actions\Approvals\DecideApproval;
use App\Modules\Payments\Actions\Refunds\SettleBookingDebts;
use App\Modules\Payments\Actions\Refunds\TellPanel;
use App\Modules\Payments\Actions\Wallet\AskWalletPayout;
use App\Modules\Payments\Actions\Wallet\DecideWalletPayout;
use App\Modules\Payments\Actions\Wallet\StopWalletPayout;
use App\Modules\Payments\Actions\Wallet\TellPayoutPanel;
use App\Modules\Payments\Gateway\PracticeRefund;
use App\Modules\Payments\Models\MoneyApproval;
use App\Modules\Payments\Models\MoneyDifference;
use App\Modules\Payments\Models\WalletPayout;
use App\Modules\Payments\Support\MoneyNotices;
use App\Modules\Payments\Support\PayoutAccount;
use App\Modules\Payments\Support\SumLists;
use App\Modules\Payments\Support\WalletBalance;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Support\AccessFixtures;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\MyBookingFixtures;
use Tests\Support\OfficeFixtures;
use Tests\Support\PayFixtures as Pay;
use Tests\Support\RefundFixtures as Back;

uses(RefreshDatabase::class);

/*
 * Wallet money that leaves (plan-WP-13 decision 29, P18, T25): open dues first, then back to the card it came from, and only the rest to an
 * account, with two people and after 48 hours. 500 taka were paid by card, came back into the wallet, and 120 are goodwill.
 */

beforeEach(function (): void {
    $this->clock = Pay::boot();
    $this->ann = OfficeFixtures::office(['FIN'], 'Ann Office');
    $this->bob = OfficeFixtures::office(['FIN'], 'Bob Office');
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->doctorId = CalendarFixtures::doctor();
    $booking = Pay::booked($this->user, $this->person->id, BookingFixtures::slot($this->doctorId, '2027-01-17 09:00'));
    $this->payment = Pay::paid($this->user, $booking->id);
    MyBookingFixtures::cancel($this->user, $booking->id, 10000, 'wallet');
    app(SettleBookingDebts::class)->handle($booking->id);
    $this->account = new PayoutAccount('Rahima Khatun', 'Sample Bank', 'Mirpur', '1234567890123');
    /** @return list<WalletPayout> */
    $this->ask = function (int $taka, bool $withAccount = false): array {
        app()->forgetScopedInstances();

        return tap(app(AskWalletPayout::class)->handle($this->user, $taka, $withAccount ? $this->account : null), static fn () => Pay::commitChecks());
    };
    /** Two people of finance: one asks, the other one agrees. */
    $this->both = function (WalletPayout $row, string $what, bool $agrees = true): void {
        $asked = app(DecideWalletPayout::class)->ask($this->ann, $row->id, $what, 'The name on the account is right.');
        app(DecideApproval::class)->handle($this->bob, $asked->id, $agrees);
        Pay::commitChecks();
    };
    /** [status, taka, to a card] of each, oldest first. */
    $this->rows = fn (): array => WalletPayout::query()->orderBy('id')->get()->map(fn (WalletPayout $one): array => [$one->status, $one->amount_taka, $one->payment_id !== null])->all();
    $this->agree = fn (): array => app(SumLists::class)->owedBack();
});

afterEach(function (): void {
    Pay::commitChecks();
    expect(($this->agree)())->toBe([]);
});

describe('back to the card', function (): void {
    it('leaves the wallet at once, and ends when the bank says that it has arrived', function (): void {
        [$row] = ($this->ask)(500);
        expect(Pay::balances())->toBe([1100 => 500, 2210 => 500])->and(($this->rows)())->toBe([['initiated', 500, true]])->and(Back::taken($this->payment))->toBe(1)
            ->and($row->refresh()->gateway_refund_no)->toMatch('/^R[A-Z0-9]{29}$/')->and(Back::told($this->user))->toContain(MoneyNotices::PAYOUT_SENT);

        Back::play(PracticeRefund::Refunded, $this->payment);
        $this->clock->advance('6 hours');
        Back::due();
        expect(($this->rows)())->toBe([['paid', 500, true]])->and(Pay::balances())->toBe([])->and(Back::told($this->user))->toContain(MoneyNotices::PAYOUT_PAID)
            ->and(AccessFixtures::audits('wallet_payout.paid'))->toHaveCount(1);
    });

    it('is not sent a second time by a second worker, nor by the net of every five minutes', function (): void {
        ($this->ask)(500);
        Back::due();
        Back::due();
        expect(Back::taken($this->payment))->toBe(1);
    });

    it('is in the wallet again when the bank refuses it, and the next time it goes to an account', function (PracticeRefund $how): void {
        Back::play($how, $this->payment);
        ($this->ask)(500);
        $this->clock->advance('6 hours');
        Back::due();
        expect(($this->rows)())->toBe([['failed', 500, true]])->and(Pay::balances())->toBe([1100 => 500, 2200 => 500])->and(Back::told($this->user))->toContain(MoneyNotices::PAYOUT_BACK);

        expect(Pay::problem(fn () => ($this->ask)(500)))->problem->toBe('account_needed')->facts->toBe(['taka' => 500]);
        ($this->ask)(500, withAccount: true);
        expect(($this->rows)())->toBe([['failed', 500, true], ['requested', 500, false]]);
    })->with(['at once' => PracticeRefund::Refused, 'when it is asked, because it never heard of it' => PracticeRefund::Lost]);

    it('asks two people what stands in the panel when the bank says nothing for days', function (bool $arrived, PracticeRefund $how): void {
        [$row] = ($this->ask)(500);
        Back::play($how, $this->payment);
        foreach (range(1, 60) as $ignored) {
            $this->clock->advance('6 hours');
            Back::due();
        }
        expect(Back::differences())->toBe([['refund_unknown', 'open']])->and(Back::told($this->ann))->toContain(MoneyNotices::FOR_FINANCE_REFUND_STUCK);

        $asked = app(TellPayoutPanel::class)->ask($this->ann, $row->id, $arrived, 'The panel of the bank says so.');
        expect($asked->kind)->toBe(TellPanel::KIND)->and(Pay::problem(fn () => app(DecideApproval::class)->handle($this->ann, $asked->id, true))->problem)->toBe('second_person_same');
        app(DecideApproval::class)->handle($this->bob, $asked->id, true);
        expect(($this->rows)())->toBe([[$arrived ? 'paid' : 'failed', 500, true]])->and(Pay::balances())->toBe($arrived ? [] : [1100 => 500, 2200 => 500])
            ->and(Back::differences())->toBe([['refund_unknown', 'solved']]);
    })->with(['arrived' => [true, PracticeRefund::OnItsWay], 'not arrived' => [false, PracticeRefund::Cancelled]]);

    it('is asked of the bank once more before "not arrived" is written: the same money never leaves twice', function (PracticeRefund $now, string $problem, array $rows, array $balances, string $request): void {
        [$row] = ($this->ask)(500);
        Back::play(PracticeRefund::OnItsWay, $this->payment);
        foreach (range(1, 60) as $ignored) {
            $this->clock->advance('6 hours');
            Back::due();
        }
        $asked = app(TellPayoutPanel::class)->ask($this->ann, $row->id, false, 'It does not stand in the panel.');
        Back::play($now, $this->payment);

        // The second person hears what the bank said; the wallet does not grow.
        expect(Pay::problem(fn () => app(DecideApproval::class)->handle($this->bob, $asked->id, true)))->problem->toBe($problem)->status->toBe(409);
        Pay::commitChecks();
        expect(($this->rows)())->toBe($rows)->and(Pay::balances())->toBe($balances)->and($asked->refresh()->status)->toBe($request)->and(app(WalletBalance::class)->free($this->user->id))->toBe(0);
    })->with([
        'it has arrived' => [PracticeRefund::Refunded, 'bank_says_arrived', [['paid', 500, true]], [], 'expired'],
        'it is on its way' => [PracticeRefund::OnItsWay, 'bank_still_working', [['initiated', 500, true]], [1100 => 500, 2210 => 500], 'pending'],
        'it does not answer' => [PracticeRefund::NoAnswer, 'bank_gives_no_answer', [['initiated', 500, true]], [1100 => 500, 2210 => 500], 'pending'],
    ]);

    it('comes back into the wallet only through two people when the bank gives no answer: never by a job, by one person or by the owner', function (): void {
        Back::play(PracticeRefund::NoAnswer, $this->payment);
        [$row] = ($this->ask)(500);
        $isOut = function () use ($row): void {
            Pay::commitChecks();
            expect($row->refresh()->status)->toBe('initiated')->and(Pay::balances())->toBe([1100 => 500, 2210 => 500])->and(app(WalletBalance::class)->free($this->user->id))->toBe(0);
        };
        foreach (range(1, 40) as $ignored) {
            $this->clock->advance('25 hours');
            Back::due();
        }
        $isOut();

        // The owner can neither stop it nor ask for the money another way.
        expect(Pay::problem(fn () => app(StopWalletPayout::class)->handle($this->user, $row->id))->problem)->toBe('nothing_waits')
            ->and(Pay::problem(fn () => ($this->ask)(500, withAccount: true))->problem)->toBe('payout_runs');
        // One person of finance: neither with the word about the panel, nor with a second press, nor through the door of the payouts to an account.
        $asked = app(TellPayoutPanel::class)->ask($this->ann, $row->id, false, 'It does not stand in the panel.');
        $isOut();
        expect(Pay::problem(fn () => app(DecideApproval::class)->handle($this->ann, $asked->id, true))->problem)->toBe('second_person_same');
        foreach (['failed', 'returned'] as $what) {
            expect(Pay::problem(fn () => app(DecideWalletPayout::class)->ask($this->ann, $row->id, $what, 'It does not stand in the panel.'))->problem)->toBe('nothing_waits');
        }
        $isOut();
        // Nor by time while the question waits, nor by a no of the second person.
        $this->clock->advance('25 hours');
        Back::due();
        app(DecideApproval::class)->handle($this->bob, $asked->id, false);
        $isOut();

        app(DecideApproval::class)->handle($this->bob, app(TellPayoutPanel::class)->ask($this->ann, $row->id, false, 'It does not stand in the panel.')->id, true);
        expect($row->refresh()->status)->toBe('failed')->and(Pay::balances())->toBe([1100 => 500, 2200 => 500])->and(Back::taken($this->payment))->toBe(1);
    });

    it('is a difference for finance when it arrives after two people said that it did not, and nothing is booked by itself', function (): void {
        Back::play(PracticeRefund::NoAnswer, $this->payment);
        [$row] = ($this->ask)(500);
        foreach (range(1, 60) as $ignored) {
            $this->clock->advance('6 hours');
            Back::due();
        }
        // The bank never gave a number to ask with, so the two people decide.
        app(DecideApproval::class)->handle($this->bob, app(TellPayoutPanel::class)->ask($this->ann, $row->id, false, 'It does not stand in the panel.')->id, true);
        $inTheWallet = [1100 => 500, 2200 => 500];
        expect(($this->rows)())->toBe([['failed', 500, true]])->and(Pay::balances())->toBe($inTheWallet);

        Back::play(PracticeRefund::Refunded, $this->payment);
        foreach (range(1, 3) as $ignored) {
            $this->clock->advance('25 hours');
            Back::due();
        }
        expect(Back::differences())->toBe([['refund_unknown', 'solved'], ['refund_amount', 'open']])
            ->and(MoneyDifference::query()->where('kind', 'refund_amount')->sole())->wallet_payout_id->toBe($row->id)->expected_paisa->toBe(0)->found_paisa->toBe(50000)
            ->and(($this->rows)())->toBe([['failed', 500, true]])->and(Pay::balances())->toBe($inTheWallet)->and(Back::told($this->ann))->toContain(MoneyNotices::FOR_FINANCE_DIFFERENCE)
            ->and($row->refresh()->next_check_at)->toBeNull();
    });

    it('is asked about for some days after two people said that it did not arrive, and not for ever', function (): void {
        [$row] = ($this->ask)(500);
        Back::play(PracticeRefund::Cancelled, $this->payment);
        $this->clock->advance('6 hours');
        Back::due();
        app(DecideApproval::class)->handle($this->bob, app(TellPayoutPanel::class)->ask($this->ann, $row->id, false, 'It does not stand in the panel.')->id, true);
        $days = app(SettingsService::class)->int('refunds.on_its_way_days');
        expect($row->refresh())->status->toBe('failed')->next_check_at->not->toBeNull();

        foreach (range(0, $days) as $ignored) {
            $this->clock->advance('25 hours');
            Back::due();
        }
        expect($row->refresh()->next_check_at)->toBeNull()->and(Back::differences())->toBe([['refund_unknown', 'solved']]);
    });
});

describe('to an account', function (): void {
    beforeEach(function (): void {
        Pay::wallet($this->user->id, 120);
        $this->all = [1000 => 120, 1100 => 500, 2200 => 620];
    });

    it('is only the part that no card can take, and stays in the wallet until two people have agreed', function (): void {
        expect(Pay::problem(fn () => ($this->ask)(620)))->problem->toBe('account_needed')->status->toBe(422)->facts->toBe(['taka' => 120])
            ->and(Pay::balances())->toBe($this->all);

        [$card, $account] = ($this->ask)(620, withAccount: true);
        expect(($this->rows)())->toBe([['initiated', 500, true], ['requested', 120, false]])->and(Pay::balances())->toBe([1000 => 120, 1100 => 500, 2200 => 120, 2210 => 500])
            ->and($account->account_last4)->toBe('0123')->and(DB::table('wallet_payouts')->where('id', $account->id)->value('account_enc'))->not->toContain('1234567890123')
            ->and(PayoutAccount::read($account->refresh()->account_enc))->toBe(['bank' => 'Sample Bank', 'branch' => 'Mirpur', 'number' => '1234567890123'])
            // The owner of a stolen login hears of it by SMS too.
            ->and(AccessFixtures::notices($this->user, 'security.wallet_payout_asked'))->toBe(1)->and(DB::table('message_logs')->where('template_key', 'security.wallet_payout_asked')->where('channel', 'sms')->count())->toBe(1)
            ->and(Back::told($this->ann))->toContain(MoneyNotices::FOR_FINANCE_REQUEST);
    });

    it('is paid by hand after 48 hours, never before, with the reference of the bank', function (): void {
        $account = ($this->ask)(620, withAccount: true)[1];
        ($this->both)($account, 'pay');
        expect($account->refresh()->status)->toBe('approved')->and(Pay::balances())->toBe([1000 => 120, 1100 => 500, 2210 => 620]);

        $paid = fn () => app(DecideWalletPayout::class)->paid($this->ann, $account->id, 'BEFTN 4711');
        $this->clock->advance('47 hours');
        expect(Pay::problem($paid)->problem)->toBe('payout_too_early');
        $this->clock->advance('1 hour');
        $paid();
        expect($account->refresh())->status->toBe('paid')->reference->toBe('BEFTN 4711')->and(Pay::balances())->toBe([1100 => 500, 2210 => 500])
            ->and(Pay::problem($paid)->problem)->toBe('nothing_waits');
    });

    it('goes back into the wallet when it did not arrive or came back, and two people say so', function (string $what): void {
        $account = ($this->ask)(620, withAccount: true)[1];
        ($this->both)($account, 'pay');
        $this->clock->advance('48 hours');
        if ($what === 'returned') {
            app(DecideWalletPayout::class)->paid($this->ann, $account->id, 'BEFTN 4711');
        }
        ($this->both)($account, $what);
        expect($account->refresh())->status->toBe($what === 'returned' ? 'paid' : 'failed')->and($account->returned_at !== null)->toBe($what === 'returned')
            ->and(Pay::balances())->toBe([1000 => 120, 1100 => 500, 2200 => 120, 2210 => 500])->and(Back::told($this->user))->toContain(MoneyNotices::PAYOUT_BACK)
            ->and(Pay::problem(fn () => app(DecideWalletPayout::class)->ask($this->ann, $account->id, $what, 'The very same once more.'))->problem)->toBe('nothing_waits');
    })->with(['failed', 'returned']);

    it('stays in the wallet when somebody says no', function (string $who): void {
        $account = ($this->ask)(620, withAccount: true)[1];
        $who === 'the second person' ? ($this->both)($account, 'pay', agrees: false) : app(DecideWalletPayout::class)->refuse($this->ann, $account->id);
        expect($account->refresh()->status)->toBe('refused')->and(Pay::balances())->toBe([1000 => 120, 1100 => 500, 2200 => 120, 2210 => 500])
            ->and(Back::told($this->user))->toContain(MoneyNotices::PAYOUT_REFUSED);
    })->with(['the first person', 'the second person']);

    it('is stopped by its owner, until the 48 hours are over and by nobody else', function (bool $isAgreed): void {
        $account = ($this->ask)(620, withAccount: true)[1];
        $isAgreed ? ($this->both)($account, 'pay') : app(DecideWalletPayout::class)->ask($this->ann, $account->id, 'pay', 'The name on the account is right.');
        [$stranger] = BookingFixtures::signedUp();
        expect(fn () => app(StopWalletPayout::class)->handle($stranger, $account->id))->toThrow(NotFoundHttpException::class);

        app(StopWalletPayout::class)->handle($this->user, $account->id);
        expect($account->refresh()->status)->toBe($isAgreed ? 'failed' : 'refused')->and(Pay::balances())->toBe([1000 => 120, 1100 => 500, 2200 => 120, 2210 => 500])
            // Nobody can agree any more.
            ->and(MoneyApproval::query()->where('status', 'pending')->count())->toBe(0);
    })->with(['nobody has agreed' => false, 'two have agreed' => true]);

    it('can not be stopped when it may have been paid already', function (): void {
        $account = ($this->ask)(620, withAccount: true)[1];
        ($this->both)($account, 'pay');
        $this->clock->advance('48 hours');
        expect(Pay::problem(fn () => app(StopWalletPayout::class)->handle($this->user, $account->id))->problem)->toBe('nothing_waits');
    });

    it('is never decided by the owner or by somebody of the family with a staff login', function (string $who): void {
        $account = ($this->ask)(620, withAccount: true)[1];
        Pay::samePhone($this->ann, $who === 'the owner' ? $this->user : BookingFixtures::caregiver($this->person, ['payments']));
        foreach ([
            fn () => app(DecideWalletPayout::class)->ask($this->ann, $account->id, 'pay', 'The name on the account is right.'),
            fn () => app(DecideWalletPayout::class)->refuse($this->ann, $account->id),
            fn () => app(DecideWalletPayout::class)->paid($this->ann, $account->id, 'BEFTN 4711'),
        ] as $do) {
            expect(Pay::problem($do)->problem)->toBe('own_money');
        }
    })->with(['the owner', 'who cares for them']);

    it('is refused at the agreement when the wallet has less by now', function (): void {
        $account = ($this->ask)(620, withAccount: true)[1];
        $next = Pay::booked($this->user, $this->person->id, BookingFixtures::slot($this->doctorId, '2027-01-18 09:00'));
        Pay::paid($this->user, $next->id, useWallet: true, shown: 380);
        expect(Pay::problem(fn () => ($this->both)($account, 'pay'))->problem)->toBe('wallet_too_low')->and($account->refresh()->status)->toBe('requested');
    });
});

describe('what goes before', function (): void {
    it('pays the open dues from the wallet first', function (): void {
        $other = Pay::booked($this->user, $this->person->id, BookingFixtures::slot($this->doctorId, '2027-01-19 09:00'));
        Pay::paid($this->user, $other->id);
        $due = Pay::pass($other, 700);
        expect(Pay::problem(fn () => ($this->ask)(500)))->problem->toBe('too_much')->facts->toBe(['left_taka' => 300])->and($due->refresh()->status)->toBe('open');

        ($this->ask)(300);
        expect($due->refresh()->status)->toBe('paid')->and(($this->rows)())->toBe([['initiated', 300, true]])->and(Pay::balances())->not->toHaveKeys([1200, 2200]);
    });

    it('is refused, and pays no due either', function (string $why): void {
        $other = Pay::booked($this->user, $this->person->id, BookingFixtures::slot($this->doctorId, '2027-01-19 09:00'));
        Pay::paid($this->user, $other->id);
        $due = null;
        $taka = 100;
        match ($why) {
            'payout_runs' => ($this->ask)(100),
            'dues_first' => $due = Pay::pass($other, 1100),
            'due_in_basket' => (function () use ($other, &$due): void {
                $due = Pay::pass($other, 700);
                $next = Pay::booked($this->user, $this->person->id, BookingFixtures::slot($this->doctorId, '2027-01-20 09:00'));
                Pay::start($this->user, $next->id, shown: 700);
            })(),
            'too_much' => $taka = 501,
        };
        $before = [Pay::balances(), ($this->rows)()];
        expect(Pay::problem(fn () => ($this->ask)($taka))->problem)->toBe($why)->and([Pay::balances(), ($this->rows)()])->toBe($before)->and($due?->refresh()->status)->toBe($due === null ? null : 'open');
    })->with(['payout_runs', 'dues_first', 'due_in_basket', 'too_much']);
});
