<?php

declare(strict_types=1);

namespace App\Modules\Calls\Http\Controllers;

use App\Core\Http\ListQuery;
use App\Core\Http\PublicUrl;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Http\Middleware\BindPerson;
use App\Modules\Accounts\Support\AccountPages;
use App\Modules\Accounts\Support\HiddenItemType;
use App\Modules\Accounts\Support\PrivacyFilter;
use App\Modules\Calls\Enums\EndReason;
use App\Modules\Calls\Models\CallSession;
use App\Modules\Calls\Models\Consult;
use App\Modules\Calls\Models\Recording;
use App\Modules\Foundation\Support\AuthPages;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * The recordings of a person (plan-WP-16, routes). `person:recordings` let the viewer in; a consult that the person hid from them, or
 * whose consent was taken back, is not in the list. The page of each recording asks MayWatch.
 */
final class RecordingListController
{
    public function __invoke(Request $request, PrivacyFilter $hidden, Clock $clock): Response
    {
        $person = BindPerson::person($request);
        /** @var User $user */
        $user = AccountPages::user($request);
        $consults = Consult::query()->where('person_id', $person->id)->whereNotNull('started_at')->whereNotIn('id', $hidden->hiddenIds($user, $person->id, HiddenItemType::Consult->value))
            ->whereIn('id', Recording::query()->whereIn('status', ['ready', 'partial'])->select('consult_id'))
            ->whereNotIn('id', CallSession::query()->where('end_reason', EndReason::ConsentWithdrawn->value)->select('consult_id'));
        $page = ListQuery::from($request)->defaultSort('-started_at')->cursor($consults);
        $ids = array_map(static fn (Consult $one): string => $one->id, $page->data);
        $until = Recording::query()->whereIn('consult_id', $ids)->get(['consult_id', 'patient_replay_until'])->keyBy('consult_id');
        $doctors = DB::table('doctors')->whereIn('id', array_values(array_filter(array_map(static fn (Consult $one): ?string => $one->doctor_id, $page->data))))->pluck('full_name', 'id');
        $now = $clock->now();

        return AuthPages::render('patient/recordings/index', [
            'recordings' => $page->through(static fn (Consult $one): array => [
                'consultId' => $one->id,
                'doctor' => (string) ($doctors[$one->doctor_id] ?? ''),
                'startedAt' => $one->started_at?->toIso8601String(),
                'watchUntil' => ($end = $until->get($one->id)?->patient_replay_until) !== null && $end->greaterThan($now) ? $end->toIso8601String() : null,
                'url' => PublicUrl::to("/app/people/{$person->id}/consults/{$one->id}/recording"),
            ])->toArray(),
        ])->toResponse($request);
    }
}
