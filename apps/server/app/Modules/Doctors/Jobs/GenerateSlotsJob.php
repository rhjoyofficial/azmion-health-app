<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Jobs;

use App\Core\Queues\QueueName;
use App\Modules\Doctors\Enums\DoctorStatus;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

/**
 * The night run of the slots (plan-WP-11 decision 37, 01:00 in Dhaka): queues one ReconcileDoctorSlotsJob per approved
 * doctor, which moves the horizon one day on. It takes 200 doctors and queues itself for the next 200 a few seconds later,
 * so ten thousand doctors do not stand in the queue before a job a person waits for. Safe to run twice: at most one job
 * waits per doctor, and a reconcile that finds nothing to do writes no slot.
 */
final class GenerateSlotsJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public const int CHUNK = 200;

    public const int STEP_SECONDS = 5;

    public int $tries = 3;

    /** @var list<int> spec/01 section 7 */
    public array $backoff = [60, 300, 900];

    /** Seconds after which a lost mark no longer keeps the next night away. */
    public int $uniqueFor = 3600;

    /** @param  string|null  $afterDoctorId  the last doctor of the chunk before; null starts the night */
    public function __construct(public readonly ?string $afterDoctorId = null)
    {
        $this->onQueue(QueueName::Maintenance);
    }

    public function uniqueId(): string
    {
        return $this->afterDoctorId ?? 'start';
    }

    public function handle(): void
    {
        /** @var list<string> $ids */
        $ids = DB::table('doctors')->where('status', DoctorStatus::Approved->value)
            ->when($this->afterDoctorId !== null, fn ($query) => $query->where('id', '>', $this->afterDoctorId))
            ->orderBy('id')->limit(self::CHUNK)->pluck('id')->all();

        ReconcileDoctorSlotsJob::queueFor($ids);
        if (count($ids) === self::CHUNK) {
            self::dispatch($ids[self::CHUNK - 1])->delay(self::STEP_SECONDS);
        }
    }
}
