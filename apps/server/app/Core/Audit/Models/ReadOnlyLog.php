<?php

declare(strict_types=1);

namespace App\Core\Audit\Models;

use App\Core\Audit\AuditException;

/**
 * For the log models: reading only. Rows are written by AuditLogger, AccessLogger and AuditSealer, never through
 * a model, and the database refuses any change anyway (append-only trigger).
 */
trait ReadOnlyLog
{
    public static function bootReadOnlyLog(): void
    {
        static::saving(fn () => throw new AuditException('log rows are written by the Core loggers only'));
        static::deleting(fn () => throw new AuditException('log rows are never deleted'));
    }
}
