<?php

declare(strict_types=1);

namespace App\Core\Audit;

/**
 * A model implements this to say how the audit log keeps its fields, for example
 * ['value' => AuditField::Clear, 'chief_complaint' => AuditField::Personal].
 * Fields it does not list follow the default rules of AuditFieldClassifier (unknown text = hashed).
 * A declaration can never make an encrypted field (*_enc or an encrypted cast) clear.
 */
interface DeclaresAuditFields
{
    /** @return array<string, AuditField> */
    public function auditFields(): array;
}
