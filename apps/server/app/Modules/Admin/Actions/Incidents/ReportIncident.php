<?php

declare(strict_types=1);

namespace App\Modules\Admin\Actions\Incidents;

use App\Core\Audit\AuditLogger;
use App\Core\Phone\BdPhone;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Models\User;
use App\Modules\Admin\Models\Incident;
use App\Modules\Admin\Models\IncidentEvent;
use App\Modules\Admin\Support\IncidentAlarm;
use App\Modules\Admin\Support\IncidentKind;
use App\Modules\Admin\Support\IncidentSeverity;
use App\Modules\Admin\Support\PatientOfConsult;
use App\Modules\Admin\Support\ReviewRefused;
use App\Modules\Booking\Support\DutyPost;
use App\Modules\Calls\Support\ConsultState;
use App\Modules\Calls\Support\ConsultStates;
use App\Modules\Doctors\Support\ApprovedDoctor;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Somebody of the staff writes down that something went wrong with a patient's care (plan-WP-19 decision 26, FR-ADM-10): the same Action from
 * the console and the admin panel. It opens nothing for its writer (CasesOfRecordings). Looking into it is MoveIncident.
 */
final class ReportIncident
{
    public const string REPORT = 'admin.incidents.report';

    /** Whoever looks into incidents may name any consult; everybody else one of their own or of the shift they lead. */
    private const array NAMES_ANY = ['ML', 'ADM'];

    public const int WORDS_MIN = 20;

    public const int WORDS_MAX = 2000;

    public function __construct(
        private readonly ConsultStates $consults,
        private readonly DutyPost $duty,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
        private readonly IncidentAlarm $alarm,
    ) {}

    /**
     * @throws AuthorizationException without the key
     * @throws NotFoundHttpException a consult that is not theirs to name
     * @throws ReviewRefused incident_words, incident_phone (422), incident_erased (409)
     */
    public function handle(User $by, IncidentKind $kind, IncidentSeverity $severity, string $words, ?string $consultId): Incident
    {
        Gate::forUser($by)->authorize(self::REPORT);
        self::assertNoPhone($words, 'words');
        $consult = $consultId === null ? null : $this->consult($by, $consultId);

        return $this->write($by, $kind, $severity, $words, $consult?->id, $consult?->personId);
    }

    /**
     * About a patient without a consult, for a review that has asked itself whether this reader may know of them.
     *
     * @throws AuthorizationException without the key
     * @throws ReviewRefused incident_words, incident_phone (422), incident_erased (409)
     */
    public function ofEmergencyAccess(User $by, IncidentSeverity $severity, string $words, string $personId, string $accessId): Incident
    {
        Gate::forUser($by)->authorize(self::REPORT);
        self::assertNoPhone($words, 'note');

        return $this->write($by, IncidentKind::EmergencyAccess, $severity, $words, null, $personId, ['emergency_access_id' => $accessId]);
    }

    /**
     * A complaint that is handed over; the desk of the complaints has asked whose work it is.
     *
     * @throws AuthorizationException without the key
     * @throws ReviewRefused incident_words, incident_phone (422), incident_erased (409)
     */
    public function ofComplaint(User $by, IncidentKind $kind, IncidentSeverity $severity, string $words, string $complaintId, ?string $consultId, ?string $personId): Incident
    {
        Gate::forUser($by)->authorize(self::REPORT);

        // The patient of a consult is the one the consult names.
        return $this->write($by, $kind, $severity, $words, $consultId, $consultId === null ? $personId : DB::table('consults')->where('id', $consultId)->value('person_id'), ['complaint_id' => $complaintId]);
    }

    /** @param  array<string, string>  $from  the complaint or the emergency access it came from */
    private function write(User $by, IncidentKind $kind, IncidentSeverity $severity, string $words, ?string $consultId, ?string $personId, array $from = []): Incident
    {
        $words = trim($words);
        if (mb_strlen($words) < self::WORDS_MIN || mb_strlen($words) > self::WORDS_MAX) {
            throw new ReviewRefused('incident_words', 422, 'words');
        }

        return DB::transaction(function () use ($by, $kind, $severity, $words, $consultId, $personId, $from): Incident {
            if ($personId !== null && PatientOfConsult::isPersonErased($personId)) {
                throw new ReviewRefused('incident_erased', 409);
            }
            $now = $this->clock->now();
            $incident = Incident::query()->create([
                'number' => sprintf('IN-%s-%06d', DhakaTime::toDhaka($now)->format('Y'), (int) DB::scalar("SELECT nextval('incident_number_seq')")),
                'reported_by' => $by->id, 'consult_id' => $consultId, 'person_id' => $personId,
                'severity' => $severity->value, 'category' => $kind->value, 'description_enc' => $words, 'status' => 'reported', ...$from,
            ]);
            IncidentEvent::query()->create(['incident_id' => $incident->id, 'from_status' => null, 'to_status' => 'reported', 'by_user_id' => $by->id, 'at' => $now]);
            $this->audit->audit('incident.reported', $incident, [], ['number' => $incident->number, 'severity' => $severity->value, 'category' => $kind->value]);
            $this->alarm->tell($incident);

            return $incident;
        }, 3);
    }

    /**
     * Everybody who looks into an incident reads its words, and nobody can take a number out again. The words of a complaint are the patient's
     * own and are not asked here.
     *
     * @throws ReviewRefused incident_phone (422)
     */
    public static function assertNoPhone(string $words, string $field): void
    {
        if (BdPhone::isIn($words)) {
            throw new ReviewRefused('incident_phone', 422, $field);
        }
    }

    /** @throws NotFoundHttpException a consult that is not theirs to name */
    public function consult(User $by, string $consultId): ConsultState
    {
        $consult = Str::isUuid($consultId) ? $this->consults->find(strtolower($consultId)) : null;
        if ($consult === null || ! $this->mayName($by, $consult)) {
            throw new NotFoundHttpException;
        }

        return $consult;
    }

    private function mayName(User $by, ConsultState $consult): bool
    {
        if (DB::table('user_roles as h')->join('roles as r', 'r.id', '=', 'h.role_id')->where('h.user_id', $by->id)->whereNull('h.revoked_at')->whereIn('r.code', self::NAMES_ANY)->exists()) {
            return true;
        }
        $doctorId = ApprovedDoctor::idOf($by);
        if ($doctorId === null || $consult->doctorId === $doctorId) {
            return $doctorId !== null;
        }
        $seat = $consult->dutyShiftId === null ? null : $this->duty->of($doctorId);

        return $seat !== null && $seat['isSupervisor'] && $seat['shiftId'] === $consult->dutyShiftId;
    }
}
