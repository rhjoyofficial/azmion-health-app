<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Console;

use App\Modules\Prescriptions\Actions\Medicines\PublishMedicineList;
use App\Modules\Prescriptions\Support\MedicineStaff;
use App\Modules\Prescriptions\Support\RxProblem;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use InvalidArgumentException;

#[Signature('medicines:publish {batch : the id that medicines:import gave} {--by= : mail address of the second person} {--reason= : why, for the audit log}')]
#[Description('Put a loaded medicine list in the place of the one in use')]
final class PublishMedicines extends Command
{
    public function handle(PublishMedicineList $publish, MedicineStaff $staff): int
    {
        $reason = trim((string) $this->option('reason'));
        $batch = (string) $this->argument('batch');
        if ($reason === '' || ! Str::isUuid($batch)) {
            $this->error('Give the id of the list and a --reason');

            return self::INVALID;
        }
        try {
            $done = $publish->handle($staff->named((string) $this->option('by')), strtolower($batch), $reason);
        } catch (InvalidArgumentException $unknown) {
            $this->error($unknown->getMessage());

            return self::INVALID;
        } catch (ModelNotFoundException) {
            $this->error('There is no such list.');

            return self::FAILURE;
        } catch (RxProblem $problem) {
            $this->error($problem->words());

            return self::FAILURE;
        } catch (QueryException $refused) {
            // Rules in force name medicines that would go; the database says which.
            if ($refused->getCode() !== '23001') {
                throw $refused;
            }
            $this->error('The rules in force name medicines that are not in this list. Publish new rules first.');

            return self::FAILURE;
        }
        $this->info("In use now: {$done->row_count} medicines.");

        return self::SUCCESS;
    }
}
