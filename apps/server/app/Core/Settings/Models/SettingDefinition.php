<?php

declare(strict_types=1);

namespace App\Core\Settings\Models;

use App\Core\Settings\SettingType;
use Illuminate\Database\Eloquent\Model;

/**
 * The shape of one setting (spec/02 setting_definitions), seeded from spec/08. Keyed by `key`, no id.
 *
 * @property string $key
 * @property string $group
 * @property SettingType $type
 * @property mixed $default_value
 * @property mixed $min_value
 * @property mixed $max_value
 * @property mixed $allowed
 * @property string $edit_permission
 * @property string $takes_effect
 * @property bool $is_sensitive
 * @property bool $needs_step_up
 * @property string $step_up_class none, money, role, brand or spec (plan-WP-09 decision 7; brand and spec are never scheduled)
 * @property string $description_en
 */
final class SettingDefinition extends Model
{
    protected $primaryKey = 'key';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'type' => SettingType::class,
            'default_value' => 'json',
            'min_value' => 'json',
            'max_value' => 'json',
            'allowed' => 'json',
            'is_sensitive' => 'boolean',
            'needs_step_up' => 'boolean',
        ];
    }

    /** @return list<string> scope_types, read from the PostgreSQL text[] literal "{global,doctor}" */
    public function scopeTypes(): array
    {
        $raw = $this->getAttribute('scope_types');

        return is_string($raw) && $raw !== '{}' ? explode(',', trim($raw, '{}')) : [];
    }
}
