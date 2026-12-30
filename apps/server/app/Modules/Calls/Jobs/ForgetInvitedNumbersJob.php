<?php

declare(strict_types=1);

namespace App\Modules\Calls\Jobs;

use App\Core\Queues\QueueName;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Modules\Accounts\Support\LegalHolds;
use App\Modules\Calls\Enums\ConsultStatus;
use App\Modules\Calls\Models\CallInvite;
use App\Modules\Calls\Models\Consult;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Every night (plan-WP-16, beside the call 18): the numbers of those who were invited into a call go `calls.invite_number_days` after its
 * consult was closed. Whoever came stays in the row without their number. An invitation nobody took is nothing but a number
 * (call_invites_whom_check), so its row goes. A consult that was called off is never closed: its days count from its last change, which
 * is the calling off. Until then a deletion finds them all (CallSection). A patient under a legal hold keeps everything.
 *
 * Each row in a transaction of its own, asked again under the row of the patient, which a new hold and a deletion take too. A run that
 * stops in the middle is finished by the next one.
 */
final class ForgetInvitedNumbersJob implements ShouldQueue
{
    use Queueable;

    private const int AT_ONCE = 200;

    private const string RULE = 'calls.invite_number_days';

    public function __construct()
    {
        $this->onQueue(QueueName::Maintenance);
    }

    public function handle(LegalHolds $holds, SettingsService $settings, Clock $clock): void
    {
        $days = $settings->int('calls.invite_number_days');
        $until = $clock->now()->subDays($days);
        $run = (string) Str::uuid7($clock->now());
        $gone = 0;
        $this->due($until)->chunkById(self::AT_ONCE, function (Collection $rows) use ($holds, $until, $days, $run, $clock, &$gone): void {
            foreach ($rows as $row) {
                try {
                    $gone += DB::transaction(fn (): int => $this->forget($row, $holds, $until, $days, $run, $clock->now()), 2);
                } catch (Throwable $failed) {
                    // One that fails today does not hold up the others.
                    report($failed);
                }
            }
        });

        Log::info('numbers of invited guests deleted', ['run' => $run, 'rows' => $gone]);
    }

    /** @return Builder<CallInvite> */
    private function due(CarbonImmutable $until): Builder
    {
        $at = $until->format('Y-m-d H:i:s.uP');

        return CallInvite::query()->whereNotNull('phone_hash')->whereIn('consult_id', Consult::query()->select('id')
            ->where(static fn (Builder $over) => $over
                ->where(static fn (Builder $closed) => $closed->where('status', ConsultStatus::Closed->value)->where('closed_at', '<=', $at))
                ->orWhere(static fn (Builder $off) => $off->where('status', ConsultStatus::Cancelled->value)->where('updated_at', '<=', $at))));
    }

    /** @return int<0, 1> how many rows lost their number */
    private function forget(CallInvite $found, LegalHolds $holds, CarbonImmutable $until, int $days, string $run, CarbonImmutable $now): int
    {
        $personId = (string) Consult::query()->whereKey($found->consult_id)->value('person_id');
        DB::update('UPDATE persons SET updated_at = updated_at WHERE id = ?', [$personId]);
        $invite = $holds->blocks($personId) ? null : $this->due($until)->whereKey($found->id)->lockForUpdate()->first();
        if ($invite === null) {
            return 0;
        }
        $hasGuest = $invite->invited_user_id !== null;
        $hasGuest ? $invite->forceFill(['phone_hash' => null, 'phone_last3' => null])->save() : $invite->delete();
        DB::table('deletion_logs')->insert([
            'data_type' => $invite->getTable(), 'record_id' => $invite->id, 'person_id' => $personId, 'method' => $hasGuest ? 'anonymised' : 'deleted', 'trigger' => 'retention',
            'rule_key' => self::RULE, 'rule_value' => (string) $days, 'files_deleted' => 0, 'job_run_id' => $run, 'deleted_at' => $now->format('Y-m-d H:i:s.uP'),
        ]);

        return 1;
    }
}
