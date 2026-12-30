<?php

declare(strict_types=1);

namespace App\Core\Ledger;

use App\Core\Ledger\Models\LedgerAccount;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Finds account ids for LedgerPoster: a shared account by code, or an owner's sub-ledger account
 * (wallet, doctor earnings, partner payable), opened on first use.
 */
final class LedgerAccounts
{
    public function shared(string $code): string
    {
        if (! ChartOfAccounts::has($code) || ChartOfAccounts::ownerType($code) !== null) {
            throw new InvalidArgumentException("{$code} is not a shared account of the chart.");
        }

        $id = LedgerAccount::query()
            ->where('book', ChartOfAccounts::book($code)->value)
            ->where('code', $code)
            ->whereNull('owner_type')
            ->value('id');

        if (! is_string($id)) {
            throw UnknownAccount::code(ChartOfAccounts::book($code), $code);
        }

        return $id;
    }

    /**
     * One after the other for work that ends in a shared account. A real write of the account, never of its balance: entries of others go on, and at
     * REPEATABLE READ whoever waited here starts again with a fresh view.
     */
    public function hold(string $code): void
    {
        DB::update('UPDATE ledger_accounts SET is_active = is_active WHERE id = ?::uuid', [$this->shared($code)]);
    }

    /**
     * What a page says about accounts it only knows by id.
     *
     * @param  list<string>  $ids
     * @return array<string, array{code: string, owner_type: string|null, owner_id: string|null}> by id
     */
    public function facts(array $ids): array
    {
        $facts = [];
        foreach ($ids === [] ? [] : LedgerAccount::query()->whereKey($ids)->get(['id', 'code', 'owner_type', 'owner_id']) as $one) {
            $facts[$one->id] = ['code' => $one->code, 'owner_type' => $one->owner_type, 'owner_id' => $one->owner_id];
        }

        return $facts;
    }

    /** @param 'user'|'doctor'|'partner' $ownerType */
    public function forOwner(string $code, string $ownerType, string $ownerId): string
    {
        if (! ChartOfAccounts::has($code) || ChartOfAccounts::ownerType($code) !== $ownerType) {
            throw new InvalidArgumentException("{$code} is not a {$ownerType} sub-ledger of the chart.");
        }
        if (! Str::isUuid($ownerId)) {
            throw new InvalidArgumentException('The owner id must be a uuid.');
        }

        $book = ChartOfAccounts::book($code)->value;
        $ownerId = strtolower($ownerId);

        // Two requests may open the same account at once: the unique key lets only one row in.
        DB::table('ledger_accounts')->insertOrIgnore([
            'id' => (string) Str::uuid7(),
            'book' => $book,
            'code' => $code,
            'name' => ChartOfAccounts::name($code),
            'type' => ChartOfAccounts::type($code)->value,
            'owner_type' => $ownerType,
            'owner_id' => $ownerId,
            'is_active' => true,
        ]);

        $id = LedgerAccount::query()
            ->where('book', $book)
            ->where('code', $code)
            ->where('owner_type', $ownerType)
            ->where('owner_id', $ownerId)
            ->value('id');

        if (! is_string($id)) {
            throw UnknownAccount::code(ChartOfAccounts::book($code), $code);
        }

        return $id;
    }
}
