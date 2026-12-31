<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Console;

use App\Modules\Prescriptions\Support\SealCheck;
use Carbon\CarbonImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

#[Signature('prescriptions:verify {--since= : first Dhaka day of signing to look at, YYYY-MM-DD (default: every signature)}')]
#[Description('Prove that no signed prescription was changed behind our back and no cancelled one came back (non-zero exit on any problem)')]
final class VerifySeals extends Command
{
    public function handle(SealCheck $check): int
    {
        $since = $this->option('since');
        if ($since !== null && ! CarbonImmutable::canBeCreatedFromFormat($since, 'Y-m-d')) {
            $this->error('--since must be a day, YYYY-MM-DD');

            return self::INVALID;
        }
        $result = $check->run($since);
        if ($result['isFirstList']) {
            $this->warn('This was the first list: the audit log knows none before it. If there were lists already, call the lead.');
        }
        if ($result['ended'] > 0) {
            // A sudden jump is for a person to look at, also when every single one is in order.
            Log::info('Prescriptions that ended with their health record since the last list', ['ended' => $result['ended']]);
        }
        if ($result['problems'] !== []) {
            foreach ($result['problems'] as $problem) {
                $this->error("Prescription check FAILED: {$problem}");
            }
            // Ids only: no word of a prescription goes into a log.
            Log::critical('Prescription check failed', ['versions' => $result['versions'], 'problems' => array_slice($result['problems'], 0, 100)]);

            return self::FAILURE;
        }
        $this->info("Prescriptions verified: {$result['versions']} signatures, {$result['cancelled']} cancels, {$result['lists']} lists. {$result['ended']} ended with their health record since the last list.");

        return self::SUCCESS;
    }
}
