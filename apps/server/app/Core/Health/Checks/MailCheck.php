<?php

declare(strict_types=1);

namespace App\Core\Health\Checks;

use App\Core\Health\HealthCheck;
use App\Core\Health\TcpProbe;

/**
 * Proves the SMTP server (Mailpit locally) is listening. Sends nothing.
 */
final class MailCheck implements HealthCheck
{
    public function name(): string
    {
        return 'mail';
    }

    public function run(): void
    {
        TcpProbe::open(
            config()->string('mail.mailers.smtp.host'),
            (int) config('mail.mailers.smtp.port'),
            (float) config()->integer('health.timeout_seconds'),
        );
    }
}
