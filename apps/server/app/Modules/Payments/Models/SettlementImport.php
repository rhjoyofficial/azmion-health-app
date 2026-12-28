<?php

declare(strict_types=1);

namespace App\Modules\Payments\Models;

use App\Core\Database\ModuleRecord;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Factories\Payments\SettlementImportFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One gateway settlement file imported for reconciliation (spec/02 settlement_imports, FR-PAY-06). file_id points
 * at the Core files table: a uuid attribute.
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * @property string $id
 * @property string $gateway
 * @property CarbonImmutable $period_start
 * @property CarbonImmutable $period_end
 * @property string $file_id
 * @property string $imported_by
 * @property int $row_count
 * @property int $matched_count
 * @property int $mismatch_count
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[UseFactory(SettlementImportFactory::class)]
final class SettlementImport extends Model
{
    /** @use HasFactory<SettlementImportFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'settlement_imports';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'period_start' => 'immutable_date',
            'period_end' => 'immutable_date',
            'row_count' => 'integer',
            'matched_count' => 'integer',
            'mismatch_count' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function importedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'imported_by');
    }

    /** @return HasMany<SettlementRow, $this> */
    public function rows(): HasMany
    {
        return $this->hasMany(SettlementRow::class, 'import_id');
    }
}
