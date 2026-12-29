<?php

declare(strict_types=1);

use App\Modules\Payments\Actions\Approvals\DecideApproval;
use App\Modules\Payments\Actions\Dues\WaiveDue;
use App\Modules\Payments\Actions\Refunds\RefundByHand;
use App\Modules\Payments\Actions\Wallet\AdjustWallet;
use App\Modules\Payments\Models\Checkout;
use App\Modules\Payments\Models\MoneyApproval;
use App\Modules\Payments\Models\PatientDue;
use App\Modules\Payments\Models\WalletAdjustment;
use App\Modules\Payments\Support\HandRefund;
use App\Modules\Payments\Support\MoneyNotices;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\AccessFixtures;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\OfficeFixtures;
use Tests\Support\PayFixtures as Pay;
use Tests\Support\RefundFixtures as Back;

uses(RefreshDatabase::class);

/*
 * What finance does by hand with a wallet and with a due (plan-WP-13 decisions 30 and 33, P12, P19). One person alone up to 2,000 taka,
 * counted over 24 hours for one payer: refunds by hand, goodwill, corrections and waived dues in one sum.
 */

const HAND13_WHY = 'The call broke down twice.';

beforeEach(function (): void {
    $this->clock = Pay::boot();
    [$this->ann, $this->bob] = [OfficeFixtures::office(['FIN'], 'Ann Office'), OfficeFixtures::office(['FIN'], 'Bob Office')];
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->booking = Pay::booked($this->user, $this->person->id, BookingFixtures::slot(CalendarFixtures::doctor(), '2027-01-17 09:00'));
    $this->adjust = function (string $direction, int $taka, $by = null): bool {
        app()->forgetScopedInstances();

        return tap(app(AdjustWallet::class)->handle($by ?? $this->ann, $this->user->id, $direction, $taka, HAND13_WHY), static fn () => Pay::commitChecks());
    };
    $this->waive = function (PatientDue $due, $by = null): bool {
        app()->forgetScopedInstances();

        return tap(app(WaiveDue::class)->handle($by ?? $this->ann, $due->id, HAND13_WHY), static fn () => Pay::commitChecks());
    };
    $this->answer = function ($by, bool $agrees = true): void {
        app()->forgetScopedInstances();
        app(DecideApproval::class)->handle($by, MoneyApproval::query()->where('status', 'pending')->sole()->id, $agrees);
        Pay::commitChecks();
    };
    $this->due = function (int $newTaka = 700): PatientDue {
        Pay::paid($this->user, $this->booking->id);

        return Pay::pass($this->booking->refresh(), $newTaka);
    };
});

describe('a wallet', function (): void {
    it('gets goodwill, and a mistake is taken out again', function (): void {
        expect(($this->adjust)('up', 300))->toBeTrue()->and(Pay::balances())->toBe([2200 => 300, 5150 => 300]);
        expect(($this->adjust)('down', 100))->toBeTrue()->and(Pay::balances())->toBe([2200 => 200, 5150 => 200])
            ->and(WalletAdjustment::query()->orderBy('id')->get(['direction', 'amount_taka', 'reason', 'made_by', 'agreed_by'])->map->getAttributes()->all())->toBe([
                ['direction' => 'up', 'amount_taka' => 300, 'reason' => HAND13_WHY, 'made_by' => $this->ann->id, 'agreed_by' => null],
                ['direction' => 'down', 'amount_taka' => 100, 'reason' => HAND13_WHY, 'made_by' => $this->ann->id, 'agreed_by' => null],
            ])->and(Back::told($this->user))->toBe([MoneyNotices::WALLET_CHANGED, MoneyNotices::WALLET_CHANGED])
            // The sentence stands in the row, where it can be erased one day, and nowhere else.
            ->and(AccessFixtures::audits('wallet.adjusted'))->toHaveCount(2)->and(Back::written())->not->toContain(HAND13_WHY);
    });

    it('never goes below zero', function (): void {
        ($this->adjust)('up', 300);
        expect(Pay::problem(fn () => ($this->adjust)('down', 301))->problem)->toBe('wallet_too_low')->and(Pay::balances())->toBe([2200 => 300, 5150 => 300]);
    });

    it('needs a second person above the limit, also in small steps on one day', function (): void {
        foreach ([900, 900] as $taka) {
            ($this->adjust)('up', $taka);
        }
        expect(($this->adjust)('up', 201, $this->bob))->toBeFalse()->and(Pay::balances())->toBe([2200 => 1800, 5150 => 1800]);
        expect(Pay::problem(fn () => ($this->answer)($this->bob))->problem)->toBe('second_person_same');
        ($this->answer)($this->ann);
        expect(Pay::balances())->toBe([2200 => 2001, 5150 => 2001])->and(WalletAdjustment::query()->orderByDesc('id')->first())->made_by->toBe($this->bob->id)->agreed_by->toBe($this->ann->id);

        $this->clock->advance('25 hours');
        expect(($this->adjust)('up', 900))->toBeTrue();
    });

    it('stays as it is after a no', function (): void {
        ($this->adjust)('up', 2001);
        ($this->answer)($this->bob, agrees: false);
        expect(Pay::balances())->toBe([])->and(Back::told($this->user))->toBe([]);
    });

    it('is asked about once more when the second person agrees: by then there may be too little in it', function (): void {
        ($this->adjust)('up', 1300);
        expect(($this->adjust)('down', 1300))->toBeFalse();
        Pay::start($this->user, $this->booking->id, useWallet: true, shown: 0);
        expect(Pay::problem(fn () => ($this->answer)($this->bob))->problem)->toBe('wallet_too_low')->and(Pay::balances()[2200])->toBe(800);
    });

    it('is never changed by its owner or by somebody of the family', function (string $who): void {
        Pay::samePhone($this->ann, $who === 'the owner' ? $this->user : BookingFixtures::caregiver($this->person, ['payments']));
        expect(Pay::problem(fn () => ($this->adjust)('up', 10))->problem)->toBe('own_money');
    })->with(['the owner', 'who cares for them']);

    it('is not touched by a colleague without the right', function (): void {
        expect(fn () => ($this->adjust)('up', 10, OfficeFixtures::office(['OPS'], 'Cem Office')))->toThrow(AuthorizationException::class);
    });
});

describe('a due', function (): void {
    it('is let go, and the loss is ours', function (): void {
        $due = ($this->due)();
        $before = Pay::balances();
        expect($before[1200])->toBe(200)->and(($this->waive)($due))->toBeTrue()
            ->and($due->refresh())->status->toBe('waived')->waived_by->toBe($this->ann->id)->waive_reason->toBe(HAND13_WHY)
            ->and(Pay::balances())->toBe(array_diff_key($before, [1200 => 0]) + [5120 => 200])
            ->and(Back::told($this->user))->toContain(MoneyNotices::DUE_WAIVED)->and(Back::written())->not->toContain(HAND13_WHY)
            ->and(Pay::problem(fn () => ($this->waive)($due))->problem)->toBe('nothing_waits');
    });

    it('needs a second person above the limit, together with what the payer got today', function (): void {
        $due = ($this->due)();
        ($this->adjust)('up', 1801);
        expect(($this->waive)($due))->toBeFalse()->and($due->refresh()->status)->toBe('open');
        ($this->answer)($this->bob);
        expect($due->refresh())->status->toBe('waived')->waived_by->toBe($this->ann->id);

        // The other way round: what was let go counts for goodwill, and for a refund by hand.
        expect(($this->adjust)('up', 1))->toBeFalse();
        expect(app(RefundByHand::class)->handle($this->ann, new HandRefund(Checkout::query()->where('purpose_type', 'booking')->sole()->id, 'admin', HAND13_WHY, 1, true, 500)))->toBeFalse();
    });

    it('is left alone while it lies in a basket at the bank', function (): void {
        $due = ($this->due)();
        $next = Pay::booked($this->user, $this->person->id, BookingFixtures::slot(CalendarFixtures::doctor(), '2027-01-18 09:00'));
        Pay::start($this->user, $next->id, shown: 700);
        expect(Pay::problem(fn () => ($this->waive)($due))->problem)->toBe('due_in_basket');
    });

    it('is not let go by a yes to another sum', function (): void {
        $due = ($this->due)();
        ($this->adjust)('up', 1900);
        ($this->waive)($due);
        // A refund took part of it off meanwhile.
        app(RefundByHand::class)->handle($this->ann, new HandRefund(Checkout::query()->sole()->id, 'admin', HAND13_WHY, 50, true, 700));
        Pay::commitChecks();
        expect($due->refresh()->owed_taka)->toBe(150)->and(Pay::problem(fn () => ($this->answer)($this->bob))->problem)->toBe('nothing_waits')->and($due->refresh()->status)->toBe('open');
    });

    it('is never let go for the own side', function (): void {
        $due = ($this->due)();
        Pay::samePhone($this->ann, BookingFixtures::caregiver($this->person, ['bookings']));
        expect(Pay::problem(fn () => ($this->waive)($due))->problem)->toBe('own_money');
    });
});
