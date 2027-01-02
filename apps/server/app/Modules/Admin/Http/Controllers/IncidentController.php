<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Core\Http\ETag;
use App\Core\Http\PublicUrl;
use App\Core\Ui\Words;
use App\Models\User;
use App\Modules\Admin\Actions\Incidents\ListIncidents;
use App\Modules\Admin\Actions\Incidents\MoveIncident;
use App\Modules\Admin\Actions\Incidents\ReportIncident;
use App\Modules\Admin\Actions\Incidents\ShowIncident;
use App\Modules\Admin\Support\IncidentSeverity;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** AD-29 in the admin panel and, for a supervisor, who has the login of a doctor, in the console. Who reads which is asked by the Actions. */
final class IncidentController
{
    public function index(Request $request, #[CurrentUser] User $staff, ListIncidents $incidents): Response
    {
        $base = self::base($request);

        return Inertia::render(self::surface($request).'/incidents/list', [
            'incidents' => $incidents->handle($staff, $request, $base)->toArray(),
            'severities' => array_column(IncidentSeverity::cases(), 'value'),
            'newUrl' => $staff->can(ReportIncident::REPORT) ? "{$base}/new" : null,
        ]);
    }

    public function show(Request $request, string $incident, #[CurrentUser] User $staff, ShowIncident $show): Response
    {
        return Inertia::render(self::surface($request).'/incidents/one', $show->handle($staff, strtolower($incident), self::base($request)));
    }

    public function take(Request $request, string $incident, #[CurrentUser] User $staff, MoveIncident $move): RedirectResponse
    {
        $move->take($staff, strtolower($incident), ETag::sent($request));

        return self::back($request, $incident, 'taken');
    }

    public function note(Request $request, string $incident, #[CurrentUser] User $staff, MoveIncident $move): RedirectResponse
    {
        $move->note($staff, strtolower($incident), ETag::sent($request), self::words($request, 'note')['note']);

        return self::back($request, $incident, 'noted');
    }

    public function action(Request $request, string $incident, #[CurrentUser] User $staff, MoveIncident $move): RedirectResponse
    {
        $asked = self::words($request, 'cause', 'actions');
        $move->act($staff, strtolower($incident), ETag::sent($request), $asked['cause'], $asked['actions']);

        return self::back($request, $incident, 'acted');
    }

    public function close(Request $request, string $incident, #[CurrentUser] User $staff, MoveIncident $move): RedirectResponse
    {
        $move->close($staff, strtolower($incident), ETag::sent($request));

        return self::back($request, $incident, 'closed');
    }

    public function again(Request $request, string $incident, #[CurrentUser] User $staff, MoveIncident $move): RedirectResponse
    {
        $move->again($staff, strtolower($incident), ETag::sent($request), self::words($request, 'note')['note']);

        return self::back($request, $incident, 'reopened');
    }

    public function raise(Request $request, string $incident, #[CurrentUser] User $staff, MoveIncident $move): RedirectResponse
    {
        $asked = $request->validate(['severity' => ['bail', 'required', 'string', Rule::enum(IncidentSeverity::class)],
            'note' => ['bail', 'required', 'string', 'min:'.ReportIncident::WORDS_MIN, 'max:'.MoveIncident::WORDS_MAX]]);
        ReportIncident::assertNoPhone($asked['note'], 'note');
        $move->raise($staff, strtolower($incident), ETag::sent($request), IncidentSeverity::from($asked['severity']), trim($asked['note']));

        return self::back($request, $incident, 'raised');
    }

    /** @return array<string, string> */
    private static function words(Request $request, string ...$fields): array
    {
        /** @var array<string, string> $asked */
        $asked = $request->validate(array_fill_keys($fields, ['bail', 'required', 'string', 'max:'.MoveIncident::WORDS_MAX]));

        foreach ($asked as $field => $words) {
            ReportIncident::assertNoPhone($words, $field);
        }

        return array_map(trim(...), $asked);
    }

    private static function back(Request $request, string $incident, string $toast): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => Words::get("incident_desk.toast.{$toast}")]);

        return new RedirectResponse(self::base($request).'/'.strtolower($incident), 303);
    }

    /** @return 'admin'|'console' */
    private static function surface(Request $request): string
    {
        return $request->is('console/*') ? 'console' : 'admin';
    }

    private static function base(Request $request): string
    {
        return PublicUrl::to('/'.self::surface($request).'/incidents');
    }
}
