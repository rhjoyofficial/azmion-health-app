<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Actions\Patient;

use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Support\PersonBasis;
use App\Modules\Prescriptions\Models\PrescriptionChangeWatch;
use App\Modules\Prescriptions\Models\PrescriptionVersion;
use App\Modules\Prescriptions\Support\ShownPrescription;

/**
 * Somebody of the patient's side has the newest paper before them, so a change or a cancel has arrived (plan-WP-17 decision 26). The first
 * one who opens it is written down. Somebody it was only shared with does not count, and a doctor never comes this way: neither look says
 * that the patient knows, so our people still call.
 */
final readonly class MarkOpened
{
    public function __construct(private Clock $clock) {}

    public function handle(User $viewer, ShownPrescription $shown): void
    {
        if (count($shown->versions) < 2 && $shown->version->status === 'signed') {
            return;
        }
        if (! $shown->isNewest() || $shown->basis === PersonBasis::Shared) {
            return;
        }
        PrescriptionChangeWatch::query()->whereNull('opened_at')
            ->whereIn('version_id', PrescriptionVersion::query()->select('id')->where('prescription_id', $shown->prescription->id))
            ->update(['opened_at' => $this->clock->now(), 'opened_by' => $viewer->id, 'updated_at' => $this->clock->now()]);
    }
}
