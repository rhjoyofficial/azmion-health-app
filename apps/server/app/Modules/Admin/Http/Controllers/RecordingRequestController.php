<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Core\Http\ListQuery;
use App\Core\Http\PublicUrl;
use App\Core\Ui\Words;
use App\Models\User;
use App\Modules\Admin\Actions\Recordings\RecordingRequests;
use App\Modules\Admin\Models\RecordingRequest;
use App\Modules\Admin\Support\RecordingOffice;
use App\Modules\Calls\Contracts\WindowIsOver;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** Requests for a recording after its time (FR-ADM-05, plan-WP-16 decision 36): the patient's side asks, the office answers. */
final class RecordingRequestController
{
    private const string LIST = '/admin/recording-requests';

    /** From the page of the recording. Whoever does not stand on the patient's side, or can still watch, gets a 404. */
    public function ask(Request $request, string $person, string $consult, WindowIsOver $over, RecordingRequests $requests): JsonResponse
    {
        $asked = $request->validate(['reason' => ['bail', 'required', 'string', 'min:10', 'max:500']]);
        $user = self::actor($request);
        $recordingId = $over->recordingFor($user, strtolower($person), strtolower($consult)) ?? throw new NotFoundHttpException;
        $made = $requests->ask($user, $recordingId, trim($asked['reason']));

        return new JsonResponse(['status' => $made->status, 'askedAt' => $made->created_at->toIso8601String()], 201, ['Cache-Control' => 'private, no-store']);
    }

    public function index(Request $request): Response
    {
        $user = self::actor($request);
        [$mayDecide, $mayDeliver] = [$user->can(RecordingOffice::DECIDE), $user->can(RecordingOffice::DELIVER)];
        $page = ListQuery::from($request)->filters(['status' => 'status'])->defaultSort('-created_at')->pages(RecordingRequest::query());
        $consults = DB::table('recordings as r')->join('consults as c', 'c.id', '=', 'r.consult_id')->join('persons as p', 'p.id', '=', 'c.person_id')
            ->whereIn('r.id', array_map(static fn (RecordingRequest $one): string => $one->recording_id, $page->data))->get(['r.id', 'c.started_at', 'p.display_name'])->keyBy('id');
        $path = static fn (RecordingRequest $one, string $what): string => PublicUrl::to(self::LIST."/{$one->id}/{$what}");

        return Inertia::render('admin/recording-requests', [
            'requests' => $page->through(static fn (RecordingRequest $one): array => [
                'requestId' => $one->id,
                'patient' => (string) ($consults->get($one->recording_id)->display_name ?? ''),
                'consultAt' => ($at = $consults->get($one->recording_id)?->started_at) === null ? null : CarbonImmutable::parse($at)->toIso8601String(),
                'reason' => $one->reason_enc,
                'status' => $one->status,
                'askedAt' => $one->created_at->toIso8601String(),
                'answer' => $one->decision_reason,
                'decideUrl' => $mayDecide && $one->status === 'requested' && $one->requested_by !== $user->id ? $path($one, 'decide') : null,
                'deliverUrl' => $mayDeliver && $one->status === 'approved' && $one->requested_by !== $user->id ? $path($one, 'deliver') : null,
            ])->toArray(),
        ]);
    }

    public function decide(Request $request, string $recordingRequest, RecordingRequests $requests): RedirectResponse
    {
        $asked = $request->validate(['yes' => ['required', 'boolean'], 'reason' => ['bail', 'required', 'string', 'min:10', 'max:500']]);
        $requests->decide(self::actor($request), $recordingRequest, $request->boolean('yes'), trim($asked['reason']));

        return self::saved($request->boolean('yes') ? 'recording_office.requests.approved' : 'recording_office.requests.refused');
    }

    public function deliver(Request $request, string $recordingRequest, RecordingRequests $requests): RedirectResponse
    {
        $requests->deliver(self::actor($request), $recordingRequest);

        return self::saved('recording_office.requests.delivered');
    }

    private static function saved(string $toast): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => Words::get($toast)]);

        return new RedirectResponse(PublicUrl::to(self::LIST), 303);
    }

    private static function actor(Request $request): User
    {
        $user = $request->user();

        return $user instanceof User ? $user : abort(401);
    }
}
