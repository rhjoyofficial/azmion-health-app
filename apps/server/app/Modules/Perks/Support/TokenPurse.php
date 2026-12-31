<?php

declare(strict_types=1);

namespace App\Modules\Perks\Support;

use App\Core\Ledger\Book;
use App\Core\Ledger\EntryKind;
use App\Core\Ledger\JournalLine;
use App\Core\Ledger\LedgerAccounts;
use App\Core\Ledger\LedgerPoster;
use App\Core\Ledger\SharedBalances;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Modules\Perks\Models\PerkCredit;
use App\Modules\Perks\Models\PerkReturn;
use App\Modules\Perks\Models\TokenHold;
use App\Modules\Perks\Models\TokenLot;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use LogicException;
use stdClass;

/**
 * The tokens of a login: lots with a last day, and what is put aside of them for a payment. The first to end is taken first. Nothing stands
 * in the token book until a payment is there (plan-WP-14 decision 2). The caller holds the basket and then the lots (rows 9 and 9c).
 */
final readonly class TokenPurse
{
    private const string ISSUED = 'T1000-tokens-issued';

    public const string OWNED = 'T2000-user-tokens';

    private const string REDEEMED = 'T3000-tokens-redeemed';

    private const string ENDED = 'T3100-tokens-expired';

    /** The day on which a lot ends is one of the patient. */
    private const string ZONE = 'Asia/Dhaka';

    public function __construct(private LedgerPoster $ledger, private LedgerAccounts $accounts, private Clock $clock, private SettingsService $settings) {}

    /** Tokens that may be used now. What $basketId has put aside itself counts as free. */
    public function free(string $userId, ?string $basketId = null): int
    {
        return array_sum(array_column($this->parts($userId, $basketId), 'tokens'));
    }

    /**
     * The same by the day on which they end, the first to end first.
     *
     * @return list<array{until: CarbonImmutable, tokens: int}> `until` is the last moment of that day's tokens
     */
    public function parts(string $userId, ?string $basketId = null): array
    {
        $parts = [];
        foreach ($this->openLots($userId, $basketId) as $lot) {
            // A lot that ends at midnight is good until the day before.
            $until = CarbonImmutable::parse($lot->expires_at)->utc()->subMicrosecond();
            $day = DhakaTime::date($until);
            if ((int) $lot->free > 0) {
                $parts[$day] = ['until' => $until, 'tokens' => ($parts[$day]['tokens'] ?? 0) + (int) $lot->free];
            }
        }

        return array_values($parts);
    }

    public function putAside(string $basketId, string $userId, int $tokens): void
    {
        foreach ($this->freeLots($userId, $basketId) as $lotId => $free) {
            $part = min($tokens, $free);
            if ($part > 0) {
                TokenHold::query()->create(['checkout_id' => $basketId, 'lot_id' => $lotId, 'tokens' => $part]);
                $tokens -= $part;
            }
        }
        if ($tokens > 0) {
            throw new LogicException("{$tokens} tokens of {$userId} are missing for basket {$basketId}");
        }
    }

    public function heldFor(string $basketId): int
    {
        return (int) TokenHold::query()->where('checkout_id', $basketId)->whereNull('closed_at')->sum('tokens');
    }

    /**
     * All tokens there ever were, from the token book: given, spent, ended, and what is still open.
     *
     * @return array{given: int, spent: int, ended: int, open: int}
     */
    public function book(): array
    {
        $balances = new SharedBalances($this->accounts);
        [$given, $spent, $ended] = array_map($balances->of(...), [self::ISSUED, self::REDEEMED, self::ENDED]);

        return ['given' => $given, 'spent' => $spent, 'ended' => $ended, 'open' => $given - $spent - $ended];
    }

    public function letGo(string $basketId): void
    {
        foreach ($this->liveHolds($basketId) as $hold) {
            $hold->forceFill(['closed_as' => 'let_go'])->save();
        }
    }

    /** What was put aside is gone from the lots, in one entry with the basket as its source. */
    public function spend(string $basketId, string $userId): void
    {
        $tokens = 0;
        foreach ($this->liveHolds($basketId) as $hold) {
            $hold->forceFill(['closed_as' => 'spent'])->save();
            $lot = TokenLot::query()->findOrFail($hold->lot_id);
            $lot->forceFill(['remaining' => $lot->remaining - $hold->tokens])->save();
            $tokens += $hold->tokens;
        }
        if ($tokens > 0) {
            $this->ledger->post(Book::RewardTokens, EntryKind::CheckoutSettled, 'checkout', $basketId, [
                JournalLine::debit($this->accounts->forOwner(self::OWNED, 'user', $userId), $tokens),
                JournalLine::credit($this->accounts->shared(self::REDEEMED), $tokens),
            ]);
        }
    }

    /** Tokens come back as a new lot. */
    public function giveBack(PerkReturn $return, string $userId, CarbonImmutable $until): void
    {
        $this->issue(EntryKind::Refund, 'perk_return', $return->id, [$userId => $return->tokens], ['source' => 'refund_reissue', 'expires_at' => $until]);
    }

    /** What the counted basket of a finished consult earns. */
    public function earn(PerkCredit $credit): void
    {
        if ($credit->tokens > 0) {
            $this->issue(EntryKind::TokenEarn, 'checkout', $credit->checkout_id, [$credit->user_id => $credit->tokens],
                ['source' => 'service_purchase', 'source_checkout_id' => $credit->checkout_id, 'earn_rule_id' => $credit->earn_rule_id, 'expires_at' => $this->newDay()]);
        }
    }

    /**
     * An invited friend counts: one entry for both people.
     *
     * @param  array<string, int>  $tokens  by login
     * @return string the entry
     */
    public function reward(string $redemptionId, array $tokens): string
    {
        return $this->issue(EntryKind::InviteReward, 'invite_redemption', $redemptionId, array_filter($tokens), ['source' => 'invite', 'expires_at' => $this->newDay()]);
    }

    /**
     * The lots of a login whose last day is over end, each with an entry of its own. What is put aside for a payment is not touched: it is
     * spent, or it ends on the day after the payment came to nothing.
     *
     * @return int how many ended
     */
    public function end(string $userId): int
    {
        $due = TokenLot::query()->where('user_id', $userId)->where('remaining', '>', 0)->where('expires_at', '<=', $this->clock->now())->orderBy('id')->pluck('id');
        $ended = 0;
        foreach ($due as $id) {
            // Written, not only locked: somebody who puts these tokens aside at this moment writes the same row (R3).
            DB::update('UPDATE token_lots SET updated_at = updated_at WHERE id = ?', [$id]);
            $lot = TokenLot::query()->whereKey($id)->firstOrFail();
            $left = $lot->remaining;
            if ($left === 0 || TokenHold::query()->where('lot_id', $id)->whereNull('closed_at')->exists()) {
                continue;
            }
            $lot->forceFill(['remaining' => 0, 'expired_tokens' => $left])->save();
            $this->ledger->post(Book::RewardTokens, EntryKind::TokenExpire, 'token_lot', $id, [
                JournalLine::debit($this->accounts->forOwner(self::OWNED, 'user', $userId), $left),
                JournalLine::credit($this->accounts->shared(self::ENDED), $left),
            ]);
            $ended++;
        }

        return $ended;
    }

    /**
     * The last day of tokens that come back: the earliest of the lots they were taken from. $leastDays more when it was not the patient who
     * ended it; else nobody keeps tokens alive by paying and cancelling, and what is over already ends with this day.
     */
    public function lastDay(string $basketId, ?int $leastDays): CarbonImmutable
    {
        $earliest = TokenLot::query()->whereIn('id', TokenHold::query()->select('lot_id')->where('checkout_id', $basketId)->where('closed_as', 'spent'))->orderBy('expires_at')->firstOrFail()->expires_at;
        $now = $this->clock->now();
        if ($leastDays !== null) {
            return $earliest->max($now->addDays($leastDays));
        }

        return $earliest > $now ? $earliest : $now->setTimezone(self::ZONE)->startOfDay()->addDay()->utc();
    }

    /**
     * New tokens: one entry, and one lot for each login.
     *
     * @param  array<string, int>  $tokens  by login
     * @param  array<string, mixed>  $lot
     */
    private function issue(EntryKind $kind, string $sourceType, string $sourceId, array $tokens, array $lot): string
    {
        ksort($tokens);
        $lines = [JournalLine::debit($this->accounts->shared(self::ISSUED), array_sum($tokens))];
        foreach ($tokens as $userId => $count) {
            $lines[] = JournalLine::credit($this->accounts->forOwner(self::OWNED, 'user', $userId), $count);
        }
        $entry = $this->ledger->post(Book::RewardTokens, $kind, $sourceType, $sourceId, $lines);
        foreach ($tokens as $userId => $count) {
            TokenLot::query()->create(['user_id' => $userId, 'earned_entry_id' => $entry->id, 'amount' => $count, 'remaining' => $count, ...$lot]);
        }

        return $entry->id;
    }

    private function newDay(): CarbonImmutable
    {
        return $this->clock->now()->addDays($this->settings->int('tokens.expiry_days'));
    }

    /** @return Collection<string, int> lot id => tokens nobody has put aside, the first to end first */
    private function freeLots(string $userId, ?string $basketId): Collection
    {
        return $this->openLots($userId, $basketId)->mapWithKeys(static fn (object $lot): array => [(string) $lot->id => (int) $lot->free]);
    }

    /** @return Collection<int, stdClass> id, free, expires_at */
    private function openLots(string $userId, ?string $basketId): Collection
    {
        return DB::table('token_lots as l')->where('l.user_id', $userId)->where('l.remaining', '>', 0)->where('l.expires_at', '>', $this->clock->now())
            ->orderBy('l.expires_at')->orderBy('l.id')->selectRaw('l.id, l.expires_at, l.remaining - coalesce((SELECT sum(h.tokens) FROM token_holds h
                WHERE h.lot_id = l.id AND h.closed_at IS NULL AND h.checkout_id IS DISTINCT FROM ?::uuid), 0) AS free', [$basketId])
            ->get();
    }

    /** @return Collection<int, TokenHold> */
    private function liveHolds(string $basketId): Collection
    {
        return TokenHold::query()->where('checkout_id', $basketId)->whereNull('closed_at')->orderBy('lot_id')->get()->toBase();
    }
}
