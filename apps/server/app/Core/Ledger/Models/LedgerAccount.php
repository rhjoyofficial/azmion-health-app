<?php

declare(strict_types=1);

namespace App\Core\Ledger\Models;

use App\Core\Ledger\AccountType;
use App\Core\Ledger\Book;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * A ledger account (spec/02 ledger_accounts). Created by ChartOfAccountsSeeder (shared accounts) or
 * LedgerAccounts::forOwner (one per wallet, doctor or partner). Only name and is_active may change.
 *
 * @property string $id
 * @property Book $book
 * @property string $code
 * @property string $name
 * @property AccountType $type
 * @property string|null $owner_type
 * @property string|null $owner_id
 * @property bool $is_active
 */
final class LedgerAccount extends Model
{
    use HasUuids;

    protected $table = 'ledger_accounts';

    protected $guarded = ['id'];

    /** @return HasMany<JournalLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(JournalLine::class, 'account_id');
    }

    /** @return HasOne<LedgerBalance, $this> */
    public function balance(): HasOne
    {
        return $this->hasOne(LedgerBalance::class, 'account_id');
    }

    protected function casts(): array
    {
        return [
            'book' => Book::class,
            'type' => AccountType::class,
            'is_active' => 'boolean',
        ];
    }
}
