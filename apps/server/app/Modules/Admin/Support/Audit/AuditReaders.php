<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Audit;

use App\Models\User;
use App\Modules\Foundation\Support\PermissionSet;

/** Who reads the audit log, and how much of it (spec/03: ADM all, ML with a reason and clinical entries only). */
final class AuditReaders
{
    public const string READ = 'foundation.audit.read';

    private const string ALL = 'ADM';

    public function __construct(private readonly PermissionSet $permissions) {}

    /** Every role but the admin's own reads as the medical lead does, also a copy of the admin's. */
    public function isLimited(User $reader): bool
    {
        return ! in_array(self::ALL, $this->permissions->rolesFor($reader), true);
    }
}
