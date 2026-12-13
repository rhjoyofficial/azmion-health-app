<?php

declare(strict_types=1);

namespace App\Modules\Support\Models;

use App\Core\Database\Casts\PgArray;
use App\Core\Database\ModuleRecord;
use Database\Factories\Support\DangerSignFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A danger sign asked before booking and listened for by the AI (spec/02 danger_signs, FR-BKG-11, BR-10,
 * FR-AIP-05): rule data, an entry of a rule set of kind `danger_signs`, one code per rule set. The database refuses
 * any write once the rule set leaves draft (plan-WP-04 decision 6). rule_set_id points at Core rule_sets.
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 */
#[UseFactory(DangerSignFactory::class)]
final class DangerSign extends Model
{
    /** @use HasFactory<DangerSignFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'danger_signs';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'ai_trigger_phrases_bn' => PgArray::class,
            'ai_trigger_phrases_en' => PgArray::class,
            'sort' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
