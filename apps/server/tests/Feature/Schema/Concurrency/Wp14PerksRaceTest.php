<?php

declare(strict_types=1);

use App\Core\Auth\Contracts\PermissionLookup;
use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Accounts\Support\AccountPermissions;
use App\Modules\Booking\Jobs\ReleaseUnpaidBookingsJob;
use App\Modules\Booking\Models\Booking;
use App\Modules\Payments\Actions\Checkout\LetGoOfBasket;
use App\Modules\Payments\Actions\Refunds\RefundByHand;
use App\Modules\Payments\Models\Checkout;
use App\Modules\Payments\Models\MoneyApproval;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Support\HandRefund;
use App\Modules\Perks\Actions\CountPerks;
use App\Modules\Perks\Actions\PayInvites;
use App\Modules\Perks\Actions\RedeemInvite;
use App\Modules\Perks\Actions\SaveCoupon;
use App\Modules\Perks\Models\Coupon;
use App\Modules\Perks\Models\InviteRedemption;
use App\Modules\Perks\Models\LoyaltyStatus;
use App\Modules\Perks\Models\PerkCredit;
use App\Modules\Perks\Models\TokenLot;
use App\Modules\Perks\Support\InviteCodes;
use App\Modules\Perks\Support\TokenPurse;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\PayFixtures as Pay;
use Tests\Support\PerkFixtures as Perks;
use Tests\Support\RacePair;

/*
 * The races of discounts (plan-WP-14, R1, R2, R4 to R6, R15, R16): two connections that commit, at READ COMMITTED and at REPEATABLE READ. Whoever
 * wins, a code is used as often as it may be, a token once, and nothing comes back twice. The races of earning stand below.
 */

beforeEach(function (): void {
    $this->clock = TestClock::install('2027-01-15 06:00:00');
    Queue::fake();
    // The roles are not what is raced, and this database holds none: every key that is asked for is given here.
    app()->bind(PermissionLookup::class, fn (): PermissionLookup => new class implements PermissionLookup
    {
        public function permissionsFor(User $user): array
        {
            return [AccountPermissions::ACTING_FOR, 'payments.refunds.issue', 'perks.settings.manage', 'settings.edit'];
        }
    });
    $this->pair = new RacePair;
    $this->patient = fn (string $at): array => $this->pair->committed(function () use ($at): array {
        [$user, $person] = BookingFixtures::patient();

        return [$user, Pay::booked($user, $person->id, BookingFixtures::slot($this->doctor, $at))];
    });
    $this->doctor = $this->pair->committed(function (): string {
        BookingFixtures::shop();
        Pay::books();

        return CalendarFixtures::doctor();
    });
    [$this->user, $this->booking] = ($this->patient)('2027-01-17 09:00');
    $this->start = static fn (User $user, Booking $booking, int $shown, ?string $code = null, int $tokenTaka = 0): Closure => static fn (): string => Perks::start($user, $booking->id, $shown, $code, $tokenTaka)->paymentId === null ? 'free' : 'at the bank';
    $this->discounts = fn (): array => $this->pair->on(fn (): array => ['uses' => Perks::uses(), 'holds' => Perks::holds()]);
});

afterEach(function (): void {
    $this->pair->on(fn () => DB::table('ledger_balances')->delete());
    $this->pair->down();
});

it('R1: one use is left and two people take it: one gets it', function (string $level): void {
    $this->pair->committed(fn () => Perks::coupon(['max_uses' => 1]));
    [$other, $theirs] = ($this->patient)('2027-01-18 09:00');

    $answer = $this->pair->raceThenAgain($level, ($this->start)($this->user, $this->booking, 450, 'WELCOME50'), ($this->start)($other, $theirs, 450, 'WELCOME50'));

    expect($answer)->toBe(['waited' => true, 'value' => null, 'error' => 'coupon_used_up'])->and(($this->discounts)()['uses'])->toBe(['open' => 1]);
})->with(RacePair::LEVELS);

it('R2: the same tokens for two bookings: one gets them', function (string $level): void {
    $this->pair->committed(fn () => Perks::tokens($this->user->id, 6000));
    $second = $this->pair->committed(fn (): Booking => Pay::booked($this->user, $this->booking->person_id, BookingFixtures::slot($this->doctor, '2027-01-18 09:00')));

    $answer = $this->pair->raceThenAgain($level, ($this->start)($this->user, $this->booking, 450, null, 50), ($this->start)($this->user, $second, 450, null, 50));

    expect($answer['waited'])->toBeTrue()->and($answer['error'])->not->toBeNull()->and(($this->discounts)()['holds'])->toBe(['open' => 6000]);
})->with(RacePair::LEVELS);

it('R5: the money comes while the kept time ends: used once, whoever is first', function (string $level, bool $moneyFirst): void {
    $this->pair->committed(function (): void {
        Perks::coupon();
        Perks::tokens($this->user->id, 6000);
    });
    $id = $this->pair->on(fn (): string => (string) Perks::start($this->user, $this->booking->id, 400, 'WELCOME50', 50)->paymentId);
    $this->pair->on(fn () => Pay::press($id));
    $basketId = $this->pair->on(fn (): string => Payment::query()->findOrFail($id)->checkout_id);
    $this->clock->set($this->booking->pay_by->addSecond());
    $settles = static fn (): string => Pay::check($id)->status;
    $ends = static function () use ($basketId): string {
        app()->forgetScopedInstances();
        app()->call([new ReleaseUnpaidBookingsJob, 'handle']);

        return app(LetGoOfBasket::class)->handle($basketId) ? 'let go' : 'kept';
    };

    $answer = $moneyFirst ? $this->pair->raceThenAgain($level, $settles, $ends) : $this->pair->raceThenAgain($level, $ends, $settles);
    $left = $this->pair->on(fn (): int => TokenLot::query()->where('user_id', $this->user->id)->sole()->remaining);
    $holds = ($this->discounts)()['holds'];

    // When the end was first, the money takes the code and the tokens again by the rules of today.
    expect($answer['error'])->toBeNull()->and($answer['value'])->toBe($moneyFirst ? 'kept' : 'paid')->and($left)->toBe(0)->and($holds['spent'])->toBe(6000)
        ->and($holds)->not->toHaveKey('open')->and(($this->discounts)()['uses']['open'])->toBe(1);
})->with(RacePair::LEVELS)->with(['the money first' => true, 'the end first' => false]);

it('R6: late money against somebody who takes the last use: paid with it, or all of the money goes back', function (string $level, bool $moneyFirst): void {
    $this->pair->committed(fn () => Perks::coupon(['max_uses' => 1]));
    $id = $this->pair->on(fn (): string => (string) Perks::start($this->user, $this->booking->id, 450, 'WELCOME50')->paymentId);
    $this->pair->on(fn () => Pay::press($id));
    $basketId = $this->pair->on(fn (): string => Payment::query()->findOrFail($id)->checkout_id);
    $this->clock->set($this->booking->pay_by->addSecond());
    $this->pair->on(fn (): bool => app(LetGoOfBasket::class)->handle($basketId));
    // Booked after that moment, or their own kept time is over too.
    [$other, $theirs] = ($this->patient)('2027-01-18 09:00');
    $settles = static fn (): string => trim(Pay::check($id)->status.' '.Pay::check($id)->unused_reason);
    $takes = ($this->start)($other, $theirs, 450, 'WELCOME50');

    $answer = $moneyFirst ? $this->pair->raceThenAgain($level, $settles, $takes) : $this->pair->raceThenAgain($level, $takes, $settles);

    expect([$answer['value'], $answer['error']])->toBe($moneyFirst ? [null, 'coupon_used_up'] : ['paid basket_changed', null])->and(($this->discounts)()['uses']['open'])->toBe(1);
})->with(RacePair::LEVELS)->with(['the money first' => true, 'the other one first' => false]);

it('R4: two people of finance give the same consult back: the discounts come back once', function (string $level): void {
    $this->pair->committed(function (): void {
        Perks::coupon();
        Perks::tokens($this->user->id, 6000);
    });
    $id = $this->pair->on(fn (): string => (string) Perks::start($this->user, $this->booking->id, 400, 'WELCOME50', 50)->paymentId);
    $this->pair->on(function () use ($id): void {
        Pay::press($id);
        Pay::check($id);
        DB::table('bookings')->where('id', $this->booking->id)->update(['status' => 'completed']);
    });
    [$ann, $ben] = $this->pair->committed(fn (): array => User::factory()->count(2)->create()->all());
    $basketId = $this->pair->on(fn (): string => Checkout::query()->where('payer_user_id', $this->user->id)->sole()->id);
    $gives = static function (User $by) use ($basketId): bool {
        app()->forgetScopedInstances();

        return app(RefundByHand::class)->handle($by, new HandRefund($basketId, 'complaint', 'The line broke down.', null, false, 400));
    };

    $answer = $this->pair->raceThenAgain($level, static fn (): bool => $gives($ann), static fn (): bool => $gives($ben));

    expect($answer['waited'])->toBeTrue()->and($answer['error'])->not->toBeNull()
        ->and($this->pair->on(fn (): array => Perks::returned()))->toBe([['hand', 0, 50, 50]]);
})->with(RacePair::LEVELS);

it('R15: one person switches on two codes of 2,000 taka: the second one asks a second person', function (string $level): void {
    [$ann, $codes] = $this->pair->committed(function (): array {
        $ann = User::factory()->create();

        return [$ann, array_map(static fn (string $code): string => Perks::coupon(['code' => $code, 'max_uses' => 40, 'is_active' => false, 'created_by' => $ann->id])->id, ['OPENING1', 'OPENING2'])];
    });
    $on = static function (string $id) use ($ann): bool {
        app()->forgetScopedInstances();

        return app(SaveCoupon::class)->switchOn($ann, $id, 'For the opening.');
    };

    $answer = $this->pair->raceThenAgain($level, static fn (): bool => $on($codes[0]), static fn (): bool => $on($codes[1]));

    expect($answer)->toBe(['waited' => true, 'value' => false, 'error' => null])
        ->and($this->pair->on(fn (): array => Coupon::query()->whereIn('id', $codes)->orderBy('code')->pluck('is_active')->all()))->toBe([true, false])
        ->and($this->pair->on(fn (): int => MoneyApproval::query()->where('subject_id', $codes[1])->where('status', 'pending')->count()))->toBe(1);
})->with(RacePair::LEVELS);

it('R16: the terms change in the moment somebody asks for the code: what is asked for is what stands there', function (string $level, bool $asksFirst): void {
    [$ann, $id] = $this->pair->committed(function (): array {
        $ann = User::factory()->create();

        return [$ann, Perks::coupon(['max_uses' => 41, 'is_active' => false, 'created_by' => $ann->id])->id];
    });
    $asks = static function () use ($ann, $id): bool {
        app()->forgetScopedInstances();

        return app(SaveCoupon::class)->switchOn($ann, $id, 'For the opening.');
    };
    $changes = static fn (): int => DB::update('UPDATE coupons SET value_taka = 100 WHERE id = ?', [$id]);

    $answer = $asksFirst ? $this->pair->raceThenAgain($level, $asks, $changes) : $this->pair->raceThenAgain($level, $changes, $asks);

    expect($answer)->toBe(['waited' => true, 'value' => $asksFirst ? null : false, 'error' => $asksFirst ? '23514' : null])
        ->and($this->pair->on(fn (): array => [Coupon::query()->sole()->value_taka, MoneyApproval::query()->sole()->amount_taka]))->toBe($asksFirst ? [50, 2050] : [100, 4100]);
})->with(RacePair::LEVELS)->with(['the question first' => true, 'the change first' => false]);

/*
 * The races of earning (WP-14b). The database asks its own clock about months and days here, so these run today and not in January 2027.
 */
describe('earning', function (): void {
    beforeEach(function (): void {
        // The installed clock stops every now() of PHP, so the real time is asked of PHP itself.
        $this->clock->set(CarbonImmutable::instance(new DateTimeImmutable));
        $this->credits = fn (int ...$taka): array => $this->pair->committed(function () use ($taka): array {
            return array_map(fn (int $one): PerkCredit => Perks::finished($this->user, $one), $taka);
        });
        $this->count = static fn (PerkCredit $credit): Closure => static function () use ($credit): ?string {
            app()->forgetScopedInstances();

            return app(CountPerks::class)->handle($credit->id);
        };
        $this->tokens = fn (?string $userId = null): array => $this->pair->on(fn (): array => TokenLot::query()->where('user_id', $userId ?? $this->user->id)->orderBy('id')->get()
            ->map(static fn (TokenLot $lot): array => [$lot->amount, $lot->remaining, $lot->expired_tokens])->all());
        /** Friends of these inviters whose consult counted last month, each with this phone. */
        $this->friends = fn (array $inviters, ?string $phone = null): array => $this->pair->committed(fn (): array => array_map(function (User $inviter) use ($phone): InviteRedemption {
            $friend = User::factory()->create();
            $credit = Perks::finished($friend);
            app()->forgetScopedInstances();
            app(CountPerks::class)->handle($credit->id);
            Perks::past('perk_credits', $credit->id, ['counted_at' => CarbonImmutable::now('Asia/Dhaka')->startOfMonth()->subDay()->utc()]);

            return InviteRedemption::query()->create(['invite_code_id' => InviteCodes::of($inviter->id)->id, 'invitee_user_id' => $friend->id,
                'device_fingerprint_hash' => $phone === null ? null : hash('sha256', $phone, true)]);
        }, $inviters));
        $this->pay = static fn (string $codeId): Closure => static function () use ($codeId): string {
            app()->forgetScopedInstances();
            app(PayInvites::class)->handle($codeId, CarbonImmutable::now('Asia/Dhaka')->startOfMonth());

            return 'asked';
        };
        $this->paid = fn (): int => $this->pair->on(fn (): int => InviteRedemption::query()->whereNotNull('qualified_at')->count());
    });

    it('R3: a lot ends while a payment puts it aside: one of them, never both', function (string $level, bool $endFirst): void {
        // Three seconds good for the database; the clock of the payment stands still, so it still sees them.
        $lot = $this->pair->committed(fn (): TokenLot => Perks::tokens($this->user->id, 6000, now()->addSeconds(3)->toIso8601String()));
        $end = function (): int {
            app()->forgetScopedInstances();
            $before = $this->clock->now();
            $this->clock->set($before->addSeconds(5));
            try {
                return DB::transaction(fn (): int => app(TokenPurse::class)->end($this->user->id));
            } finally {
                $this->clock->set($before);
            }
        };
        $start = ($this->start)($this->user, $this->booking, 450, null, 50);
        if ($endFirst) {
            sleep(4); // The database asks its own clock whether the last day is over, and that one stands still once the race began.
        }
        $answer = $endFirst ? $this->pair->raceThenAgain($level, $end, $start) : $this->pair->raceThenAgain($level, $start, $end);

        [$held, $left] = $this->pair->on(fn (): array => [(int) DB::table('token_holds')->whereNull('closed_at')->sum('tokens'), $lot->refresh()->remaining]);
        expect($answer['waited'])->toBeTrue()->and([$held, $left])->toBe($endFirst ? [0, 0] : [6000, 6000]);
        if (! $endFirst) {
            expect($answer)->toBe(['waited' => true, 'value' => 0, 'error' => null]);
        }
    })->with(RacePair::LEVELS)->with(['the end first' => true, 'the payment first' => false]);

    it('R7: two workers count one basket: one lot', function (string $level): void {
        [$credit] = ($this->credits)(500);
        $answer = $this->pair->raceThenAgain($level, ($this->count)($credit), ($this->count)($credit));
        expect($answer)->toBe(['waited' => true, 'value' => null, 'error' => null])->and(($this->tokens)())->toBe([[500, 500, null]]);
    })->with(RacePair::LEVELS);

    it('R18: two consults of one person count in the same moment: the step knows both', function (string $level): void {
        [$one, $two] = ($this->credits)(500, 400);
        // The row of the step stands already: a new one would make the second wait by itself.
        $this->pair->committed(fn () => LoyaltyStatus::factory()->create(['user_id' => $this->user->id, 'tier_id' => null, 'computed_at' => now()->subDay()]));
        $answer = $this->pair->raceThenAgain($level, ($this->count)($one), ($this->count)($two));
        expect($answer)->toBe(['waited' => true, 'value' => $this->user->id, 'error' => null])
            ->and($this->pair->on(fn (): array => [(int) DB::table('loyalty_status')->value('spend_taka_window'), (int) DB::table('loyalty_status')->value('paid_consults_window')]))->toBe([900, 2]);
    })->with(RacePair::LEVELS);

    it('R8: two friends count at the last reward of the inviter: one is paid', function (string $level): void {
        $this->pair->committed(fn () => Pay::set('invite.max_rewards', 1));
        [$one] = ($this->friends)([$this->user, $this->user]);
        $answer = $this->pair->raceThenAgain($level, ($this->pay)($one->invite_code_id), ($this->pay)($one->invite_code_id));
        expect($answer)->toBe(['waited' => true, 'value' => 'asked', 'error' => null])->and(($this->paid)())->toBe(1);
    })->with(RacePair::LEVELS);

    it('R10: one phone and two inviters: one reward', function (string $level): void {
        [$one, $two] = ($this->friends)([$this->user, $this->pair->committed(fn (): User => User::factory()->create())], 'one phone');
        $answer = $this->pair->raceThenAgain($level, ($this->pay)($one->invite_code_id), ($this->pay)($two->invite_code_id));
        expect($answer)->toBe(['waited' => true, 'value' => 'asked', 'error' => null])->and(($this->paid)())->toBe(1);
    })->with(RacePair::LEVELS);

    it('R11: tokens end while a consult of the same person counts: both are done', function (string $level, bool $endFirst): void {
        [$credit] = ($this->credits)(500);
        $this->pair->committed(function (): void {
            $lot = Perks::tokens($this->user->id, 1000);
            Pay::commitChecks();
            Perks::past('token_lots', $lot->id, ['expires_at' => now()->subMinute()]);
        });
        $end = fn (): int => DB::transaction(fn (): int => app(TokenPurse::class)->end($this->user->id));
        $count = ($this->count)($credit);
        $endFirst ? $this->pair->raceThenAgain($level, $end, $count) : $this->pair->raceThenAgain($level, $count, $end);
        $tokens = ($this->tokens)();
        sort($tokens);
        expect($tokens)->toBe([[500, 500, null], [1000, 0, 1000]]);
    })->with(RacePair::LEVELS)->with(['the end first' => true, 'the counting first' => false]);

    it('R12: two people take the code of each other: one can', function (string $level): void {
        [$other, $mine, $theirs] = $this->pair->committed(function (): array {
            $other = User::factory()->create();

            return [$other, InviteCodes::of($this->user->id)->code, InviteCodes::of($other->id)->code];
        });
        $takes = static fn (User $who, string $code): Closure => static function () use ($who, $code): string {
            app()->forgetScopedInstances();
            app(RedeemInvite::class)->handle($who, $code, null);

            return 'taken';
        };
        $answer = $this->pair->raceThenAgain($level, $takes($this->user, $theirs), $takes($other, $mine));
        expect($answer['error'])->toBe('invite_wrong')->and($this->pair->on(fn (): int => InviteRedemption::query()->count()))->toBe(1);
    })->with(RacePair::LEVELS);

    it('R14 and R17: money goes back while the consult counts or the inviter is paid: only for what is still here', function (string $level, bool $isInvite): void {
        if ($isInvite) {
            [$invite] = ($this->friends)([$this->user]);
            $basketId = $this->pair->on(fn (): string => Checkout::query()->where('payer_user_id', $invite->invitee_user_id)->sole()->id);
            $second = ($this->pay)($invite->invite_code_id);
        } else {
            [$credit] = ($this->credits)(500);
            [$basketId, $second] = [$credit->checkout_id, ($this->count)($credit)];
        }
        $all = static function () use ($basketId): string {
            DB::transaction(static function () use ($basketId): void {
                Perks::past('checkouts', $basketId, ['status' => 'refunded', 'refunded_taka' => 500]);
            });

            return 'all back';
        };
        $answer = $this->pair->raceThenAgain($level, $all, $second);
        expect($answer['waited'])->toBeTrue()->and($answer['error'])->toBeNull();
        $isInvite ? expect(($this->paid)())->toBe(0) : expect($this->pair->on(fn (): string => $credit->refresh()->state))->toBe('dropped')->and(($this->tokens)())->toBe([]);
    })->with(RacePair::LEVELS)->with(['a consult that counts' => false, 'an inviter who is paid' => true]);
});
