<?php

declare(strict_types=1);

namespace App\Modules\Calls\Models;

use App\Core\Database\ModuleRecord;
use Carbon\CarbonImmutable;
use Database\Factories\Calls\ConsultChecklistItemFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One item of the closing checklist of a consult (spec/02 consult_checklist_items, FR-CALL-11): done, or not
 * applicable, never both.
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * @property string $id
 * @property string $consult_id
 * @property string $item_key
 * @property CarbonImmutable|null $done_at
 * @property bool $not_applicable
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[UseFactory(ConsultChecklistItemFactory::class)]
final class ConsultChecklistItem extends Model
{
    /** @use HasFactory<ConsultChecklistItemFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'consult_checklist_items';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'done_at' => 'immutable_datetime',
            'not_applicable' => 'boolean',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Consult, $this> */
    public function consult(): BelongsTo
    {
        return $this->belongsTo(Consult::class, 'consult_id');
    }
}
