<?php

declare(strict_types=1);

namespace App\Modules\AI\Models;

use App\Core\Database\Casts\PgArray;
use App\Core\Database\ModuleRecord;
use Illuminate\Database\Eloquent\Model;

/**
 * A topic the patient helper may answer about, with its approved text (plan-WP-21 decision 7): rule data of the kind `helper_topics`.
 * A row may be written only while its rule set is a draft; the database holds that.
 *
 * @property string $id
 * @property string $rule_set_id
 * @property string $code
 * @property string $title_bn
 * @property string $title_en
 * @property string $body_bn
 * @property string $body_en
 * @property list<string> $phrases_bn
 * @property list<string> $phrases_en
 * @property string|null $speciality_id
 * @property string $source
 * @property int $sort
 */
final class HelperTopic extends Model
{
    use ModuleRecord;

    protected $table = 'helper_topics';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['phrases_bn' => PgArray::class, 'phrases_en' => PgArray::class, 'sort' => 'integer', 'created_at' => 'immutable_datetime', 'updated_at' => 'immutable_datetime'];
    }
}
