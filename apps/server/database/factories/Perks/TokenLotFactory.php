<?php

declare(strict_types=1);

namespace Database\Factories\Perks;

use App\Core\Ledger\Book;
use App\Core\Ledger\EntryKind;
use App\Core\Ledger\JournalLine;
use App\Core\Ledger\LedgerAccounts;
use App\Core\Ledger\LedgerPoster;
use App\Core\Ledger\UnknownAccount;
use App\Models\User;
use App\Modules\Perks\Models\TokenLot;
use Carbon\CarbonImmutable;
use Database\Seeders\Core\ChartOfAccountsSeeder;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Default: a full lot of 1,000 tokens of a fresh login, earned on a shop purchase, expiring in a year, with its own
 * token_earn entry posted in the same transaction (T1000 Dr / T2000 Cr, source ('shop_order', md5(ref)::uuid)), so
 * the token book holds at commit (plan-WP-05 decision 6, R1).
 *
 * @extends Factory<TokenLot>
 */
final class TokenLotFactory extends Factory
{
    protected $model = TokenLot::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'source' => 'shop_purchase',
            'shop_order_ref' => fn (): string => 'SAMPLE-ORDER-'.Str::uuid7(),
            'amount' => 1000,
            'remaining' => fn (array $attributes): int => (int) $attributes['amount'],
            'expires_at' => CarbonImmutable::now()->addYear(),
            'earned_entry_id' => fn (array $attributes): string => self::earn(
                (string) $attributes['user_id'], (int) $attributes['amount'], EntryKind::TokenEarn,
                'shop_order', self::shopOrderSourceId((string) $attributes['shop_order_ref']),
            ),
        ];
    }

    /**
     * The source id of a shop purchase earn entry: md5(shop_order_ref)::uuid. Asked of the database, so it is the very
     * value the lot cause check computes (a key derivation, not a password or blind index hash).
     */
    public static function shopOrderSourceId(string $shopOrderRef): string
    {
        return (string) DB::scalar('SELECT md5(?)::uuid', [$shopOrderRef]);
    }

    /** Posts a token-book entry crediting $amount tokens to the user's T2000 (T1000 issued on the other side). */
    public static function earn(string $userId, int $amount, EntryKind $kind, string $sourceType, string $sourceId): string
    {
        return app(LedgerPoster::class)->post(Book::RewardTokens, $kind, $sourceType, $sourceId, [
            JournalLine::debit(self::account('T1000-tokens-issued'), $amount),
            JournalLine::credit(self::account('T2000-user-tokens', $userId), $amount),
        ])->id;
    }

    /** A token-book account id; seeds the chart first when it is not there yet (test databases start empty). */
    public static function account(string $code, ?string $userId = null): string
    {
        $accounts = app(LedgerAccounts::class);
        $find = fn (): string => $userId === null ? $accounts->shared($code) : $accounts->forOwner($code, 'user', $userId);

        try {
            return $find();
        } catch (UnknownAccount) {
            (new ChartOfAccountsSeeder)->run();

            return $find();
        }
    }
}
