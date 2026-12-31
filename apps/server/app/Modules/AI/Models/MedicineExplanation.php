<?php

declare(strict_types=1);

namespace App\Modules\AI\Models;

use App\Core\Database\ModuleRecord;
use Illuminate\Database\Eloquent\Model;

/**
 * What a content of a medicine is for, in approved words (plan-WP-21 decision 11): rule data of the kind `medicine_explanations`.
 * A row may be written only while its rule set is a draft; the database holds that.
 *
 * @property string $id
 * @property string $rule_set_id
 * @property string $ingredient_id
 * @property string $used_for_bn
 * @property string $used_for_en
 * @property string $cautions_bn
 * @property string $cautions_en
 * @property string $source
 */
final class MedicineExplanation extends Model
{
    use ModuleRecord;

    protected $table = 'medicine_explanations';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['created_at' => 'immutable_datetime', 'updated_at' => 'immutable_datetime'];
    }
}
