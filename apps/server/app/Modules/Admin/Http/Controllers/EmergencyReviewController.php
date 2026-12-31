<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Core\Http\ListQuery;
use App\Core\Http\PublicUrl;
use App\Core\Time\Clock;
use App\Core\Ui\Words;
use App\Models\User;
use App\Modules\Admin\Actions\Emergency\ReviewEmergencyAccess;
use App\Modules\Admin\Support\IncidentSeverity;
use App\Modules\Foundation\Support\EmergencyCase;
use App\Modules\Foundation\Support\EmergencyOutcome;
use App\Modules\Foundation\Support\EmergencyReviews;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** The emergency accesses that nobody has looked at yet (AD-30, plan-WP-19 decision 23). */
final class EmergencyReviewController
{
    /** The name of the patient and the reason are read here, so every row that is shown leaves a line; the own one shows neither. */
    public function index(Request $request, EmergencyReviews $reviews, Clock $clock): Response
    {
        $reader = self::actor($request);
        $page = $reviews->waiting(ListQuery::from($request));
        $isOwn = static fn (EmergencyCase $one): bool => $reviews->isOwn($reader, $one->userId);
        $shown = array_values(array_filter($page->data, static fn (EmergencyCase $one): bool => ! $isOwn($one)));
        $reviews->wereRead($shown);
        $seen = $reviews->seen($page->data);
        $lateBefore = $reviews->lateBefore();
        $doctors = DB::table('doctors')->whereIn('user_id', array_map(static fn (EmergencyCase $one): string => $one->userId, $page->data))->pluck('full_name', 'user_id');
        $patients = DB::table('persons')->whereIn('id', array_map(static fn (EmergencyCase $one): string => $one->personId, $shown))->whereNull('erased_at')->pluck('display_name', 'id');

        return Inertia::render('admin/emergency-access', [
            'accesses' => $page->through(static fn (EmergencyCase $one): array => [
                'accessId' => $one->id,
                'isOwn' => $isOwn($one),
                'doctor' => (string) ($doctors[$one->userId] ?? ''),
                'role' => $one->actorRole,
                'patient' => $isOwn($one) ? '' : (string) ($patients[$one->personId] ?? ''),
                'place' => $one->contextType,
                'reason' => $isOwn($one) ? '' : $one->reason,
                'openedAt' => $one->openedAt->toIso8601ZuluString(),
                'expiresAt' => $one->expiresAt->toIso8601ZuluString(),
                'isLate' => $one->openedAt->lessThanOrEqualTo($lateBefore),
                'seen' => $seen[$one->id],
                'reviewUrl' => $isOwn($one) || $one->expiresAt->greaterThan($clock->now()) ? null : PublicUrl::to(EmergencyReviews::LIST."/{$one->id}/review"),
            ])->toArray(),
            'severities' => array_column(IncidentSeverity::cases(), 'value'),
            'noteMin' => ReviewEmergencyAccess::NOTE_MIN,
            'noteMax' => ReviewEmergencyAccess::NOTE_MAX,
        ]);
    }

    public function store(Request $request, string $access, ReviewEmergencyAccess $review): RedirectResponse
    {
        $asked = $request->validate([
            'outcome' => ['bail', 'required', 'string', Rule::enum(EmergencyOutcome::class)],
            'severity' => ['bail', 'nullable', 'string', Rule::enum(IncidentSeverity::class)],
            'note' => ['bail', 'nullable', 'string', 'max:5000'],
        ]);
        $review->handle(self::actor($request), $access, EmergencyOutcome::from($asked['outcome']), $asked['note'] ?? null, isset($asked['severity']) ? IncidentSeverity::from($asked['severity']) : null);
        Inertia::flash('toast', ['type' => 'success', 'message' => Words::get('recording_office.emergency.saved')]);

        return new RedirectResponse(PublicUrl::to(EmergencyReviews::LIST), 303);
    }

    private static function actor(Request $request): User
    {
        $user = $request->user();

        return $user instanceof User ? $user : abort(401);
    }
}
