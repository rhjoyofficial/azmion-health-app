<?php

declare(strict_types=1);

namespace App\Modules\Admin\Actions\Incidents;

use App\Core\Audit\AuditLogger;
use App\Core\Database\StaleWrite;
use App\Core\Http\ETag;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Admin\Models\Incident;
use App\Modules\Admin\Models\IncidentEvent;
use App\Modules\Admin\Support\IncidentAlarm;
use App\Modules\Admin\Support\IncidentReaders;
use App\Modules\Admin\Support\IncidentSeverity;
use App\Modules\Admin\Support\PatientOfConsult;
use App\Modules\Admin\Support\ReviewRefused;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The steps of an incident (AD-29, plan-WP-24 decision 16): `reported`, `investigating`, `action_taken`, `closed`, and back only from the
 * end. Each step is one line in the history with its words sealed, and one line in the audit log without them. The database asks the same.
 */
final class MoveIncident
{
    public const int WORDS_MAX = 2000;

    public function __construct(private readonly IncidentReaders $readers, private readonly AuditLogger $audit, private readonly Clock $clock, private readonly IncidentAlarm $alarm) {}

    /** Nobody gives it to somebody else: one takes it. From a colleague only the medical lead or an admin does. */
    public function take(User $staff, string $id, ?string $version): void
    {
        $this->step($staff, $id, $version, 'incident.taken', null, function (Incident $incident) use ($staff): array {
            match (true) {
                ! in_array($incident->status, ['reported', 'investigating'], true), $incident->investigator_id === $staff->id => throw new ReviewRefused('incident_state'),
                $incident->investigator_id !== null && ! $this->readers->isLead($staff) => throw new ReviewRefused('incident_taken'),
                default => null,
            };

            return ['status' => 'investigating', 'investigator_id' => $staff->id];
        });
    }

    public function note(User $staff, string $id, ?string $version, string $note): void
    {
        $this->step($staff, $id, $version, 'incident.noted', $note, static fn (Incident $incident): array => $incident->status === 'closed' ? throw new ReviewRefused('incident_state') : []);
    }

    /** The finding of whoever looks into it. Its line keeps both words, so they are still there when it is found anew. */
    public function act(User $staff, string $id, ?string $version, string $cause, string $actions): void
    {
        $this->step($staff, $id, $version, 'incident.action_taken', "{$cause}\n\n{$actions}", static function (Incident $incident) use ($staff, $cause, $actions): array {
            match (true) {
                $incident->status !== 'investigating' => throw new ReviewRefused('incident_state'),
                $incident->investigator_id !== $staff->id => throw new ReviewRefused('incident_taken'),
                default => null,
            };

            return ['status' => 'action_taken', 'root_cause_enc' => $cause, 'actions_enc' => $actions];
        });
    }

    public function close(User $staff, string $id, ?string $version): void
    {
        $this->step($staff, $id, $version, 'incident.closed', null, fn (Incident $incident): array => $incident->status === 'action_taken'
            ? ['status' => 'closed', 'closed_at' => $this->clock->now()] : throw new ReviewRefused('incident_state'), isForLeads: true);
    }

    /** Whoever opens it again looks into it. */
    public function again(User $staff, string $id, ?string $version, string $why): void
    {
        $this->step($staff, $id, $version, 'incident.reopened', $why, static fn (Incident $incident): array => $incident->status === 'closed'
            ? ['status' => 'investigating', 'investigator_id' => $staff->id, 'closed_at' => null] : throw new ReviewRefused('incident_state'), isForLeads: true);
    }

    /** It turned out worse than it seemed, never less bad: whoever has it says so, or a lead. The line keeps the word before. */
    public function raise(User $staff, string $id, ?string $version, IncidentSeverity $to, string $why): void
    {
        $this->step($staff, $id, $version, 'incident.severity_raised', $why, fn (Incident $incident): array => match (true) {
            $incident->status === 'closed', ! in_array($to->value, IncidentSeverity::worseThan($incident->severity), true) => throw new ReviewRefused('incident_state'),
            $incident->investigator_id !== $staff->id && ! $this->readers->isLead($staff) => throw new ReviewRefused('incident_taken'),
            default => ['severity' => $to->value],
        }, isAboutPatient: true);
    }

    /**
     * @param  Closure(Incident): array<string, mixed>  $change  refuses, or says what is written
     *
     * @throws NotFoundHttpException not theirs to read
     * @throws AuthorizationException a step of the medical lead or an admin
     * @throws StaleWrite somebody was faster
     * @throws ReviewRefused incident_state, incident_taken, incident_erased (409)
     */
    private function step(User $staff, string $id, ?string $version, string $what, ?string $note, Closure $change, bool $isForLeads = false, bool $isAboutPatient = false): void
    {
        DB::transaction(function () use ($staff, $id, $version, $what, $note, $change, $isForLeads, $isAboutPatient): void {
            $incident = $this->readers->readable($staff)->whereKey($id)->first() ?? throw new NotFoundHttpException;
            if ($isForLeads && ! $this->readers->isLead($staff)) {
                throw new AuthorizationException;
            }
            if ($isAboutPatient && $incident->person_id !== null && PatientOfConsult::isPersonErased($incident->person_id)) {
                throw new ReviewRefused('incident_erased');
            }
            ETag::check('incidents', $incident->id, $version);
            $incident->refresh();
            [$from, $was] = [$incident->status, $incident->severity];
            $incident->fill($change($incident))->save();
            ETag::touch('incidents', $incident->id);
            $isWorse = $incident->severity !== $was;
            IncidentEvent::query()->create(['incident_id' => $incident->id, 'from_status' => $from, 'to_status' => $incident->status, 'by_user_id' => $staff->id, 'note_enc' => $note, 'at' => $this->clock->now(),
                ...($isWorse ? ['from_severity' => $was, 'to_severity' => $incident->severity] : [])]);
            $this->audit->audit($what, $incident, $isWorse ? ['severity' => $was] : [], ['number' => $incident->number, ...($isWorse ? ['severity' => $incident->severity] : [])]);
            if ($isWorse && ! in_array($was, IncidentSeverity::atOnce(), true)) {
                $this->alarm->tell($incident);
            }
        }, 3);
    }
}
