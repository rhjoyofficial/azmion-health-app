<?php

declare(strict_types=1);

namespace App\Core\Settings\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * One saved change of a setting (spec/02 setting_changes). APPEND-ONLY: the database refuses update and delete.
 *
 * @property string $id
 * @property string $key
 * @property string $action set, clear or cancel (plan-WP-09 decisions 3 and 5a)
 * @property string|null $cancels_change_id the change a cancel row cancels
 * @property string $scope_type
 * @property string|null $scope_id
 * @property mixed $old_value
 * @property mixed $new_value
 * @property int $version
 * @property string $changed_by
 * @property string|null $reason
 * @property CarbonImmutable $effective_from
 * @property CarbonImmutable $changed_at
 */
final class SettingChange extends Model
{
    use HasUuids;

    public const UPDATED_AT = null;

    protected $guarded = [];

    protected $dateFormat = 'Y-m-d H:i:s.uP';

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'old_value' => 'json',
            'new_value' => 'json',
            'version' => 'integer',
            'effective_from' => 'immutable_datetime',
            'changed_at' => 'immutable_datetime',
        ];
    }
}
