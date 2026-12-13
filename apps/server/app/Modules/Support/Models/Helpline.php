<?php

declare(strict_types=1);

namespace App\Modules\Support\Models;

use App\Core\Database\ModuleRecord;
use Database\Factories\Support\HelplineFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A helpline number (spec/02 helplines, FR-NTF-07): rule data, an entry of a rule set of kind `helplines`. The
 * database refuses any write once the rule set leaves draft (plan-WP-04 decision 6). rule_set_id points at Core
 * rule_sets, area_id at areas (WP-05): uuid attributes.
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 */
#[UseFactory(HelplineFactory::class)]
final class Helpline extends Model
{
    /** @use HasFactory<HelplineFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'helplines';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'sort' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
