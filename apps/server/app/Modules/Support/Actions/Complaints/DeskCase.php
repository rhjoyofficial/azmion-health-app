<?php

declare(strict_types=1);

namespace App\Modules\Support\Actions\Complaints;

use App\Models\User;
use App\Modules\Support\Models\Complaint;
use App\Modules\Support\Support\ComplaintReaders;
use App\Modules\Support\Support\SupportProblem;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** One complaint for one of ours, with the question of decision 30 asked again at that moment. Every no is the 404 of an id that does not exist. */
final class DeskCase
{
    public function __construct(private readonly ComplaintReaders $readers) {}

    public function find(User $staff, string $id): Complaint
    {
        return $this->readers->readable($staff)->whereKey($id)->first() ?? throw new NotFoundHttpException;
    }

    /** Inside the transaction of the caller: locked first, asked after, so a change of a colleague at this moment counts. */
    public function lock(User $staff, string $id): Complaint
    {
        $complaint = Complaint::query()->whereKey($id)->lockForUpdate()->first();
        if ($complaint === null || ! $this->readers->readable($staff)->whereKey($id)->exists()) {
            throw new NotFoundHttpException;
        }

        return $complaint;
    }

    /**
     * For a step that only whoever has taken the case may do.
     *
     * @throws SupportProblem
     */
    public function handled(User $staff, string $id): Complaint
    {
        $complaint = $this->lock($staff, $id);
        self::notEnded($complaint);
        if ($complaint->assigned_to !== $staff->id) {
            throw new SupportProblem('take_first');
        }
        $this->mayTake($staff, $complaint);

        return $complaint;
    }

    /** @throws SupportProblem */
    public static function notEnded(Complaint $complaint): void
    {
        if (in_array($complaint->status, ['resolved', 'closed'], true)) {
            throw new SupportProblem('complaint_ended');
        }
    }

    /**
     * Reopened for the third time: an admin.
     *
     * @throws SupportProblem
     */
    public function mayTake(User $staff, Complaint $complaint): void
    {
        if ($complaint->reopened_count >= ReopenComplaint::ADMIN_FROM && ! $this->readers->holds($staff, 'ADM')) {
            throw new SupportProblem('admin_takes');
        }
    }
}
