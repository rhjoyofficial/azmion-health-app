<?php

declare(strict_types=1);

namespace App\Core\Audit;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

#[Signature('audit:verify-seals {--since= : first Dhaka day to check, YYYY-MM-DD (default: every seal)}')]
#[Description('Prove no audit row was changed, added or removed since its day was sealed (non-zero exit on any problem)')]
final class VerifyAuditSeals extends Command
{
    public function handle(AuditSealer $sealer): int
    {
        $since = $this->option('since');
        if ($since !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $since) !== 1) {
            $this->error('--since must be a day, YYYY-MM-DD');

            return self::INVALID;
        }

        $result = $sealer->verify($since);

        if ($result['problems'] !== []) {
            foreach ($result['problems'] as $problem) {
                $this->error("Audit seal check FAILED: {$problem}");
            }
            Log::critical('Audit seal check failed', $result);

            return self::FAILURE;
        }

        $this->info("Audit seals verified: {$result['days']} days, {$result['rows']} rows.");

        return self::SUCCESS;
    }
}
