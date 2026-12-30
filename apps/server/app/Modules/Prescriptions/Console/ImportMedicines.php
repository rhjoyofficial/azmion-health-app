<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Console;

use App\Modules\Prescriptions\Actions\Medicines\LoadMedicineList;
use App\Modules\Prescriptions\Support\MedicineStaff;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use InvalidArgumentException;

#[Signature('medicines:import {file : a CSV file} {--source= : dgda or licensed_db} {--by= : mail address of the staff member who brings the list}')]
#[Description('Load a medicine list beside the one in use; another person publishes it')]
final class ImportMedicines extends Command
{
    public function handle(LoadMedicineList $load, MedicineStaff $staff): int
    {
        $source = $this->option('source');
        if (! in_array($source, ['dgda', 'licensed_db'], true)) {
            $this->error('Give --source=dgda or --source=licensed_db');

            return self::INVALID;
        }
        try {
            $by = $staff->named((string) $this->option('by'));
        } catch (InvalidArgumentException $unknown) {
            $this->error($unknown->getMessage());

            return self::INVALID;
        }
        $done = $load->handle($by, (string) $this->argument('file'), $source);
        foreach (array_slice($done['wrong'], 0, 50) as $line) {
            $this->error($line);
        }
        if ($done['asked'] !== []) {
            $this->warn(count($done['asked']).' contents are unknown. Each is a question for two people now; load the list again when they are answered:');
            $this->line(implode(PHP_EOL, $done['asked']));
        }
        if ($done['batch'] === null) {
            $this->error('Nothing was loaded.');

            return self::FAILURE;
        }
        $this->info("Loaded {$done['batch']->row_count} medicines, {$done['new']} of them new. Another person publishes them: medicines:publish {$done['batch']->id}");

        return self::SUCCESS;
    }
}
