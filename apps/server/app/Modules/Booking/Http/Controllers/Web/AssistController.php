<?php

declare(strict_types=1);

namespace App\Modules\Booking\Http\Controllers\Web;

use App\Core\Auth\Contracts\AccountDisplayName;
use App\Core\Http\PublicUrl;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Http\Middleware\BindPerson;
use App\Modules\Accounts\Support\PersonBasis;
use App\Modules\Accounts\Support\PersonNames;
use App\Modules\Booking\Actions\Assist\EndAssistSession;
use App\Modules\Booking\Models\AssistSession;
use App\Modules\Foundation\Http\AuthPages;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** The health worker who helps this person now, with the button that ends it (plan-WP-24 decision 22). */
final class AssistController
{
    public function show(Request $request, string $person, string $session, AccountDisplayName $names, PersonNames $people, Clock $clock): Response
    {
        $personId = BindPerson::person($request)->id;
        $row = AssistSession::query()->where('person_id', $personId)->find(strtolower($session)) ?? throw new NotFoundHttpException;
        $isOpen = $row->status === 'open' && $row->expires_at->greaterThan($clock->now());

        return AuthPages::render('patient/assist/show', [
            'helper' => $names->for(User::query()->findOrFail($row->health_worker_user_id)),
            'personName' => BindPerson::basis($request) === PersonBasis::Own ? null : $people->ofPerson($personId),
            'startedAt' => $row->created_at->toIso8601ZuluString(),
            'endsAt' => ($isOpen ? $row->expires_at : $row->closed_at ?? $row->expires_at)->toIso8601ZuluString(),
            'isOpen' => $isOpen,
            'endUrl' => $isOpen ? self::url($personId, $row->id).'/end' : null,
        ]);
    }

    public function end(Request $request, string $person, string $session, EndAssistSession $end): RedirectResponse
    {
        $personId = BindPerson::person($request)->id;
        $end->byPatient($personId, strtolower($session));

        return new RedirectResponse(PublicUrl::to(self::url($personId, strtolower($session))), 303);
    }

    private static function url(string $personId, string $sessionId): string
    {
        return "/app/people/{$personId}/assist/{$sessionId}";
    }
}
