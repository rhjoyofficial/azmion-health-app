<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Core\Http\PublicUrl;
use App\Core\Ui\Words;
use App\Models\User;
use App\Modules\Admin\Actions\Incidents\ReportIncident;
use App\Modules\Admin\Models\Incident;
use App\Modules\Admin\Models\IncidentEvent;
use App\Modules\Admin\Support\IncidentKind;
use App\Modules\Admin\Support\IncidentSeverity;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** "Something went wrong" (DC-20, plan-WP-19 decision 26): one form on the console and in the admin panel. The answer is the number, and nothing of the incident comes back. */
final class IncidentReportController
{
    private const int OWN = 20;

    public function console(Request $request, ReportIncident $report): Response
    {
        return self::form($request, $report, 'console/incidents/new');
    }

    public function admin(Request $request, ReportIncident $report): Response
    {
        return self::form($request, $report, 'admin/incidents/new');
    }

    public function store(Request $request, ReportIncident $report): RedirectResponse
    {
        $asked = $request->validate([
            'kind' => ['bail', 'required', 'string', Rule::enum(IncidentKind::class)],
            'severity' => ['bail', 'required', 'string', Rule::enum(IncidentSeverity::class)],
            'words' => ['bail', 'required', 'string', 'max:5000'],
            'consult_id' => ['bail', 'nullable', 'string', 'uuid'],
        ]);
        $incident = $report->handle(self::actor($request), IncidentKind::from($asked['kind']), IncidentSeverity::from($asked['severity']), $asked['words'], $asked['consult_id'] ?? null);
        Inertia::flash('toast', ['type' => 'success', 'message' => Words::get('incident.saved', ['number' => $incident->number])]);

        return new RedirectResponse(PublicUrl::to($request->is('admin/*') ? '/admin/incidents/new' : '/console/incidents/new'), 303);
    }

    private static function form(Request $request, ReportIncident $report, string $page): Response
    {
        $asked = $request->validate(['consult' => ['bail', 'nullable', 'string', 'max:64']]);

        return Inertia::render($page, [
            // 404 for a consult that is not theirs to name.
            'consultId' => isset($asked['consult']) ? $report->consult(self::actor($request), $asked['consult'])->id : null,
            'kinds' => array_column(IncidentKind::cases(), 'value'),
            'severities' => array_column(IncidentSeverity::cases(), 'value'),
            'wordsMin' => ReportIncident::WORDS_MIN,
            'wordsMax' => ReportIncident::WORDS_MAX,
            'saveUrl' => PublicUrl::to('/'.dirname($page)),
            // Whoever wrote one may read their own words again, and nothing of the inquiry (plan-WP-24 decision 15).
            'reports' => Incident::query()->where('reported_by', self::actor($request)->id)->orderByDesc('created_at')->orderByDesc('id')->limit(self::OWN)
                ->select('incidents.*')->selectSub(IncidentEvent::query()->select('from_severity')->whereColumn('incident_id', 'incidents.id')->whereNotNull('from_severity')->orderBy('seq')->limit(1), 'seemed')->get()->map(static fn (Incident $one): array => [
                    'number' => $one->number, 'kind' => $one->category, 'severity' => $one->seemed ?? $one->severity, 'createdAt' => $one->created_at->toIso8601ZuluString(), 'words' => $one->description_enc,
                ])->all(),
        ]);
    }

    private static function actor(Request $request): User
    {
        $user = $request->user();

        return $user instanceof User ? $user : abort(401);
    }
}
