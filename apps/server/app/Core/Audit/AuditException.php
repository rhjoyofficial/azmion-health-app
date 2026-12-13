<?php

declare(strict_types=1);

namespace App\Core\Audit;

use RuntimeException;

/** The audit or access log refused to write, or a seal could not be made. Never swallowed: no log row, no write. */
final class AuditException extends RuntimeException {}
