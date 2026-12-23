<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Jobs;

use App\Core\Queues\QueueName;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Modules\Doctors\Actions\Review\ExpireCredentials;
use App\Modules\Doctors\Support\DoctorNotices;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Query\Builder;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Five past every hour in Dhaka, the first time at 00:05 (plan-WP-11 decision 17): documents whose last day is over end, and a doctor without a
 * registration stops working, before the first patient of the day. Doctor by doctor, each in a transaction of its own, so
 * one bad row never stops the run, and what failed is tried again an hour later. Run twice it finds nothing the second time.
 *
 * A doctor it cannot finish still works on paper that is over (review of W11-B, M2): operations and the admins are told, once
 * a day, and the log has an error line each time.
 */
final class ExpireCredentialsJob implements ShouldQueue
{
    use Queueable;

    public const string TEMPLATE = 'staff.doctor_expiry_failed';

    /** @var list<string> the roles that are told */
    private const array TOLD = ['OPS', 'ADM'];

    public int $tries = 1;

    public function __construct()
    {
        $this->onQueue(QueueName::Maintenance);
    }

    public function handle(Clock $clock, ExpireCredentials $expire): void
    {
        $doctorIds = DB::table('doctor_credentials')->where('status', 'verified')->where('expires_on', '<', DhakaTime::date($clock->now()))
            ->distinct()->orderBy('doctor_id')->pluck('doctor_id')->all();
        $counts = ['doctors' => count($doctorIds), 'documents' => 0, 'failed' => 0];
        foreach ($doctorIds as $doctorId) {
            try {
                $counts['documents'] += $expire->handle((string) $doctorId);
            } catch (Throwable $e) {
                $counts['failed']++;
                report($e);
            }
        }
        if ($counts['failed'] === 0) {
            Log::info('doctors.expire_credentials', $counts);

            return;
        }
        Log::error('doctors.expire_credentials', $counts);
        $this->tellOperations($clock);
    }

    /** In general words: the notice names no doctor. */
    private function tellOperations(Clock $clock): void
    {
        $day = DhakaTime::date($clock->now());
        if (! Cache::add('doctors.expire_credentials.told.'.$day, true, 2 * 24 * 60 * 60)) {
            return;
        }
        $staff = DB::table('users as u')->where('u.account_kind', 'staff')->where('u.status', 'active')
            ->whereExists(fn (Builder $q) => $q->selectRaw('1')->from('user_roles as ur')->join('roles as r', 'r.id', '=', 'ur.role_id')
                ->whereColumn('ur.user_id', 'u.id')->whereNull('ur.revoked_at')->whereIn('r.code', self::TOLD))
            ->orderBy('u.id')->pluck('u.id');
        foreach ($staff as $id) {
            DoctorNotices::sendAfterCommit((string) $id, self::TEMPLATE);
        }
    }
}
