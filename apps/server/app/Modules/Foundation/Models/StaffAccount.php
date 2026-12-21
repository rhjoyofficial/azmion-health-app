<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Models;

use App\Core\Audit\AuditField;
use App\Core\Audit\DeclaresAuditFields;
use App\Core\Database\ModuleRecord;
use Illuminate\Database\Eloquent\Model;

/**
 * A staff or partner account as the subject of the staff pages' audit rows (plan-WP-09 decisions 36, 37, 54): the
 * `users` row, read only here, with the fields those rows carry declared readable (role codes, and phone numbers
 * masked to their last three digits). Nothing is ever saved through this model.
 */
final class StaffAccount extends Model implements DeclaresAuditFields
{
    use ModuleRecord;

    protected $table = 'users';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $guarded = ['*'];

    /** @return list<string> */
    public function uniqueIds(): array
    {
        return [];
    }

    /** @return array<string, AuditField> */
    public function auditFields(): array
    {
        return [
            'added' => AuditField::Clear,
            'removed' => AuditField::Clear,
            'roles' => AuditField::Clear,
            'old_phone_masked' => AuditField::Clear,
            'new_phone_masked' => AuditField::Clear,
            'enrol_until' => AuditField::Clear,
            'approved_by_id' => AuditField::Clear,
        ];
    }

    /** The audit subject for this account id (no query). */
    public static function subject(string $userId): self
    {
        $account = new self;
        $account->setRawAttributes(['id' => $userId], true);
        $account->exists = true;

        return $account;
    }
}
