<?php

declare(strict_types=1);

namespace App\Modules\Perks\Support;

use App\Core\Ledger\Book;
use App\Core\Ledger\EntryKind;
use App\Core\Ledger\JournalLine;
use App\Core\Ledger\LedgerAccounts;
use App\Core\Ledger\LedgerPoster;
use App\Core\Time\Clock;
use App\Modules\Perks\Models\PerkReturn;
use App\Modules\Perks\Models\TokenHold;
use App\Modules\Perks\Models\TokenLot;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * The tokens of a login: lots with a last day, and what is put aside of them for a payment. The first to end is taken first. Nothing stands
 * in the token book until a payment is there (plan-WP-14 decision 2). The caller holds the basket and then the lots (rows 9 and 9c).
 */
final readonly class TokenPurse
{
    private const string ISSUED = 'T1000-tokens-issued';

    private const string OWNED = 'T2000-user-tokens';

    private const string REDEEMED = 'T3000-tokens-redeemed';

    /** The day on which a lot ends is one of the patient. */
    private const string ZONE = 'Asia/Dhaka';

    public function __construct(private LedgerPoster $ledger, private LedgerAccounts $accounts, private Clock $clock) {}

    /** Tokens that may be used now. What $basketId has put aside itself counts as free. */
    public function free(string $userId, ?string $basketId = null): int
    {
        return $this->freeLots($userId, $basketId)->sum();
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
        $entry = $this->ledger->post(Book::RewardTokens, EntryKind::Refund, 'perk_return', $return->id, [
            JournalLine::debit($this->accounts->shared(self::ISSUED), $return->tokens),
            JournalLine::credit($this->accounts->forOwner(self::OWNED, 'user', $userId), $return->tokens),
        ]);
        TokenLot::query()->create(['user_id' => $userId, 'earned_entry_id' => $entry->id, 'source' => 'refund_reissue',
            'amount' => $return->tokens, 'remaining' => $return->tokens, 'expires_at' => $until]);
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

    /** @return Collection<string, int> lot id => tokens nobody has put aside, the first to end first */
    private function freeLots(string $userId, ?string $basketId): Collection
    {
        return DB::table('token_lots as l')->where('l.user_id', $userId)->where('l.remaining', '>', 0)->where('l.expires_at', '>', $this->clock->now())
            ->orderBy('l.expires_at')->orderBy('l.id')->selectRaw('l.id, l.remaining - coalesce((SELECT sum(h.tokens) FROM token_holds h
                WHERE h.lot_id = l.id AND h.closed_at IS NULL AND h.checkout_id IS DISTINCT FROM ?::uuid), 0) AS free', [$basketId])
            ->get()->mapWithKeys(static fn (object $lot): array => [(string) $lot->id => (int) $lot->free]);
    }

    /** @return Collection<int, TokenHold> */
    private function liveHolds(string $basketId): Collection
    {
        return TokenHold::query()->where('checkout_id', $basketId)->whereNull('closed_at')->orderBy('lot_id')->get()->toBase();
    }
}
