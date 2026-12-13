<?php

declare(strict_types=1);

namespace App\Core\Ledger\Models;

use App\Core\Ledger\Book;
use App\Core\Ledger\EntryKind;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A posted journal entry (spec/02 journal_entries). APPEND-ONLY: written only by LedgerPoster, never
 * updated or deleted (the database refuses). Read it; to fix a mistake post a correction.
 *
 * @property string $id
 * @property Book $book
 * @property int $seq
 * @property EntryKind $kind
 * @property string|null $business_ref
 * @property string $source_type
 * @property string $source_id
 * @property CarbonImmutable $occurred_at
 * @property string|null $memo
 * @property string|null $reverses_entry_id
 * @property string|null $created_by
 * @property CarbonImmutable $created_at
 */
final class JournalEntry extends Model
{
    use HasUuids;

    public const UPDATED_AT = null;

    protected $table = 'journal_entries';

    /** @return HasMany<JournalLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(JournalLine::class, 'entry_id');
    }

    protected function casts(): array
    {
        return [
            'book' => Book::class,
            'kind' => EntryKind::class,
            'seq' => 'integer',
            'occurred_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }
}
