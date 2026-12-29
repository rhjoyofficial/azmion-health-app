<?php

declare(strict_types=1);

namespace App\Modules\Support\Jobs;

use App\Core\Queues\QueueName;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Modules\Support\Actions\Complaints\AcceptAnswer;
use App\Modules\Support\Actions\Complaints\ListComplaints;
use App\Modules\Support\Models\Complaint;
use App\Modules\Support\Support\ComplaintNews;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

/**
 * Every hour, for the dates of the complaints (plan-WP-15 decision 27): a word to the handler one day before, to the admins when the day
 * is over, each once and never to a party; and the end of what we have answered when nobody says "not solved". Nothing is ever closed
 * without an answer of ours.
 */
final class ComplaintClockJob implements ShouldQueue
{
    use Queueable;

    private const int AT_ONCE = 500;

    public int $timeout = 55;

    public function __construct()
    {
        $this->onQueue(QueueName::Default);
    }

    public function handle(AcceptAnswer $accept, ComplaintNews $news, SettingsService $settings, Clock $clock): void
    {
        $now = $clock->now();
        $this->tell('late_told_at', $now, $now, fn (Complaint $late) => $news->toAdmins($late, ComplaintNews::LATE));
        $this->tell('soon_told_at', $now->addDay(), $now, fn (Complaint $soon) => $news->toHandler($soon, ComplaintNews::SOON));
        $quiet = Complaint::query()->where('status', 'resolved')->where('resolved_at', '<=', $now->subDays($settings->int('complaints.reopen_days')))->orderBy('resolved_at')->limit(self::AT_ONCE)->pluck('id');
        foreach ($quiet as $id) {
            rescue(fn (): bool => $accept->quiet((string) $id));
        }
    }

    /**
     * @param  'soon_told_at'|'late_told_at'  $mark
     * @param  Closure(Complaint): void  $say
     */
    private function tell(string $mark, CarbonImmutable $dueBefore, CarbonImmutable $now, Closure $say): void
    {
        $ids = Complaint::query()->whereIn('status', ListComplaints::IN_WORK)->where('due_at', '<=', $dueBefore)->whereNull($mark)->whereNull('late_told_at')
            ->orderBy('due_at')->limit(self::AT_ONCE)->pluck('id');
        foreach ($ids as $id) {
            rescue(fn () => DB::transaction(function () use ($id, $mark, $now, $say): void {
                $case = Complaint::query()->whereKey($id)->whereIn('status', ListComplaints::IN_WORK)->whereNull($mark)->lockForUpdate()->first();
                if ($case !== null) {
                    $case->update([$mark => $now]);
                    $say($case);
                }
            }, 3));
        }
    }
}
