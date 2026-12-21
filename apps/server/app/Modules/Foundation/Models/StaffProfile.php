<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Models;

use App\Core\Audit\AuditField;
use App\Core\Audit\DeclaresAuditFields;
use App\Core\Database\ModuleRecord;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The work name, title and BMDC number of a staff or partner account (plan-WP-09 decision 35; table staff_profiles,
 * key user_id). Plain model: UpdateStaffProfile and SetStaffBmdc own the rules, the database the shapes and kinds.
 * The work name, title and BMDC number are kept in clear in the audit trail: they are what the company shows of its own
 * staff, never personal health data.
 */
final class StaffProfile extends Model implements DeclaresAuditFields
{
    use ModuleRecord;

    protected $table = 'staff_profiles';

    protected $primaryKey = 'user_id';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /**
     * The key is the account's id, never a new one (HasUuids would make one).
     *
     * @return list<string>
     */
    public function uniqueIds(): array
    {
        return [];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** @return array<string, AuditField> */
    public function auditFields(): array
    {
        return [
            'display_name' => AuditField::Clear,
            'title' => AuditField::Clear,
            'bmdc_number' => AuditField::Clear,
        ];
    }
}
