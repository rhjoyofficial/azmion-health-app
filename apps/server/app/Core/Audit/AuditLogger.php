<?php

declare(strict_types=1);

namespace App\Core\Audit;

use Illuminate\Database\Eloquent\Model;

/**
 * STUB (WP-02 skeleton): the public signature is FIXED so other Core tools can call it now.
 * The Audit agent replaces the body (and may add the return model), never the signature.
 *
 * audit('setting.changed', $settingRow, before: ['value' => 10], after: ['value' => 20], reason: null)
 * $before / $after are field => value maps of the CHANGED fields only.
 */
final class AuditLogger
{
    /**
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     */
    public function audit(string $action, Model $subject, array $before = [], array $after = [], ?string $reason = null): void
    {
        // Filled in by the Audit tool (step 4).
    }
}
