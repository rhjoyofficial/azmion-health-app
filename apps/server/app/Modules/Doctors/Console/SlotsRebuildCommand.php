<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Console;

use App\Core\Audit\AuditLogger;
use App\Core\Time\DhakaTime;
use App\Modules\Doctors\Actions\Schedule\ReconcileSlots;
use App\Modules\Doctors\Enums\DoctorStatus;
use App\Modules\Doctors\Models\DoctorCalendar;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

/**
 * Makes the free times of every doctor anew from one day on (plan-WP-11 decision 38). For the day the clock of Bangladesh
 * changes after all: once the server has the new time zone data, the free times made before are an hour off. This withdraws
 * them and makes the right ones. A booked consult keeps its moment, which is what the patient was told, and is listed here
 * as doctor id and time, never a name. Each doctor is one transaction; safe to run twice.
 */
final class SlotsRebuildCommand extends Command
{
    protected $signature = 'doctors:slots-rebuild {--from= : the first day in Dhaka, YYYY-MM-DD}';

    protected $description = 'Makes the free consult times of all doctors anew from one day on; booked consults stay and are listed';

    public function handle(ReconcileSlots $reconcile, AuditLogger $audit): int
    {
        $from = $this->option('from');
        try {
            DhakaTime::dayStart(is_string($from) ? $from : '');
        } catch (InvalidArgumentException) {
            $this->error('Give the first day: --from=YYYY-MM-DD');

            return self::INVALID;
        }

        $totals = ['doctors' => 0, 'made' => 0, 'withdrawn' => 0, 'kept' => 0, 'failed' => 0];
        $doctors = DB::table('doctors')->select('id')->whereIn('status', [DoctorStatus::Approved->value, DoctorStatus::Suspended->value]);
        foreach ($doctors->lazyById(200) as $row) {
            $doctorId = (string) $row->id;
            try {
                $changes = DB::transaction(fn (): array => $this->rebuild($doctorId, (string) $from, $reconcile, $audit), 3);
            } catch (Throwable $e) {
                // One doctor who cannot be done now does not keep the others from the right times.
                report($e);
                $this->error("doctor {$doctorId}: failed, see the log");
                $totals['failed']++;

                continue;
            }
            $totals['doctors']++;
            $totals['made'] += $changes['made'];
            $totals['withdrawn'] += $changes['withdrawn'];
            $totals['kept'] += count($changes['kept']);
            foreach ($changes['kept'] as $slot) {
                $this->line("doctor {$doctorId}: ".DhakaTime::toDhaka($slot['starts_at'])->format('Y-m-d H:i')." {$slot['status']} stays");
            }
        }
        $this->info("doctors {$totals['doctors']}, times made {$totals['made']}, withdrawn {$totals['withdrawn']}, consults outside the hours {$totals['kept']}, failed {$totals['failed']}");

        return $totals['failed'] === 0 ? self::SUCCESS : self::FAILURE;
    }

    /** @return array{kept: list<array<string, mixed>>, made: int, withdrawn: int, blocked: int, reopened: int} */
    private function rebuild(string $doctorId, string $from, ReconcileSlots $reconcile, AuditLogger $audit): array
    {
        $changes = $reconcile->handle($doctorId, $from);
        if ($changes['made'] + $changes['withdrawn'] > 0) {
            $audit->audit('slots.reconciled', DoctorCalendar::query()->findOrFail($doctorId), [], [
                'made_count' => $changes['made'], 'withdrawn_count' => $changes['withdrawn'], 'kept_count' => count($changes['kept']),
            ], 'doctors:slots-rebuild');
        }

        return $changes;
    }
}
