<?php

declare(strict_types=1);

namespace App\Modules\Admin\Listeners;

use App\Models\User;
use App\Modules\Admin\Actions\Incidents\ReportIncident;
use App\Modules\Admin\Models\Incident;
use App\Modules\Admin\Support\IncidentKind;
use App\Modules\Admin\Support\IncidentSeverity;
use App\Modules\Support\Events\ComplaintBecameIncident;
use Illuminate\Support\Facades\DB;

/** A complaint that is handed over becomes one incident, in the same transaction (plan-WP-24 decision 15). A second try keeps the first. */
final readonly class MakeIncidentOfComplaint
{
    public function __construct(private ReportIncident $report) {}

    public function handle(ComplaintBecameIncident $handed): void
    {
        $complaint = DB::table('complaints')->where('id', $handed->complaintId)->lockForUpdate()->first(['id', 'person_id', 'booking_id', 'consult_id']);
        if ($complaint === null || Incident::query()->where('complaint_id', $complaint->id)->exists()) {
            return;
        }
        $consultId = $complaint->consult_id ?? ($complaint->booking_id === null ? null : DB::table('consults')->where('booking_id', $complaint->booking_id)->value('id'));

        $this->report->ofComplaint(User::query()->findOrFail($handed->byUserId), IncidentKind::from($handed->kind), IncidentSeverity::from($handed->severity), $handed->words, $complaint->id, $consultId, $complaint->person_id);
    }
}
