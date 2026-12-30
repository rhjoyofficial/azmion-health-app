<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Console;

use App\Core\Audit\AuditLogger;
use App\Modules\Prescriptions\Actions\Drafts\DropDraft;
use App\Modules\Prescriptions\Models\Prescription;
use App\Modules\Prescriptions\Support\RxLocks;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

#[Signature('prescriptions:drop-drafts {--yes : delete them; without it the command only counts}')]
#[Description('Delete every prescription that was never signed, so that the migrations of WP-17a can go back')]
final class DropDrafts extends Command
{
    public function handle(RxLocks $locks, DropDraft $drafts, AuditLogger $audit): int
    {
        $signed = Prescription::query()->where('status', '<>', 'draft')->count();
        $open = Prescription::query()->where('status', 'draft');
        $this->line("Never signed: {$open->count()}. Signed once: {$signed}.");
        if ($signed > 0) {
            $this->warn('There are signed prescriptions, so the way back stays closed whatever is deleted here.');
        }
        if ($this->option('yes') !== true) {
            $this->line('Nothing was deleted. Say --yes to delete the words of these doctors for good.');

            return self::SUCCESS;
        }
        $gone = 0;
        foreach ($open->lazyById(200) as $row) {
            DB::transaction(function () use ($row, $locks, $drafts, $audit, &$gone): void {
                $locks->person($row->person_id);
                $locks->consult($row->consult_id);
                $prescription = $locks->prescription($row->id);
                if ($prescription->status !== 'draft') {
                    return;
                }
                $audit->audit('prescription.draft_dropped', $prescription, ['status' => 'draft', 'number' => $prescription->number]);
                $drafts->handle($prescription);
                $gone++;
            }, 3);
        }
        $this->info("Deleted: {$gone}.");

        return self::SUCCESS;
    }
}
