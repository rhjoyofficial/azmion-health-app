<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Support;

use App\Core\Desk\DeskCount;
use App\Core\Desk\DeskLine;
use App\Core\Desk\DeskWork;
use App\Models\User;
use App\Modules\Doctors\Http\Support\Review\ApplicationQueue;

/** Doctors who applied and wait for an answer. */
final readonly class ApplicationsDesk implements DeskWork
{
    public function __construct(private DeskCount $count) {}

    public function linesFor(User $staff): array
    {
        return $staff->can('doctors.applications.decide')
            ? ['doctor_applications' => fn (): ?DeskLine => $this->count->since(ApplicationQueue::waiting(), 'submitted_at', '/admin/doctor-applications')] : [];
    }
}
