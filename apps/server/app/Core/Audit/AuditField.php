<?php

declare(strict_types=1);

namespace App\Core\Audit;

/** How the audit log may keep the value of one field (RT-11: never a raw personal or health value). */
enum AuditField: string
{
    /** Kept as it is: status, amounts, ids, flags, setting values. */
    case Clear = 'clear';

    /** Personal (P) or health (S) value: kept only as "hmac-sha256:<hex>", keyed by core.audit.hmac_key. */
    case Personal = 'personal';

    /** Encrypted column or secret: kept only as "<changed>", not even a hash. */
    case Redacted = 'redacted';
}
