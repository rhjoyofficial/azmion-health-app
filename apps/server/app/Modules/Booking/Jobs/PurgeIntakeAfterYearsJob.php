<?php

declare(strict_types=1);

namespace App\Modules\Booking\Jobs;

use App\Core\Files\FileStore;
use App\Core\Files\Models\StoredFile;
use App\Core\Queues\QueueName;
use App\Core\Time\Clock;
use App\Modules\Accounts\Support\LegalHolds;
use App\Modules\Booking\DataRights\HealthRecordYears;
use App\Modules\Booking\Events\VisitWordsPurged;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Models\IntakeForm;
use App\Modules\Booking\Models\VoiceNote;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Daily (plan-WP-12 decision 48): the form and the recording of every booking of a person whose years of the health record are
 * over (HealthRecordYears), whether the account is still there or not. The booking itself stays. A person under a legal hold keeps
 * everything (plan-WP-08 decision 34).
 *
 * Each form and each recording goes in a small transaction of its own, with one `deletion_logs` row, and is asked again there under
 * the row of the person, which a new booking and a new hold take too. The sound is deleted last: when the storage refuses, the row
 * and its log line come back, so no sound is ever left that no row names, and the next run finds it. A run that stops in the
 * middle is finished by the next one, also when the sound was gone already.
 */
final class PurgeIntakeAfterYearsJob implements ShouldQueue
{
    use Queueable;

    private const int AT_ONCE = 200;

    /** What the last handle() of this object did (the same numbers go to the log). */
    public int $forms = 0;

    public int $recordings = 0;

    public function __construct()
    {
        $this->onQueue(QueueName::Maintenance);
    }

    public function handle(HealthRecordYears $years, LegalHolds $holds, FileStore $files, Clock $clock): void
    {
        $runId = strtolower((string) Str::uuid7($clock->now()));
        $remove = fn (IntakeForm|VoiceNote $row): int => DB::transaction(fn (): int => $this->remove($row, $years, $holds, $files, $clock->now(), $runId), 2);
        $this->forms = $this->purge(IntakeForm::class, $years, $remove);
        $this->recordings = $this->purge(VoiceNote::class, $years, $remove);

        Log::info('intake purged after its years', ['run' => $runId, 'forms' => $this->forms, 'recordings' => $this->recordings]);
    }

    /**
     * @param  class-string<IntakeForm>|class-string<VoiceNote>  $class
     * @param  Closure(IntakeForm|VoiceNote): int  $remove
     * @return int how many rows went
     */
    private function purge(string $class, HealthRecordYears $years, Closure $remove): int
    {
        $gone = 0;
        $due = Booking::query()->select('bookings.id')->whereIn('person_id', $years->over(DB::table('persons'))->select('persons.id'));
        $class::query()->whereIn('booking_id', $due)->chunkById(self::AT_ONCE, function (Collection $rows) use ($remove, &$gone): void {
            foreach ($rows as $row) {
                try {
                    $gone += $remove($row);
                } catch (Throwable $failed) {
                    // One the storage refuses today does not hold up the others.
                    report($failed);
                }
            }
        });

        return $gone;
    }

    /** @return int<0, 1> how many rows went */
    private function remove(IntakeForm|VoiceNote $found, HealthRecordYears $years, LegalHolds $holds, FileStore $files, CarbonImmutable $now, string $runId): int
    {
        $personId = (string) Booking::query()->whereKey($found->booking_id)->value('person_id');
        // The meeting point with a new booking and with a hold: both write or lock this row.
        DB::update('UPDATE persons SET updated_at = updated_at WHERE id = ?', [$personId]);
        if ($holds->blocks($personId) || $years->over(DB::table('persons')->where('id', $personId))->doesntExist()) {
            return 0;
        }
        $row = $found::query()->whereKey($found->id)->lockForUpdate()->first();
        if ($row === null) {
            return 0;
        }
        $file = $row instanceof VoiceNote ? StoredFile::query()->whereKey($row->file_id)->whereNull('deleted_at')->lockForUpdate()->first() : null;
        $row->delete();
        DB::afterCommit(static fn () => VisitWordsPurged::dispatch($row->booking_id));
        DB::table('deletion_logs')->insert([
            'data_type' => $row->getTable(), 'record_id' => $row->id, 'person_id' => $personId, 'method' => 'deleted', 'trigger' => 'retention',
            'rule_key' => HealthRecordYears::RULE, 'rule_value' => (string) $years->years(), 'files_deleted' => $file === null ? 0 : 1, 'job_run_id' => $runId,
            'deleted_at' => $now->format('Y-m-d H:i:s.uP'),
        ]);
        if ($file !== null) {
            $files->delete($file, HealthRecordYears::RULE);
        }

        return 1;
    }
}
