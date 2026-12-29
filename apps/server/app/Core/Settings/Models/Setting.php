<?php

declare(strict_types=1);

namespace App\Core\Settings\Models;

use App\Core\Audit\AuditField;
use App\Core\Audit\DeclaresAuditFields;
use App\Core\Settings\Checks\AlarmPhones;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * The latest value written for a key in one scope (spec/02 settings); it may still wait for its effective_from,
 * so read values through SettingsService, never from this table.
 *
 * @property string $id
 * @property string $key
 * @property string $scope_type
 * @property string|null $scope_id
 * @property mixed $value
 * @property int $version
 * @property bool $is_cleared the latest write of this level was a clear, or a cancel left it holding nothing (decision 3)
 * @property string $updated_by
 */
final class Setting extends Model implements DeclaresAuditFields
{
    use HasUuids;

    protected $guarded = [];

    protected $dateFormat = 'Y-m-d H:i:s.uP';

    /**
     * Setting values are business values (secrets never live in settings, spec/08 section 1). The one exception is the list of phones
     * for the night: numbers of our own people, which the audit log never shows (plan-WP-15 decision 41).
     */
    public function auditFields(): array
    {
        return ['value' => $this->key === AlarmPhones::KEY ? AuditField::Personal : AuditField::Clear, 'effective_from' => AuditField::Clear];
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'value' => 'json',
            'version' => 'integer',
            'is_cleared' => 'boolean',
        ];
    }
}
