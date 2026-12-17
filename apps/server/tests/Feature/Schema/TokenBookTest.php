<?php

declare(strict_types=1);

use App\Core\Ledger\Book;
use App\Core\Ledger\EntryKind;
use App\Core\Ledger\JournalLine;
use App\Core\Ledger\LedgerPoster;
use App\Models\User;
use App\Modules\Accounts\Models\Person;
use App\Modules\Payments\Models\Checkout;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\Refund;
use App\Modules\Perks\Models\InviteCode;
use App\Modules\Perks\Models\InviteRedemption;
use App\Modules\Perks\Models\TokenLot;
use Carbon\CarbonImmutable;
use Database\Factories\Payments\PatientDueFactory;
use Database\Factories\Perks\TokenLotFactory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * The token book (plan-WP-05 decision 6 and review item R1, BLOCKER): every lot and every T2000 movement is tied to
 * its business event, and the lots of a user always hold that user's T2000 balance. One test per R1 part; the three
 * attacks of R1 (a, b, c) are refused at COMMIT both through SET CONSTRAINTS ALL IMMEDIATE (RefreshDatabase never
 * commits) and on a connection that really commits. The two-connection races are in PerksConcurrencyTest.
 * 120 tokens = 1 taka (tokens_per_taka_snapshot 120), so a 20 taka token discount spends exactly 2,400 tokens.
 */

function tokenBookCommitChecks(): void
{
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
}

/** $write is refused when the deferred checks fire (as at COMMIT); the checks are deferred again afterwards. */
function tokenBookRefusesAtCommit(Closure $write, string $message): void
{
    schemaRefuses(function () use ($write): void {
        DB::statement('SET CONSTRAINTS ALL DEFERRED');
        $write();
        tokenBookCommitChecks();
    }, $message);
    DB::statement('SET CONSTRAINTS ALL DEFERRED');
}

function tokenBookAcceptsAtCommit(Closure $write): void
{
    schemaAccepts(function () use ($write): void {
        DB::statement('SET CONSTRAINTS ALL DEFERRED');
        $write();
        tokenBookCommitChecks();
    });
    DB::statement('SET CONSTRAINTS ALL DEFERRED');
}

/** Runs $write in a transaction on a connection that really commits; returns the error text, or null when it committed. */
function tokenBookOnCommittingConnection(Closure $write): ?string
{
    config(['database.connections.token_book_commit' => config('database.connections.'.config('database.default'))]);
    DB::purge('token_book_commit');
    $default = DB::getDefaultConnection();
    DB::setDefaultConnection('token_book_commit');
    try {
        DB::connection('token_book_commit')->transaction($write);

        return null;
    } catch (Throwable $e) {
        return $e->getMessage();
    } finally {
        DB::setDefaultConnection($default);
    }
}

/** Removes every row committed on the committing connection since $marker (a UUIDv7), triggers off for that session only. */
function tokenBookCleanupSince(string $marker): void
{
    $db = DB::connection('token_book_commit');
    $db->statement('SET session_replication_role = replica');
    $tables = $db->select("SELECT c.relname FROM pg_class c
        JOIN pg_namespace n ON n.oid = c.relnamespace
        JOIN pg_attribute a ON a.attrelid = c.oid AND a.attname = 'id' AND a.atttypid = 'uuid'::regtype
        WHERE n.nspname = current_schema() AND c.relkind IN ('r', 'p') AND NOT c.relispartition");
    foreach ($tables as $table) {
        $db->delete("DELETE FROM \"{$table->relname}\" WHERE id >= ?::uuid", [$marker]);
    }
    $db->delete('DELETE FROM ledger_balances WHERE account_id >= ?::uuid', [$marker]);
    $db->statement('SET session_replication_role = DEFAULT');
}

function tokenBookPersonOf(string $userId): string
{
    return (string) (Person::query()->where('user_id', $userId)->value('id')
        ?? Person::factory()->create(['user_id' => $userId])->getKey());
}

/** A paid checkout of the user, paid in full by one gateway payment (so the WP-04 settle check holds at commit). */
function tokenBookPaidCheckout(string $userId, array $attributes = []): Checkout
{
    $checkout = Checkout::factory()->paid()->create([
        'person_id' => tokenBookPersonOf($userId),
        'payer_user_id' => $userId,
        ...$attributes,
    ]);
    if ((int) $checkout->total_taka > 0) {
        Payment::factory()->paid()->create(['checkout_id' => $checkout->id, 'amount_taka' => $checkout->total_taka]);
    }

    return $checkout;
}

/** A paid 500 taka checkout of the user with a 20 taka token discount: 2,400 tokens spent at 120 tokens per taka. */
function tokenBookTokenCheckout(string $userId, string $status = 'paid'): Checkout
{
    $attributes = ['subtotal_taka' => 500, 'token_discount_taka' => 20, 'tokens_per_taka_snapshot' => 120,
        'tokens_spent' => 2400, 'total_taka' => 480];

    return $status === 'paid'
        ? tokenBookPaidCheckout($userId, $attributes)
        : Checkout::factory()->create(['person_id' => tokenBookPersonOf($userId), 'payer_user_id' => $userId, ...$attributes]);
}

/** Row 1t: the redeem entry of a checkout, debiting $from's T2000 (the payer by default). */
function tokenBookRedeemEntry(Checkout $checkout, int $tokens, ?string $from = null): string
{
    return app(LedgerPoster::class)->post(Book::RewardTokens, EntryKind::CheckoutSettled, 'checkout', (string) $checkout->id, [
        JournalLine::debit(TokenLotFactory::account('T2000-user-tokens', $from ?? (string) $checkout->payer_user_id), $tokens),
        JournalLine::credit(TokenLotFactory::account('T3000-tokens-redeemed'), $tokens),
    ])->id;
}

/** Row 14t: a token_expire entry of a lot, debiting the lot owner's T2000 by $tokens. */
function tokenBookExpireEntry(TokenLot $lot, int $tokens): string
{
    return app(LedgerPoster::class)->post(Book::RewardTokens, EntryKind::TokenExpire, 'token_lot', (string) $lot->id, [
        JournalLine::debit(TokenLotFactory::account('T2000-user-tokens', (string) $lot->user_id), $tokens),
        JournalLine::credit(TokenLotFactory::account('T3100-tokens-expired'), $tokens),
    ])->id;
}

/** A token-book entry with no T2000 line at all (T1000 Dr / T3000 Cr): an entry that backs no lot. */
function tokenBookLotlessEntry(EntryKind $kind, string $sourceType, string $sourceId, int $tokens): string
{
    return app(LedgerPoster::class)->post(Book::RewardTokens, $kind, $sourceType, $sourceId, [
        JournalLine::debit(TokenLotFactory::account('T1000-tokens-issued'), $tokens),
        JournalLine::credit(TokenLotFactory::account('T3000-tokens-redeemed'), $tokens),
    ])->id;
}

/** A lot of the user resting on a given entry (the factory's own earn entry is skipped). */
function tokenBookLot(string $userId, string $entryId, int $amount, array $attributes = []): TokenLot
{
    return TokenLot::factory()->create([
        'user_id' => $userId,
        'earned_entry_id' => $entryId,
        'amount' => $amount,
        ...$attributes,
    ]);
}

/** A refund_reissue lot of $amount tokens for the refund's payer, on its own 'refund' entry (rows 6t / 7t). */
function tokenBookReissueLot(string $userId, string $refundId, int $amount): TokenLot
{
    $entry = TokenLotFactory::earn($userId, $amount, EntryKind::Refund, 'refund', $refundId);

    return tokenBookLot($userId, $entry, $amount, ['source' => 'refund_reissue', 'shop_order_ref' => null]);
}

/** A user with one committed-in-this-test full lot of $amount tokens, earned on a shop purchase. */
function tokenBookUserWithLot(int $amount = 1000, array $attributes = []): TokenLot
{
    return TokenLot::factory()->create(['amount' => $amount, ...$attributes]);
}

function tokenBookBalance(string $userId): int
{
    return (int) DB::scalar("SELECT coalesce(sum(l.credit_amount - l.debit_amount), 0) FROM journal_lines l
        JOIN ledger_accounts a ON a.id = l.account_id
        WHERE a.code = 'T2000-user-tokens' AND a.owner_type = 'user' AND a.owner_id = ?", [$userId]);
}

describe('the full flow holds the book (decision 6, rows 13t, 1t, 14t, 6t, 15)', function (): void {
    it('earns on a service and a shop purchase, redeems across two lots, expires one, re-issues on a refund and rewards an invite', function (): void {
        $user = (string) User::factory()->create()->id;

        // 13t: two service purchases (paid checkouts) and a shop purchase each earn one lot; the older service lot is
        // already past its expiry (a lot past its expiry is never spent, verifier round 1 LOW 3).
        $purchase = tokenBookPaidCheckout($user);
        $serviceLot = tokenBookLot($user, TokenLotFactory::earn($user, 1400, EntryKind::TokenEarn, 'checkout', (string) $purchase->id), 1400, [
            'source' => 'service_purchase', 'shop_order_ref' => null, 'source_checkout_id' => $purchase->id]);
        $oldPurchase = tokenBookPaidCheckout($user);
        $oldLot = tokenBookLot($user, TokenLotFactory::earn($user, 600, EntryKind::TokenEarn, 'checkout', (string) $oldPurchase->id), 600, [
            'source' => 'service_purchase', 'shop_order_ref' => null, 'source_checkout_id' => $oldPurchase->id,
            'expires_at' => CarbonImmutable::now()->subMinute()]);
        $shopLot = tokenBookUserWithLot(1000, ['user_id' => $user]);

        // 1t: a 20 taka token discount spends 2,400 tokens: the shop lot, then the 1,400 of the service lot.
        $redeemCheckout = tokenBookTokenCheckout($user);
        tokenBookRedeemEntry($redeemCheckout, 2400);
        $shopLot->update(['remaining' => 0]);
        $serviceLot->update(['remaining' => 0]);

        // 14t: the old lot is past its expiry: it gives up exactly the 600 it holds.
        $oldLot->refresh()->update(['remaining' => 0, 'expired_tokens' => 600]);
        tokenBookExpireEntry($oldLot, 600);

        // 6t: a refund releases the 20 taka of token discount: up to 2,400 tokens come back as a new lot.
        $payment = Payment::query()->where('checkout_id', $redeemCheckout->id)->value('id');
        $refund = Refund::factory()->walkedTo('succeeded')->create(['checkout_id' => $redeemCheckout->id, 'payment_id' => $payment, 'token_released_taka' => 20,
            'completed_at' => CarbonImmutable::now()]);
        tokenBookReissueLot($user, (string) $refund->id, 2400);

        // 15: an invite reward credits the inviter and the invitee, one lot each, on one entry.
        $code = InviteCode::factory()->create(['user_id' => $user]);
        $invitee = (string) User::factory()->create()->id;
        $redemption = InviteRedemption::factory()->create(['invite_code_id' => $code->id, 'invitee_user_id' => $invitee,
            'qualified_at' => CarbonImmutable::now()]);
        $reward = app(LedgerPoster::class)->post(Book::RewardTokens, EntryKind::InviteReward, 'invite_redemption', (string) $redemption->id, [
            JournalLine::debit(TokenLotFactory::account('T1000-tokens-issued'), 9000),
            JournalLine::credit(TokenLotFactory::account('T2000-user-tokens', $user), 6000),
            JournalLine::credit(TokenLotFactory::account('T2000-user-tokens', $invitee), 3000),
        ])->id;
        $redemption->update(['reward_entry_id' => $reward]);
        tokenBookLot($user, $reward, 6000, ['source' => 'invite', 'shop_order_ref' => null]);
        tokenBookLot($invitee, $reward, 3000, ['source' => 'invite', 'shop_order_ref' => null]);

        tokenBookCommitChecks();

        expect(tokenBookBalance($user))->toBe(8400)
            ->and((int) TokenLot::query()->where('user_id', $user)->sum('remaining'))->toBe(8400)
            ->and(tokenBookBalance($invitee))->toBe(3000)
            ->and($oldLot->refresh()->expired_tokens)->toBe(600);
    });
});

describe('R1 attack (a): an old lot cut and a new lot on an entry that backs no lot (tokens dodge expiry)', function (): void {
    it('is refused at commit (SET CONSTRAINTS)', function (): void {
        $lot = tokenBookUserWithLot(1000);
        tokenBookCommitChecks();

        tokenBookRefusesAtCommit(function () use ($lot): void {
            $lot->refresh()->update(['remaining' => 900]);
            $entry = tokenBookLotlessEntry(EntryKind::TokenEarn, 'shop_order', (string) Str::uuid7(), 100);
            tokenBookLot((string) $lot->user_id, $entry, 100, ['expires_at' => CarbonImmutable::now()->addYears(5)]);
        }, 'holds 100 tokens but its entry credits 0 to the user\'s T2000');
    });

    it('is refused on a committing connection, the old entry made in an earlier transaction', function (): void {
        $marker = (string) Str::uuid7();
        try {
            $lotId = $user = $oldEntry = '';
            $setup = tokenBookOnCommittingConnection(function () use (&$lotId, &$user, &$oldEntry): void {
                $lot = tokenBookUserWithLot(1000);
                [$lotId, $user] = [(string) $lot->id, (string) $lot->user_id];
                $oldEntry = tokenBookLotlessEntry(EntryKind::TokenEarn, 'shop_order', (string) Str::uuid7(), 100);
            });
            expect($setup)->toBeNull();

            $attack = tokenBookOnCommittingConnection(function () use ($lotId, $user, $oldEntry): void {
                TokenLot::query()->whereKey($lotId)->firstOrFail()->update(['remaining' => 900]);
                tokenBookLot($user, $oldEntry, 100, ['expires_at' => CarbonImmutable::now()->addYears(5)]);
            });
            expect($attack)->toContain('was made in an earlier transaction');

            // Without the new lot the cut alone is refused by the totals at COMMIT.
            $cutOnly = tokenBookOnCommittingConnection(function () use ($lotId): void {
                TokenLot::query()->whereKey($lotId)->firstOrFail()->update(['remaining' => 900]);
            });
            expect($cutOnly)->toContain('the lots hold 900 tokens but the T2000 account holds 1000');
        } finally {
            tokenBookCleanupSince($marker);
        }
    });
});

describe('R1 attack (b): a refund_reissue lot linked to nothing, uncapped', function (): void {
    it('is refused at commit (SET CONSTRAINTS)', function (): void {
        $user = (string) User::factory()->create()->id;

        tokenBookRefusesAtCommit(fn () => tokenBookReissueLot($user, (string) Str::uuid7(), 50000),
            'its entry is not the token re-issue of a refund of a checkout paid by user');
    });

    it('is refused on a committing connection', function (): void {
        $error = tokenBookOnCommittingConnection(function (): void {
            tokenBookReissueLot((string) User::factory()->create()->id, (string) Str::uuid7(), 50000);
        });

        expect($error)->toContain('its entry is not the token re-issue of a refund of a checkout paid by user');
    });

    it('caps a re-issue at token_released_taka x tokens_per_taka_snapshot of that refund', function (): void {
        $user = (string) User::factory()->create()->id;
        $lot = tokenBookUserWithLot(2400, ['user_id' => $user]);
        $checkout = tokenBookTokenCheckout($user);
        tokenBookRedeemEntry($checkout, 2400);
        $lot->update(['remaining' => 0]);
        $payment = Payment::query()->where('checkout_id', $checkout->id)->value('id');
        $refund = Refund::factory()->walkedTo('succeeded')->create(['checkout_id' => $checkout->id, 'payment_id' => $payment, 'token_released_taka' => 20,
            'completed_at' => CarbonImmutable::now()]);
        tokenBookCommitChecks();

        tokenBookRefusesAtCommit(fn () => tokenBookReissueLot($user, (string) $refund->id, 2401),
            're-issues 2401 tokens, more than the refund released (20 taka x 120 tokens per taka)');
        tokenBookAcceptsAtCommit(fn () => tokenBookReissueLot($user, (string) $refund->id, 2400));
    });

    it('re-issues only to the payer, and nothing on a rejected refund', function (): void {
        $user = (string) User::factory()->create()->id;
        // A checkout with a 20 taka token discount: its live refunds may release at most 20 taka (departure 51), so the
        // rejected refund is made (and rejected) before the live one.
        [$checkout, $payment] = tokenBookRedeemedCheckout($user);
        $rejected = Refund::factory()->walkedTo('rejected')->create(['checkout_id' => $checkout->id, 'payment_id' => $payment, 'token_released_taka' => 20]);
        $refund = Refund::factory()->create(['checkout_id' => $checkout->id, 'payment_id' => $payment, 'token_released_taka' => 20]);
        tokenBookCommitChecks();

        tokenBookRefusesAtCommit(fn () => tokenBookReissueLot((string) User::factory()->create()->id, (string) $refund->id, 10),
            'its entry is not the token re-issue of a refund of a checkout paid by user');
        tokenBookRefusesAtCommit(fn () => tokenBookReissueLot($user, (string) $rejected->id, 10), 'is rejected, it re-issues no tokens');
    });
});

describe('R1 attack (c): a token discount with no tokens spent, or tokens spent with no redeem', function (): void {
    it('refuses a 20 taka token discount with 0 tokens spent (WP-04 CHECK, at once)', function (): void {
        schemaRefuses(fn () => Checkout::factory()->create(['token_discount_taka' => 20, 'tokens_per_taka_snapshot' => 120,
            'tokens_spent' => 0, 'total_taka' => 480]), 'checkouts_tokens_spent_check');
    });

    it('refuses at commit a paid checkout that spent tokens with no redeem entry (SET CONSTRAINTS)', function (): void {
        $user = (string) User::factory()->create()->id;

        tokenBookRefusesAtCommit(fn () => tokenBookTokenCheckout($user), 'spent 2400 tokens but has 0 token redeem entries');
    });

    it('refuses on a committing connection a paid checkout that spent tokens with no redeem entry', function (): void {
        $error = tokenBookOnCommittingConnection(function (): void {
            tokenBookTokenCheckout((string) User::factory()->create()->id);
        });

        expect($error)->toContain('spent 2400 tokens but has 0 token redeem entries');
    });
});

describe('R1 part: a lot is earned by an entry of its own transaction, of the kind that fits its source', function (): void {
    it('refuses an entry of another kind for the source', function (string $source, EntryKind $kind): void {
        $user = (string) User::factory()->create()->id;
        $entry = TokenLotFactory::earn($user, 100, $kind, 'shop_order', (string) Str::uuid7());
        $attributes = $source === 'shop_purchase' ? [] : ['source' => $source, 'shop_order_ref' => null];

        tokenBookRefusesAtCommit(fn () => tokenBookLot($user, $entry, 100, $attributes), "a {$source} lot is earned by a token-book");
    })->with([
        'shop lot on an invite reward' => ['shop_purchase', EntryKind::InviteReward],
        'invite lot on a token earn' => ['invite', EntryKind::TokenEarn],
        'refund lot on a token earn' => ['refund_reissue', EntryKind::TokenEarn],
    ]);

    it('refuses a money-book entry', function (): void {
        $user = (string) User::factory()->create()->id;

        schemaRefuses(function () use ($user): void {
            $entry = PatientDueFactory::sampleEntryId(EntryKind::TokenEarn);
            tokenBookLot($user, $entry, 100);
            tokenBookCommitChecks();
        }, 'is earned by a token-book token_earn entry, not a money_bdt token_earn entry');
    });
});

describe('R1 part: the entry\'s source is the lot\'s cause', function (): void {
    it('earns a service purchase lot only on a paid checkout of the payer, from that checkout\'s entry', function (): void {
        $user = (string) User::factory()->create()->id;
        $paid = tokenBookPaidCheckout($user);
        $open = Checkout::factory()->create(['person_id' => tokenBookPersonOf($user), 'payer_user_id' => $user]);
        $serviceLot = fn (Checkout $checkout, string $entrySource): TokenLot => tokenBookLot($user,
            TokenLotFactory::earn($user, 100, EntryKind::TokenEarn, 'checkout', $entrySource), 100,
            ['source' => 'service_purchase', 'shop_order_ref' => null, 'source_checkout_id' => $checkout->id]);
        tokenBookCommitChecks();

        tokenBookRefusesAtCommit(fn () => $serviceLot($open, (string) $open->id), 'tokens are earned on a paid checkout of the payer; checkout');
        tokenBookRefusesAtCommit(fn () => $serviceLot($paid, (string) Str::uuid7()), 'its entry is not the token_earn entry of checkout');
        schemaRefuses(fn () => tokenBookLot((string) User::factory()->create()->id, TokenLotFactory::earn($user, 100, EntryKind::TokenEarn, 'checkout', (string) $paid->id), 100,
            ['source' => 'service_purchase', 'shop_order_ref' => null, 'source_checkout_id' => $paid->id]), 'token_lots_source_checkout_payer_foreign');
        tokenBookAcceptsAtCommit(fn () => $serviceLot($paid, (string) $paid->id));
    });

    it('earns a shop purchase lot only from the entry of that shop order', function (): void {
        $user = (string) User::factory()->create()->id;
        $entry = TokenLotFactory::earn($user, 100, EntryKind::TokenEarn, 'shop_order', TokenLotFactory::shopOrderSourceId('ORDER-1'));

        tokenBookRefusesAtCommit(fn () => tokenBookLot($user, $entry, 100, ['shop_order_ref' => 'ORDER-2']), 'its entry is not the token_earn entry of shop order ORDER-2');
        tokenBookAcceptsAtCommit(fn () => tokenBookLot($user, $entry, 100, ['shop_order_ref' => 'ORDER-1']));
    });

    it('rewards an invite only from the entry the redemption names, to its inviter or invitee', function (): void {
        $redemption = InviteRedemption::factory()->create(['qualified_at' => CarbonImmutable::now()]);
        $inviter = (string) InviteCode::query()->whereKey($redemption->invite_code_id)->value('user_id');
        $stranger = (string) User::factory()->create()->id;
        $inviteLot = fn (string $user, string $entry): TokenLot => tokenBookLot($user, $entry, 100, ['source' => 'invite', 'shop_order_ref' => null]);

        tokenBookRefusesAtCommit(fn () => $inviteLot($inviter, TokenLotFactory::earn($inviter, 100, EntryKind::InviteReward, 'invite_redemption', (string) $redemption->id)),
            'its entry is not the reward of an invite redemption that names it');
        tokenBookRefusesAtCommit(function () use ($redemption, $stranger, $inviteLot): void {
            $entry = TokenLotFactory::earn($stranger, 100, EntryKind::InviteReward, 'invite_redemption', (string) $redemption->id);
            $redemption->refresh()->update(['reward_entry_id' => $entry]);
            $inviteLot($stranger, $entry);
        }, 'an invite reward goes to the inviter or the invitee, not user');
    });

    it('lets an invite entry credit at most 2 users', function (): void {
        $redemption = InviteRedemption::factory()->create(['qualified_at' => CarbonImmutable::now()]);
        $inviter = (string) InviteCode::query()->whereKey($redemption->invite_code_id)->value('user_id');
        $invitee = (string) $redemption->invitee_user_id;
        $third = (string) User::factory()->create()->id;

        tokenBookRefusesAtCommit(function () use ($redemption, $inviter, $invitee, $third): void {
            $entry = app(LedgerPoster::class)->post(Book::RewardTokens, EntryKind::InviteReward, 'invite_redemption', (string) $redemption->id, [
                JournalLine::debit(TokenLotFactory::account('T1000-tokens-issued'), 300),
                JournalLine::credit(TokenLotFactory::account('T2000-user-tokens', $inviter), 100),
                JournalLine::credit(TokenLotFactory::account('T2000-user-tokens', $invitee), 100),
                JournalLine::credit(TokenLotFactory::account('T2000-user-tokens', $third), 100),
            ])->id;
            $redemption->refresh()->update(['reward_entry_id' => $entry]);
            foreach ([$inviter, $invitee, $third] as $user) {
                tokenBookLot($user, $entry, 100, ['source' => 'invite', 'shop_order_ref' => null]);
            }
        }, 'its invite_reward entry credits 3 users');
    });
});

describe('R1 part: the entry credits exactly the lot amount, and every T2000 credit has its lot', function (): void {
    it('refuses a lot larger or smaller than its entry\'s credit', function (int $amount): void {
        $user = (string) User::factory()->create()->id;
        // A second lot takes up the difference, so the totals hold and only the per-lot credit check can answer.
        tokenBookRefusesAtCommit(function () use ($user, $amount): void {
            $entry = TokenLotFactory::earn($user, 1000, EntryKind::TokenEarn, 'shop_order', TokenLotFactory::shopOrderSourceId('ORDER-A'));
            tokenBookLot($user, $entry, $amount, ['shop_order_ref' => 'ORDER-A']);
            $other = TokenLotFactory::earn($user, 10, EntryKind::TokenEarn, 'shop_order', TokenLotFactory::shopOrderSourceId('ORDER-Z'));
            tokenBookLot($user, $other, 10 + 1000 - $amount, ['shop_order_ref' => 'ORDER-Z']);
        }, "holds {$amount} tokens but its entry credits 1000 to the user's T2000");
    })->with([999, 1001]);

    it('refuses a T2000 credit with no lot, and a second user on a non-invite entry', function (): void {
        $user = (string) User::factory()->create()->id;
        $other = (string) User::factory()->create()->id;

        tokenBookRefusesAtCommit(fn () => TokenLotFactory::earn($user, 100, EntryKind::TokenEarn, 'shop_order', (string) Str::uuid7()),
            "credits 100 tokens to user {$user} with no token lot");
        tokenBookRefusesAtCommit(function () use ($user, $other): void {
            $entry = app(LedgerPoster::class)->post(Book::RewardTokens, EntryKind::TokenEarn, 'shop_order', TokenLotFactory::shopOrderSourceId('ORDER-B'), [
                JournalLine::debit(TokenLotFactory::account('T1000-tokens-issued'), 200),
                JournalLine::credit(TokenLotFactory::account('T2000-user-tokens', $user), 100),
                JournalLine::credit(TokenLotFactory::account('T2000-user-tokens', $other), 100),
            ])->id;
            tokenBookLot($user, $entry, 100, ['shop_order_ref' => 'ORDER-B']);
        }, 'with no token lot');
        schemaRefuses(function () use ($user, $other): void {
            $entry = app(LedgerPoster::class)->post(Book::RewardTokens, EntryKind::TokenEarn, 'shop_order', TokenLotFactory::shopOrderSourceId('ORDER-C'), [
                JournalLine::debit(TokenLotFactory::account('T1000-tokens-issued'), 200),
                JournalLine::credit(TokenLotFactory::account('T2000-user-tokens', $user), 100),
                JournalLine::credit(TokenLotFactory::account('T2000-user-tokens', $other), 100),
            ])->id;
            tokenBookLot($user, $entry, 100, ['shop_order_ref' => 'ORDER-C']);
            tokenBookLot($other, $entry, 100, ['shop_order_ref' => 'ORDER-D']);
        }, 'token_lots_earned_entry_id_unique');
    });
});

describe('R1 part: the redeem tie (exactly one redeem of tokens_spent on the payer, only on a settled checkout)', function (): void {
    it('accepts the one redeem entry of tokens_spent on the payer', function (): void {
        $lot = tokenBookUserWithLot(3000);

        tokenBookAcceptsAtCommit(function () use ($lot): void {
            tokenBookRedeemEntry(tokenBookTokenCheckout((string) $lot->user_id), 2400);
            $lot->refresh()->update(['remaining' => 600]);
        });
    });

    it('refuses a redeem of another amount, from another user, or on a checkout that is not settled', function (string $case, string $message): void {
        $lot = tokenBookUserWithLot(3000);
        $user = (string) $lot->user_id;
        $thief = tokenBookUserWithLot(3000);
        tokenBookCommitChecks();

        tokenBookRefusesAtCommit(function () use ($case, $lot, $user, $thief): void {
            match ($case) {
                'too few' => [tokenBookRedeemEntry(tokenBookTokenCheckout($user), 2399), $lot->refresh()->update(['remaining' => 601])],
                'too many' => [tokenBookRedeemEntry(tokenBookTokenCheckout($user), 2401), $lot->refresh()->update(['remaining' => 599])],
                'from another user' => [tokenBookRedeemEntry(tokenBookTokenCheckout($user), 2400, (string) $thief->user_id),
                    $thief->refresh()->update(['remaining' => 600])],
                'checkout still open' => [tokenBookRedeemEntry(tokenBookTokenCheckout($user, 'open'), 2400), $lot->refresh()->update(['remaining' => 600])],
                'checkout spent nothing' => [tokenBookRedeemEntry(tokenBookPaidCheckout($user), 100), $lot->refresh()->update(['remaining' => 2900])],
            };
        }, $message);
    })->with([
        'too few' => ['too few', 'spent 2400 tokens but its redeem entry takes 2399 from the payer\'s T2000'],
        'too many' => ['too many', 'spent 2400 tokens but its redeem entry takes 2401 from the payer\'s T2000'],
        'from another user' => ['from another user', 'spent 2400 tokens but its redeem entry takes 0 from the payer\'s T2000 (and 1 line(s) from other users)'],
        'checkout still open' => ['checkout still open', 'which is open (tokens are redeemed only when it is paid or free)'],
        'checkout spent nothing' => ['checkout spent nothing', 'spent no tokens but has a token redeem entry'],
    ]);

    it('refuses any other T2000 debit (finance corrections included: carried)', function (EntryKind $kind): void {
        $lot = tokenBookUserWithLot(1000);
        tokenBookCommitChecks();

        tokenBookRefusesAtCommit(function () use ($lot, $kind): void {
            app(LedgerPoster::class)->post(Book::RewardTokens, $kind, 'manual', (string) Str::uuid7(), [
                JournalLine::debit(TokenLotFactory::account('T2000-user-tokens', (string) $lot->user_id), 100),
                JournalLine::credit(TokenLotFactory::account('T3000-tokens-redeemed'), 100),
            ]);
            $lot->refresh()->update(['remaining' => 900]);
        }, 'a T2000 debit is only a checkout redeem or a lot expiry');
    })->with([EntryKind::TokenEarn, EntryKind::Refund, EntryKind::InviteReward, EntryKind::CheckoutSettled]);
});

describe('R1 part: an expiry takes exactly what the lot held, in the transaction that expired it', function (): void {
    it('refuses an expired lot with no expiry entry, an expiry entry of another amount, and an entry for an unexpired lot', function (): void {
        $expired = tokenBookUserWithLot(1000, ['expires_at' => CarbonImmutable::now()->subDay()]);
        $live = tokenBookUserWithLot(1000);
        tokenBookCommitChecks();

        tokenBookRefusesAtCommit(fn () => $expired->refresh()->update(['remaining' => 0, 'expired_tokens' => 1000]),
            'expired 1000 tokens but has no token_expire entry');
        tokenBookRefusesAtCommit(function () use ($expired): void {
            $expired->refresh()->update(['remaining' => 0, 'expired_tokens' => 1000]);
            tokenBookExpireEntry($expired, 999);
        }, 'expired 1000 tokens but its token_expire entry takes 999 from the owner\'s T2000');
        tokenBookRefusesAtCommit(function () use ($live): void {
            tokenBookExpireEntry($live, 1000);
            $live->refresh()->update(['remaining' => 0]);
        }, 'which was not expired');
        tokenBookAcceptsAtCommit(function () use ($expired): void {
            $expired->refresh()->update(['remaining' => 0, 'expired_tokens' => 1000]);
            tokenBookExpireEntry($expired, 1000);
        });
    });
});

describe('decision 6: the lots of a user hold the user\'s T2000 balance at commit', function (): void {
    it('refuses a lot cut with no T2000 debit, and a T2000 debit with no lot cut', function (): void {
        $lot = tokenBookUserWithLot(3000);
        tokenBookCommitChecks();

        tokenBookRefusesAtCommit(fn () => $lot->refresh()->update(['remaining' => 2000]), 'the lots hold 2000 tokens but the T2000 account holds 3000');
        tokenBookRefusesAtCommit(fn () => tokenBookRedeemEntry(tokenBookTokenCheckout((string) $lot->user_id), 2400),
            'the lots hold 3000 tokens but the T2000 account holds 600');
    });
});

/*
 * Security review of 13 Dec 2026: two token-minting holes in the re-issue rule (plan-WP-05 departure 51).
 * (1) The cap was per refund, so several refunds of one checkout could together give back more tokens than it spent.
 * (2) A re-issue was refused only for a rejected or failed refund, so tokens came back while the refund could still fail.
 */

/** A paid checkout of the user that spent 2,400 tokens (20 taka at 120) from a lot; returns it and its payment id. */
function tokenBookRedeemedCheckout(string $user): array
{
    $lot = tokenBookUserWithLot(2400, ['user_id' => $user]);
    $checkout = tokenBookTokenCheckout($user);
    tokenBookRedeemEntry($checkout, 2400);
    $lot->update(['remaining' => 0]);
    tokenBookCommitChecks();

    return [$checkout, (string) Payment::query()->where('checkout_id', $checkout->id)->value('id')];
}

/**
 * A succeeded refund written with the triggers off: two of them release more token discount than the checkout had,
 * a state the release cap refuses, so the re-issue cap per checkout is proven on its own (defence in depth).
 */
function tokenBookPlantedRefund(Checkout $checkout, string $payment, int $tokenReleased): Refund
{
    DB::statement('SET session_replication_role = replica');
    try {
        return Refund::factory()->walkedTo('succeeded')->create(['checkout_id' => $checkout->id, 'payment_id' => $payment,
            'token_released_taka' => $tokenReleased, 'completed_at' => CarbonImmutable::now()]);
    } finally {
        DB::statement('SET session_replication_role = DEFAULT');
    }
}

describe('security review 13 Dec: a re-issue is capped per checkout and needs a succeeded refund', function (): void {
    it('caps the token release of the live refunds of a checkout at its token discount', function (): void {
        $user = (string) User::factory()->create()->id;
        [$checkout, $payment] = tokenBookRedeemedCheckout($user);
        $refund = fn (int $taka): Refund => Refund::factory()->create(['checkout_id' => $checkout->id, 'payment_id' => $payment,
            'token_released_taka' => $taka]);

        schemaAccepts(fn () => $refund(10));
        $second = $refund(10);
        schemaRefuses(fn () => $refund(1), 'would release 21 taka of token discount, more than the 20 taka');
        $second->refresh()->update(['status' => 'rejected']);
        schemaAccepts(fn () => $refund(10));
    });

    it('caps the re-issue lots of all refunds of a checkout at the tokens it spent', function (): void {
        $user = (string) User::factory()->create()->id;
        [$checkout, $payment] = tokenBookRedeemedCheckout($user);
        $first = tokenBookPlantedRefund($checkout, $payment, 20);
        $second = tokenBookPlantedRefund($checkout, $payment, 20);

        tokenBookAcceptsAtCommit(fn () => tokenBookReissueLot($user, (string) $first->id, 2400));
        tokenBookRefusesAtCommit(fn () => tokenBookReissueLot($user, (string) $second->id, 1),
            'would re-issue 2401 tokens, more than the 2400 tokens it spent');
    });

    it('re-issues nothing on a refund that has not succeeded yet', function (string $status): void {
        $user = (string) User::factory()->create()->id;
        [$checkout, $payment] = tokenBookRedeemedCheckout($user);
        $refund = Refund::factory()->walkedTo($status)->create(['checkout_id' => $checkout->id, 'payment_id' => $payment,
            'token_released_taka' => 20]);

        tokenBookRefusesAtCommit(fn () => tokenBookReissueLot($user, (string) $refund->id, 2400),
            "is {$status}, it re-issues no tokens (only a succeeded refund does)");
    })->with(['requested', 'approved', 'initiated']);

    it('re-issues on a succeeded refund', function (): void {
        $user = (string) User::factory()->create()->id;
        [$checkout, $payment] = tokenBookRedeemedCheckout($user);
        $refund = Refund::factory()->walkedTo('succeeded')->create(['checkout_id' => $checkout->id, 'payment_id' => $payment,
            'token_released_taka' => 20, 'completed_at' => CarbonImmutable::now()]);

        tokenBookAcceptsAtCommit(fn () => tokenBookReissueLot($user, (string) $refund->id, 2400));
    });

    it('never lets a refund with re-issued tokens move to rejected or failed', function (string $from, string $to): void {
        $user = (string) User::factory()->create()->id;
        [$checkout, $payment] = tokenBookRedeemedCheckout($user);
        $refund = Refund::factory()->walkedTo($from)->create(['checkout_id' => $checkout->id, 'payment_id' => $payment,
            'token_released_taka' => 20]);
        DB::statement('SET CONSTRAINTS ALL DEFERRED');
        tokenBookReissueLot($user, (string) $refund->id, 2400);

        schemaRefuses(fn () => $refund->refresh()->update(['status' => $to]), 'has re-issued tokens: it cannot become');
    })->with([['approved', 'rejected'], ['initiated', 'failed']]);
});
