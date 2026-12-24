<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Jobs;

use App\Core\Files\FileStore;
use App\Core\Files\Models\StoredFile;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Modules\Accounts\Models\PhoneChangeEvidence;
use App\Modules\Accounts\Support\LegalHolds;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Daily (plan-WP-08 decision 37): the ID photos of lost-number requests are deleted `accounts.phone_move_evidence_days`
 * after their request closed, and a photo that matched no account the same number of days after it was sent. The object,
 * then the row, with one `deletion_logs` row each. The photo about a person under a legal hold stays (decision 34).
 *
 * Then the completed number moves of erased accounts, kept only so the old number stays blocked for new sign-ups, once
 * that block (`accounts.number_reuse_block_days`) has ended (decision 33).
 *
 * Each row is asked again under its lock and deleted in a transaction of its own: a second run finds nothing, and a photo
 * the storage cannot delete today is reported and does not hold up the others.
 */
final class PurgePhoneMoveEvidenceJob implements ShouldQueue
{
    use Queueable;

    private const int AT_ONCE = 200;

    private const string EVIDENCE_RULE = 'accounts.phone_move_evidence_days';

    private const string BLOCK_RULE = 'accounts.number_reuse_block_days';

    public function handle(Clock $clock, SettingsService $settings, FileStore $files, LegalHolds $holds): void
    {
        $run = (string) Str::uuid7();
        $days = $settings->int('accounts.phone_move_evidence_days');
        $this->purgeEvidence($clock->now()->subDays($days), $days, $run, $clock, $files, $holds);
        $block = $settings->int('accounts.number_reuse_block_days');
        $this->purgeErasedMoves($clock->now()->subDays($block), $block, $run, $clock);
    }

    private function purgeEvidence(CarbonImmutable $until, int $days, string $run, Clock $clock, FileStore $files, LegalHolds $holds): void
    {
        $this->dueEvidence($until)->select('phone_change_evidence.*')->chunkById(self::AT_ONCE, function ($rows) use ($until, $days, $run, $clock, $files, $holds): void {
            foreach ($rows as $row) {
                try {
                    DB::transaction(function () use ($row, $until, $days, $run, $clock, $files, $holds): void {
                        $due = $this->dueEvidence($until)->whereKey($row->id)->lock('for update of phone_change_evidence')->first(['phone_change_evidence.*']);
                        if ($due === null || $this->isHeld($due, $holds)) {
                            return;
                        }
                        $file = StoredFile::query()->findOrFail($due->file_id);
                        $due->delete();
                        $this->log('phone_change_evidence', $due->id, self::EVIDENCE_RULE, $days, 1, $run, $clock);
                        $files->delete($file, self::EVIDENCE_RULE);
                    });
                } catch (Throwable $failed) {
                    report($failed);
                }
            }
        }, 'phone_change_evidence.id', 'id');
    }

    /**
     * Closed long enough ago, or sent long enough ago and never tied to a request. A rejected request has no time of its
     * own for that: its last change is the closing.
     *
     * @return Builder<PhoneChangeEvidence>
     */
    private function dueEvidence(CarbonImmutable $until): Builder
    {
        $at = $until->format('Y-m-d H:i:s.uP');

        return PhoneChangeEvidence::query()->leftJoin('phone_change_requests AS r', 'r.id', '=', 'phone_change_evidence.request_id')
            ->where(fn ($due) => $due
                ->where(fn ($orphan) => $orphan->whereNull('r.id')->where('phone_change_evidence.created_at', '<=', $at))
                ->orWhere(fn ($closed) => $closed->whereIn('r.status', ['completed', 'rejected'])->whereRaw('coalesce(r.completed_at, r.updated_at) <= ?', [$at])))
            // The photos of a move whose number may still come back: staff compare them with those of the way back.
            ->whereNotExists(fn ($marked) => $marked->from('users')->whereColumn('users.id', 'r.user_id')->whereColumn('users.frozen_phone_hash', 'r.old_phone_hash'));
    }

    private function isHeld(PhoneChangeEvidence $evidence, LegalHolds $holds): bool
    {
        if ($evidence->request_id === null) {
            return false;
        }
        $person = DB::table('phone_change_requests')->join('persons', 'persons.user_id', '=', 'phone_change_requests.user_id')
            ->where('phone_change_requests.id', $evidence->request_id)->value('persons.id');

        return is_string($person) && $holds->blocks($person);
    }

    private function purgeErasedMoves(CarbonImmutable $until, int $days, string $run, Clock $clock): void
    {
        DB::transaction(function () use ($until, $days, $run, $clock): void {
            $gone = DB::select(<<<'SQL'
                DELETE FROM phone_change_requests r USING users u
                WHERE u.id = r.user_id AND u.status = 'erased' AND r.status = 'completed' AND r.completed_at <= ?
                  AND NOT EXISTS (SELECT 1 FROM phone_change_evidence e WHERE e.request_id = r.id)
                RETURNING r.id
                SQL, [$until->format('Y-m-d H:i:s.uP')]);
            foreach ($gone as $row) {
                $this->log('phone_change_requests', (string) data_get($row, 'id'), self::BLOCK_RULE, $days, 0, $run, $clock);
            }
        });
    }

    private function log(string $type, string $id, string $rule, int $days, int $files, string $run, Clock $clock): void
    {
        DB::table('deletion_logs')->insert([
            'data_type' => $type, 'record_id' => $id, 'person_id' => null, 'method' => 'deleted', 'trigger' => 'retention',
            'rule_key' => $rule, 'rule_value' => (string) $days, 'files_deleted' => $files, 'job_run_id' => $run,
            'deleted_at' => $clock->now()->format('Y-m-d H:i:s.uP'),
        ]);
    }
}
