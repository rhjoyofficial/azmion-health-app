<?php

declare(strict_types=1);

namespace App\Modules\Vault\Http\Controllers\Console;

use App\Core\Http\ListQuery;
use App\Modules\Foundation\Support\EmergencyWindows;
use App\Modules\Vault\Actions\Alerts\AcknowledgeAlert;
use App\Modules\Vault\Actions\Alerts\CallAfterAlert;
use App\Modules\Vault\Actions\Alerts\ListDutyAlerts;
use App\Modules\Vault\Actions\Alerts\ShowAlertPhone;
use App\Modules\Vault\Actions\Alerts\ShowDutyAlert;
use App\Modules\Vault\Actions\Alerts\TakeOverAlert;
use App\Modules\Vault\Actions\Alerts\WriteAlertOutcome;
use App\Modules\Vault\Http\Requests\AlertOutcomeRequest;
use App\Modules\Vault\Http\Requests\TakeOverRequest;
use App\Modules\Vault\Http\Resources\AlertResource;
use App\Modules\Vault\Support\AlertDesk;
use App\Modules\Vault\Support\VaultPages;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** The critical value alerts before a doctor on duty (plan-WP-18 decisions 31 to 34 and 38). */
final class CriticalAlertsController
{
    private const string BASE = '/console/critical-alerts';

    public function __construct(private readonly AlertResource $resource) {}

    public function index(Request $request, ListDutyAlerts $list, AlertDesk $desk): Response
    {
        $doctor = VaultPages::user($request);
        $isOnDuty = $desk->seat($doctor) !== null;
        $isClosed = $request->query('tab') === 'closed';
        $page = $isOnDuty ? $list->handle($doctor, ListQuery::from($request), $isClosed) : null;
        $locale = app()->getLocale() === 'en' ? 'name_en' : 'name_bn';

        return VaultPages::console('critical-alerts/index', [
            'tab' => $isClosed ? 'closed' : 'open',
            'alerts' => array_map(fn (array $row): array => [
                'name' => $row[$locale], 'raisedAt' => $row['raised_at'], 'state' => $row['state'], 'secondsLeft' => $row['seconds_left'],
                'isNobodyTold' => $row['is_nobody_told'], 'url' => self::BASE."/{$row['id']}",
            ], $page === null ? [] : $this->resource->rows($page->data)),
            'nextUrl' => $page?->links['next'],
            // The menu leads here also a doctor whose shift is over: the page says why it is empty. With every fresh question too.
            'isOnDuty' => Inertia::always($isOnDuty),
        ]);
    }

    public function show(Request $request, ShowDutyAlert $show): Response
    {
        $shown = $show->handle(VaultPages::user($request), self::id($request));
        $detail = $this->resource->detail($shown);
        $url = self::BASE."/{$detail['id']}";

        return VaultPages::console('critical-alerts/show', [
            'state' => $detail['state'],
            'secondsLeft' => $detail['seconds_left'],
            'raisedAt' => $detail['raised_at'],
            'escalatedAt' => $detail['escalated_at'],
            'escalation' => $detail['escalation'],
            'isNobodyTold' => $detail['is_nobody_told'],
            'person' => $detail['person'],
            'value' => self::value($detail['value']),
            'latest' => $detail['latest'] === null ? null : self::value($detail['latest']),
            'limits' => $detail['limits'],
            'taken' => $detail['taken'],
            'holder' => $detail['holder'] === null ? null : ['id' => $detail['holder']['id'], 'name' => $detail['holder']['name'], 'isYou' => $detail['holder']['is_you']],
            'outcomes' => $detail['outcomes'],
            'acknowledgeUrl' => $detail['may_acknowledge'] ? "{$url}/acknowledge" : null,
            'takeOverUrl' => $detail['may_take_over'] ? "{$url}/take-over" : null,
            'outcomeUrl' => $detail['may_write_outcome'] ? "{$url}/outcome" : null,
            'numberUrl' => $detail['may_see_number'] ? "{$url}/phone" : null,
            'callUrl' => $shown->mayCall ? "{$url}/call" : null,
            // After its end the page is no longer theirs to open.
            'emergencyUrl' => EmergencyWindows::askUrl(VaultPages::user($request), 'critical_alert', $detail['id']),
            'backUrl' => self::BASE,
        ]);
    }

    public function acknowledge(Request $request, AcknowledgeAlert $take): RedirectResponse
    {
        $take->handle(VaultPages::user($request), self::id($request));

        return self::back($request);
    }

    public function takeOver(TakeOverRequest $request, TakeOverAlert $take): RedirectResponse
    {
        $take->handle(VaultPages::user($request), self::id($request), $request->seen());

        return self::back($request);
    }

    /** After the shift a finished alert is no longer theirs to open: the list says what is left. */
    public function outcome(AlertOutcomeRequest $request, WriteAlertOutcome $write): RedirectResponse
    {
        $write->handle(VaultPages::user($request), self::id($request), $request->outcome(), $request->note());

        return $request->outcome()->isFinal() ? redirect(self::BASE, 303) : self::back($request);
    }

    /** To the work on the consult: "Start" there rings the patient. */
    public function call(Request $request, CallAfterAlert $call): RedirectResponse
    {
        return redirect('/console/consults/'.$call->handle(VaultPages::user($request), self::id($request)).'/work', 303);
    }

    /** The number is only ever in this answer, never in the props of the page. */
    public function phone(Request $request, ShowAlertPhone $show): JsonResponse
    {
        $phone = AlertResource::phone($show->handle(VaultPages::user($request), self::id($request)));

        return new JsonResponse(['data' => ['number' => $phone['number'], 'whose' => $phone['whose'], 'isOwn' => $phone['is_own']]], headers: ['Cache-Control' => 'no-store, private']);
    }

    /**
     * @param  array<string, string|bool|null>  $value  ObservationResource::duty()
     * @return array<string, mixed>
     */
    private static function value(array $value): array
    {
        return [
            'name' => app()->getLocale() === 'en' ? $value['name_en'] : $value['name_bn'], 'number' => $value['number'], 'unit' => $value['unit'],
            'range' => $value['ref_low'] === null && $value['ref_high'] === null ? null : ['low' => $value['ref_low'], 'high' => $value['ref_high']],
            'observedAt' => $value['observed_at'], 'isFromReport' => $value['source'] === 'report', 'isReportWithdrawn' => $value['is_report_withdrawn'],
        ];
    }

    private static function id(Request $request): string
    {
        return strtolower((string) $request->route('alert'));
    }

    private static function back(Request $request): RedirectResponse
    {
        return redirect(self::BASE.'/'.self::id($request), 303);
    }
}
