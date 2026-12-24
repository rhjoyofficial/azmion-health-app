<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Models;

use App\Core\Database\Casts\PgArray;
use App\Core\Database\ModuleRecord;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Factories\Accounts\ConsentDocumentFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A consent text as data (spec/02 consent_documents, FR-ACC-06). Once published, the database freezes its words and
 * identity; it may only be retired, never edited or deleted.
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * @property CarbonImmutable|null $published_at
 */
#[UseFactory(ConsentDocumentFactory::class)]
final class ConsentDocument extends Model
{
    /** @use HasFactory<ConsentDocumentFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'consent_documents';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'purposes' => PgArray::class,
            'version' => 'integer',
            'signup_tick' => 'integer',
            'is_required' => 'boolean',
            'published_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function publisher(): BelongsTo
    {
        return $this->belongsTo(User::class, 'published_by');
    }

    /** @return HasMany<ConsentRecord, $this> */
    public function records(): HasMany
    {
        return $this->hasMany(ConsentRecord::class, 'consent_document_id');
    }
}
