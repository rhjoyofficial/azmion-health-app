<?php

declare(strict_types=1);

namespace App\Modules\Support\Models;

use App\Core\Database\ModuleRecord;
use Database\Factories\Support\HospitalFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A hospital on the emergency screen (spec/02 hospitals, FR-NTF-08, A15): rule data, an entry of a rule set of kind
 * `hospitals`. The database refuses any write once the rule set leaves draft (plan-WP-04 decision 6). rule_set_id
 * points at Core rule_sets, upazila_id at areas and partner_id at partners (WP-05): uuid attributes. lat and lng
 * come back as decimal strings (numeric(9,6), decision 11).
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 */
#[UseFactory(HospitalFactory::class)]
final class Hospital extends Model
{
    /** @use HasFactory<HospitalFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'hospitals';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'has_emergency' => 'boolean',
            'lat' => 'decimal:6',
            'lng' => 'decimal:6',
            'sort' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
