<?php

declare(strict_types=1);

namespace App\Core\Logging;

use Illuminate\Log\Logger;

/**
 * Puts AllowlistProcessor on a log channel (plan-WP-07 decision 40). Named in the `tap` list of EVERY channel in
 * config/logging.php (LogScanTest checks it). Monolog runs the processor pushed last first, and Laravel's context
 * processor is pushed after the taps, so the allow-list sees the shared context and runs before the placeholder
 * processor fills `{key}` in the message.
 */
final class AllowlistTap
{
    public function __invoke(Logger $logger): void
    {
        $logger->pushProcessor(new AllowlistProcessor);
    }
}
