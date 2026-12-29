<?php

declare(strict_types=1);

namespace App\Modules\Support\Actions\Complaints;

use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Support\Support\ComplaintHistory;
use App\Modules\Support\Support\ComplaintNews;
use App\Modules\Support\Support\OwnComplaint;
use App\Modules\Support\Support\SupportProblem;
use App\Modules\Support\Support\Urgent;
use Illuminate\Support\Facades\DB;

/** The person adds something to their complaint while we look into it. What was filed stays as it is; this is a line of its own. */
final class WriteToComplaint
{
    public function __construct(
        private readonly OwnComplaint $own,
        private readonly ComplaintHistory $history,
        private readonly ComplaintNews $news,
        private readonly Urgent $urgent,
        private readonly Clock $clock,
    ) {}

    /**
     * @return bool a danger word was in it
     *
     * @throws SupportProblem it has our answer already
     */
    public function handle(User $writer, string $id, string $words): bool
    {
        return DB::transaction(function () use ($writer, $id, $words): bool {
            $complaint = $this->own->find($writer, $id, toChange: true);
            if (in_array($complaint->status, ['resolved', 'closed'], true)) {
                throw new SupportProblem('complaint_answered', 409, 'body');
            }
            $alarm = $this->urgent->columns($words, $this->clock->now());
            $this->history->step($complaint, $writer->id, $alarm, $words, true);
            $this->news->toHandler($complaint, ComplaintNews::NEWS);
            if ($alarm !== []) {
                $this->news->danger($complaint);
                Urgent::ring();
            }

            return $alarm !== [];
        }, 3);
    }
}
