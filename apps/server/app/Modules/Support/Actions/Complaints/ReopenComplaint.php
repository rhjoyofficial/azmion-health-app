<?php

declare(strict_types=1);

namespace App\Modules\Support\Actions\Complaints;

use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Support\Models\Complaint;
use App\Modules\Support\Support\ComplaintHistory;
use App\Modules\Support\Support\ComplaintNews;
use App\Modules\Support\Support\OwnComplaint;
use App\Modules\Support\Support\SupportProblem;
use App\Modules\Support\Support\Urgent;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** "Not solved" (plan-WP-15 decision 27): back to work, with a new date. The third time an admin has to take it. */
final class ReopenComplaint
{
    public const int ADMIN_FROM = 3;

    public function __construct(
        private readonly OwnComplaint $own,
        private readonly FileComplaint $filing,
        private readonly ComplaintHistory $history,
        private readonly ComplaintNews $news,
        private readonly Urgent $urgent,
        private readonly SettingsService $settings,
        private readonly Clock $clock,
    ) {}

    /** Until when the person may say it; null: there is no answer to say it about. */
    public function until(Complaint $complaint): ?CarbonImmutable
    {
        return in_array($complaint->status, ['resolved', 'closed'], true) ? $complaint->resolved_at?->addDays($this->settings->int('complaints.reopen_days')) : null;
    }

    /**
     * @return bool a danger word was in it
     *
     * @throws SupportProblem
     */
    public function handle(User $person, string $id, string $words): bool
    {
        return DB::transaction(function () use ($person, $id, $words): bool {
            $complaint = $this->own->find($person, $id, toChange: true);
            $until = $this->until($complaint) ?? throw new SupportProblem('no_answer_yet', 409, 'body');
            $now = $this->clock->now();
            if ($now->gte($until)) {
                throw new SupportProblem('reopen_too_late', 409, 'body');
            }
            $alarm = $this->urgent->columns($words, $now);
            $this->history->step($complaint, $person->id, [
                'status' => 'investigating', 'reopened_count' => $complaint->reopened_count + 1, 'due_at' => $this->filing->dueFrom($now),
                'resolved_at' => null, 'closed_at' => null, 'soon_told_at' => null, 'late_told_at' => null, ...$alarm,
            ], $words, true);
            $complaint->reopened_count >= self::ADMIN_FROM ? $this->news->toAdmins($complaint, ComplaintNews::WAITING) : $this->news->toHandler($complaint, ComplaintNews::NEWS);
            if ($alarm !== []) {
                $this->news->danger($complaint);
                Urgent::ring();
            }

            return $alarm !== [];
        }, 3);
    }
}
