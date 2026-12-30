<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

use App\Core\Time\Clock;
use App\Modules\Payments\Models\PatientDue;
use App\Modules\Payments\Models\WalletPayout;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * What of a wallet can leave, and by which way (plan-WP-13 decision 29): the open dues of this login first, then back to the cards and bKash
 * numbers it came from, and only the rest to an account.
 */
final class WalletOut
{
    /** The states in which a payout has not ended. */
    public const array RUNNING = ['requested', 'approved', 'initiated'];

    /** So many payments are looked at, newest first. What lies behind them goes to an account. */
    private const int CARDS = 50;

    public function __construct(private readonly WalletBalance $wallet, private readonly Clock $clock) {}

    /** @return Collection<int, PatientDue> what this login owes, oldest first */
    public function dues(string $userId): Collection
    {
        return PatientDue::query()->where('payer_user_id', $userId)->where('status', 'open')->orderBy('id')->get();
    }

    /** What is left to leave when the dues are paid. */
    public function mostTaka(string $userId): int
    {
        return max(0, $this->wallet->free($userId) - (int) $this->dues($userId)->sum('owed_taka'));
    }

    /** One round at a time: the next one begins when every part of the last one has ended. */
    public function isRunning(string $userId): bool
    {
        return WalletPayout::query()->where('user_id', $userId)->whereIn('status', self::RUNNING)->exists();
    }

    /**
     * What can go back to a card or bKash number: for each payment what it gave to the wallet, less what went back already. A payment
     * whose bank refused once is left out, its money goes to an account.
     *
     * @return array<string, int> payment id => taka, newest payment first
     */
    public function toCards(string $userId): array
    {
        $rows = DB::select(<<<'SQL'
            SELECT p.id, g.taka - coalesce(w.taka, 0) AS taka
            FROM checkouts c
            JOIN payments p ON p.checkout_id = c.id AND p.gateway_bank_tran_id IS NOT NULL
            JOIN LATERAL (SELECT sum(r.from_payment_taka - r.cash_taka) AS taka FROM refunds r WHERE r.payment_id = p.id AND r.status = 'succeeded') g ON g.taka > 0
            LEFT JOIN LATERAL (SELECT sum(o.amount_taka) FILTER (WHERE o.status <> 'failed') AS taka, bool_or(o.status = 'failed') AS refused
                FROM wallet_payouts o WHERE o.payment_id = p.id) w ON true
            WHERE c.payer_user_id = ? AND NOT coalesce(w.refused, false) AND g.taka > coalesce(w.taka, 0)
            ORDER BY p.id DESC LIMIT ?
            SQL, [$userId, self::CARDS]);

        return array_map(intval(...), array_column($rows, 'taka', 'id'));
    }

    /**
     * @param  array<string, int>  $cards  toCards()
     * @return array{cards: array<string, int>, account: int} how this sum is split
     */
    public static function split(int $taka, array $cards): array
    {
        $parts = [];
        foreach ($cards as $paymentId => $room) {
            $part = min($taka, $room);
            if ($part === 0) {
                break;
            }
            $parts[$paymentId] = $part;
            $taka -= $part;
        }

        return ['cards' => $parts, 'account' => $taka];
    }

    /** @return list<string> agreed, on the way to a card, and nobody has sent it yet */
    public function toSend(int $limit, ?string $after = null): array
    {
        return self::page(WalletPayout::query()->whereNotNull('payment_id')->where('status', 'approved'), $limit, $after);
    }

    /** @return list<string> sent, and the bank has to be asked about it now; also one that two people have ended, for some days */
    public function toAsk(int $limit, ?string $after = null): array
    {
        return self::page(WalletPayout::query()->whereIn('status', ['initiated', 'failed'])->where('next_check_at', '<=', $this->clock->now()), $limit, $after);
    }

    /**
     * @param  Builder<WalletPayout>  $query
     * @return list<string>
     */
    private static function page(Builder $query, int $limit, ?string $after): array
    {
        return array_values($query->when($after !== null, static fn (Builder $rest) => $rest->where('id', '>', $after))->orderBy('id')->limit($limit)->pluck('id')->all());
    }
}
