<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Console;

use App\Modules\Prescriptions\Actions\Medicines\LoadPairs;
use App\Modules\Prescriptions\Support\MedicineStaff;
use App\Modules\Prescriptions\Support\RxProblem;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use InvalidArgumentException;

#[Signature('medicines:import-pairs {file : a CSV file} {--entered-by= : mail address} {--confirmed-by= : mail address of another person}')]
#[Description('Load pairs of contents that do not go together, entered by one person and confirmed by another')]
final class ImportPairs extends Command
{
    public function handle(LoadPairs $load, MedicineStaff $staff): int
    {
        try {
            $done = $load->handle($staff->named((string) $this->option('entered-by')), $staff->named((string) $this->option('confirmed-by')), (string) $this->argument('file'));
        } catch (InvalidArgumentException|RxProblem $problem) {
            $this->error($problem instanceof RxProblem ? $problem->words() : $problem->getMessage());

            return self::INVALID;
        }
        if ($done['wrong'] !== []) {
            foreach (array_slice($done['wrong'], 0, 50) as $line) {
                $this->error($line);
            }
            $this->error('Nothing was loaded.');

            return self::FAILURE;
        }
        $this->info("{$done['new']} new, {$done['changed']} changed, {$done['same']} as before.");

        return self::SUCCESS;
    }
}
