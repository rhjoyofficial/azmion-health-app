<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Models;

use App\Core\Audit\AuditField;
use App\Core\Audit\DeclaresAuditFields;
use App\Core\Database\Casts\Bytea;
use App\Core\Database\Casts\PgArray;
use App\Core\Database\ModuleRecord;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A guarded change waiting for a second admin (WP-09 security review 19 Dec, departure FIX-1; table staff_approvals):
 * a change to an admin account (RequestStaffApproval), or a roles save that gives admin power while another usable
 * admin exists (SetStaffRoles; the owner's decision B, 21 Dec 2026, migration 009110). Decided by DecideStaffApproval;
 * the database holds the shapes (who may decide, set once, never deleted). The new number is encrypted and never
 * reaches the audit trail; the requested role codes are kept in clear for the approver.
 *
 * @property string $id
 * @property string $action staff_phone_change | second_step_reset | staff_roles_admin_grant
 * @property string $target_user_id
 * @property string $requested_by
 * @property string $payload_hash 32 raw bytes
 * @property string|null $new_phone_enc E.164, encrypted
 * @property list<string>|null $role_codes the whole requested role set, sorted (staff_roles_admin_grant only)
 * @property string $reason
 * @property string $status pending | approved | refused | expired | cancelled
 * @property CarbonImmutable $expires_at
 * @property string|null $decided_by
 * @property CarbonImmutable|null $decided_at
 * @property CarbonImmutable $created_at
 */
final class StaffApproval extends Model implements DeclaresAuditFields
{
    use ModuleRecord;

    public const string PHONE_CHANGE = 'staff_phone_change';

    public const string SECOND_STEP_RESET = 'second_step_reset';

    /** A roles save that adds ADM or a role holding foundation.roles.manage (the owner's decision B). */
    public const string ROLES_ADMIN_GRANT = 'staff_roles_admin_grant';

    protected $table = 'staff_approvals';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $guarded = ['*'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'payload_hash' => Bytea::class,
            'new_phone_enc' => 'encrypted',
            'role_codes' => PgArray::class,
            'expires_at' => 'immutable_datetime',
            'decided_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function target(): BelongsTo
    {
        return $this->belongsTo(User::class, 'target_user_id');
    }

    /** @return array<string, AuditField> */
    public function auditFields(): array
    {
        return [
            'action' => AuditField::Clear,
            'status' => AuditField::Clear,
            'target_user_id' => AuditField::Clear,
            'requested_by' => AuditField::Clear,
            'decided_by' => AuditField::Clear,
            'expires_at' => AuditField::Clear,
            'new_phone_masked' => AuditField::Clear,
            'role_codes' => AuditField::Clear,
        ];
    }
}
