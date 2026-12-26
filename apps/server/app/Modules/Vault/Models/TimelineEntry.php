<?php

declare(strict_types=1);

namespace App\Modules\Vault\Models;

use App\Core\Database\ModuleRecord;
use Carbon\CarbonImmutable;
use Database\Factories\Vault\TimelineEntryFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * One row of a person's health timeline (spec/02 timeline_entries, FR-VLT-03), written by domain event listeners so
 * the timeline pages fast. (ref_type, ref_id) names the source record of any module: polymorphic, no relation.
 * Plain model: no business rule here; the module's Actions own the rules.
 *
 * @property CarbonImmutable $occurred_at
 */
#[UseFactory(TimelineEntryFactory::class)]
final class TimelineEntry extends Model
{
    /** @use HasFactory<TimelineEntryFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'timeline_entries';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'occurred_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
