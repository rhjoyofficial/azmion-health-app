<?php

declare(strict_types=1);

namespace App\Modules\Vault\Console;

use App\Modules\Vault\Actions\Alerts\EscalateOverdueAlerts;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('vault:escalate-alerts')]
#[Description('Tell the patient of every critical value alert that no doctor has answered in time')]
final class EscalateAlertsCommand extends Command
{
    public function handle(EscalateOverdueAlerts $escalate): int
    {
        $this->info("Escalated: {$escalate->handle()}.");

        return self::SUCCESS;
    }
}
