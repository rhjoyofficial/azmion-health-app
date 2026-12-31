<?php

declare(strict_types=1);

namespace App\Modules\Admin\Actions\Incidents;

use App\Core\Audit\AccessBasis;
use App\Core\Audit\AccessLogger;
use App\Core\Http\ETag;
use App\Models\User;
use App\Modules\Admin\Models\Incident;
use App\Modules\Admin\Models\IncidentEvent;
use App\Modules\Admin\Support\IncidentReaders;
use App\Modules\Admin\Support\IncidentSeverity;
use App\Modules\AI\Contracts\AidsOfCase;
use App\Modules\Calls\Contracts\RecordingOfComplaint;
use App\Modules\Calls\Enums\CaseKind;
use App\Modules\Support\Support\LoginNames;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** One incident (AD-29). Each reading leaves a line in the access log of the patient. There is no way from here to their record. */
final class ShowIncident
{
    private const int LINES = 200;

    public function __construct(private readonly IncidentReaders $readers, private readonly AccessLogger $access, private readonly RecordingOfComplaint $recordings, private readonly AidsOfCase $aids) {}

    /**
     * @return array<string, mixed> IncidentPage
     *
     * @throws NotFoundHttpException not theirs to read
     */
    public function handle(User $staff, string $id, string $base): array
    {
        $incident = $this->readers->readable($staff)->whereKey($id)->first() ?? throw new NotFoundHttpException;
        if ($incident->person_id !== null) {
            $this->access->log($incident->person_id, $incident, AccessBasis::StaffPermission);
        }
        $visit = DB::table('consults as c')->leftJoin('doctors as d', 'd.id', '=', 'c.doctor_id')->where('c.id', $incident->consult_id)->first(['c.started_at', 'd.full_name']);
        $events = $incident->events()->orderByDesc('seq')->limit(self::LINES)->get()->reverse()->values();
        $names = LoginNames::of([$incident->reported_by, $incident->investigator_id, ...$events->pluck('by_user_id')->all()]);
        $patient = $incident->person_id === null ? null : DB::table('persons')->where('id', $incident->person_id)->first(['display_name', 'erased_at']);
        $isMine = $incident->investigator_id === $staff->id;

        return [
            'number' => $incident->number,
            'kind' => $incident->category,
            'severity' => $incident->severity,
            'state' => $incident->status,
            'words' => $incident->description_enc,
            'cause' => $incident->root_cause_enc,
            'actions' => $incident->actions_enc,
            'createdAt' => $incident->created_at->toIso8601ZuluString(),
            'closedAt' => $incident->closed_at?->toIso8601ZuluString(),
            'reporter' => $names[$incident->reported_by] ?? null,
            'investigator' => $names[$incident->investigator_id] ?? null,
            'isMine' => $isMine,
            'isSelfClosed' => ListIncidents::selfClosed([$incident]) !== [],
            'patient' => $patient?->display_name,
            'doctor' => $visit?->full_name,
            'startedAt' => $visit?->started_at === null ? null : CarbonImmutable::parse($visit->started_at)->toIso8601ZuluString(),
            'complaintNumber' => $incident->complaint_id === null ? null : DB::table('complaints')->where('id', $incident->complaint_id)->value('number'),
            'events' => array_values($events->map(static fn (IncidentEvent $one): array => [
                'id' => $one->id, 'from' => $one->from_status, 'to' => $one->to_status, 'by' => $names[$one->by_user_id] ?? null, 'at' => $one->at->toIso8601ZuluString(), 'note' => $one->note_enc,
                'worse' => $one->to_severity === null ? null : ['from' => $one->from_severity, 'to' => $one->to_severity],
            ])->all()),
            'worse' => IncidentSeverity::worseThan($incident->severity),
            'caseId' => $incident->id,
            'recording' => $this->recordings->doorFor($staff, $incident->id, $incident->consult_id, null, CaseKind::Incident),
            'aidsUrl' => $this->aids->linkFor($staff, CaseKind::Incident, $incident->id, $incident->consult_id),
            'version' => ETag::of('incidents', $incident->id),
            'wordsMax' => MoveIncident::WORDS_MAX,
            'urls' => $this->urls($staff, $incident, $isMine, $patient?->erased_at !== null, "{$base}/{$incident->id}"),
            'listUrl' => $base,
        ];
    }

    /** @return array<string, string|null> the steps that are open to this reader now */
    private function urls(User $staff, Incident $incident, bool $isMine, bool $isErased, string $url): array
    {
        $isLead = $this->readers->isLead($staff);
        $may = [
            'take' => $incident->status === 'reported' || ($incident->status === 'investigating' && ! $isMine && ($isLead || $incident->investigator_id === null)),
            'note' => $incident->status !== 'closed',
            'action' => $incident->status === 'investigating' && $isMine,
            'close' => $incident->status === 'action_taken' && $isLead,
            'again' => $incident->status === 'closed' && $isLead,
            'raise' => $incident->status !== 'closed' && ! $isErased && ($isMine || $isLead) && IncidentSeverity::worseThan($incident->severity) !== [],
        ];
        $urls = [];
        foreach ($may as $step => $isOpen) {
            $urls[$step] = $isOpen ? "{$url}/{$step}" : null;
        }

        return $urls;
    }
}
