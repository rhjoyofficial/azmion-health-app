<?php

declare(strict_types=1);

namespace App\Modules\Support\Actions\Complaints;

use App\Core\Ids\SystemActor;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Support\Models\Complaint;
use App\Modules\Support\Support\ComplaintHistory;
use App\Modules\Support\Support\OwnComplaint;
use App\Modules\Support\Support\SupportProblem;
use Illuminate\Support\Facades\DB;

/** Our answer is good, or nobody says anything about it for `complaints.reopen_days` days (plan-WP-15 decision 27): the complaint ends. */
final class AcceptAnswer
{
    public function __construct(private readonly OwnComplaint $own, private readonly ComplaintHistory $history, private readonly SettingsService $settings, private readonly Clock $clock) {}

    /** @throws SupportProblem */
    public function handle(User $person, string $id): void
    {
        DB::transaction(function () use ($person, $id): void {
            $complaint = $this->own->find($person, $id, toChange: true);
            if ($complaint->status === 'closed') {
                return;
            }
            if ($complaint->status !== 'resolved') {
                throw new SupportProblem('no_answer_yet');
            }
            $this->history->step($complaint, $person->id, ['status' => 'closed', 'closed_at' => $this->clock->now()], null, true);
        }, 3);
    }

    /** Nobody has said "not solved". @return bool false: something came between */
    public function quiet(string $id): bool
    {
        return DB::transaction(function () use ($id): bool {
            $complaint = Complaint::query()->whereKey($id)->where('status', 'resolved')
                ->where('resolved_at', '<=', $this->clock->now()->subDays($this->settings->int('complaints.reopen_days')))->lockForUpdate()->first();
            if ($complaint === null) {
                return false;
            }
            $this->history->step($complaint, SystemActor::ID, ['status' => 'closed', 'closed_at' => $this->clock->now()], null, true);

            return true;
        }, 3);
    }
}
