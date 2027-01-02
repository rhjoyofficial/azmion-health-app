<?php

declare(strict_types=1);

namespace App\Modules\Calls\Http\Controllers;

use App\Modules\Calls\Actions\Consent\TakeConsentBack;
use App\Modules\Calls\Actions\Room\AnswerRing;
use App\Modules\Calls\Actions\Room\AskToken;
use App\Modules\Calls\Actions\Room\Leave;
use App\Modules\Calls\Actions\Room\TellTried;
use App\Modules\Calls\Enums\TriedReason;
use App\Modules\Calls\Http\Support\CallRequest;
use App\Modules\Calls\Http\Support\CallState;
use App\Modules\Calls\Jobs\LookAtRoomJob;
use App\Modules\Calls\Models\CallSession;
use App\Modules\Calls\Models\Consult;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

/** What the page of a call asks while it stands: for both sides and for guests, always JSON, never kept anywhere. */
final class RoomController
{
    private const array NOT_KEPT = ['Cache-Control' => 'no-store, private'];

    public function token(Request $request, AskToken $ask): JsonResponse
    {
        $call = CallRequest::of($request);

        return new JsonResponse($ask->handle($call->user, $call->consult->id, $request->boolean('take_over'))->toArray(), 200, self::NOT_KEPT);
    }

    public function state(Request $request, CallState $state): JsonResponse
    {
        $call = CallRequest::of($request);

        return $this->stateOf($call, $state);
    }

    public function tried(Request $request, TellTried $tell): Response
    {
        $call = CallRequest::of($request);
        $request->validate(['reason' => ['bail', 'required', 'string', Rule::in(TriedReason::BROWSER)]]);
        $tell->handle($call->user, $call->consult->id, TriedReason::from($request->string('reason')->toString()));

        return $this->nothing();
    }

    /** "I am in", "I send now": the word is not believed, it only starts one look (decision 9). */
    public function published(Request $request): Response
    {
        $call = CallRequest::of($request);
        $room = CallSession::query()->where('consult_id', $call->consult->id)->whereNull('ended_at')
            ->whereHas('participants', fn ($mine) => $mine->where('user_id', $call->user->id))->value('livekit_room');
        if (is_string($room)) {
            LookAtRoomJob::dispatch($room);
        }

        return $this->nothing();
    }

    public function leave(Request $request, Leave $leave): Response
    {
        $call = CallRequest::of($request);
        $leave->handle($call->user, $call->consult->id);

        return $this->nothing();
    }

    /** "I take my consent back" while the call runs (decision 24): the patient's side, or the doctor who heard it. */
    public function takeConsentBack(Request $request, TakeConsentBack $take, CallState $state): JsonResponse
    {
        $call = CallRequest::of($request);
        $take->handle($call->user, $call->consult->id);

        // The shape of every write of a call page.
        return new JsonResponse(['state' => $state->of(Consult::query()->findOrFail($call->consult->id), $call->user->id, $call->role)], 200, self::NOT_KEPT);
    }

    public function answerRing(Request $request, AnswerRing $answer): Response
    {
        $call = CallRequest::of($request);
        $answer->handle($call->user, $call->consult->id, true);

        return $this->nothing();
    }

    public function declineRing(Request $request, AnswerRing $answer): Response
    {
        $call = CallRequest::of($request);
        $answer->handle($call->user, $call->consult->id, false);

        return $this->nothing();
    }

    private function stateOf(CallRequest $call, CallState $state): JsonResponse
    {
        return new JsonResponse($state->of(Consult::query()->findOrFail($call->consult->id), $call->user->id, $call->role), 200, self::NOT_KEPT);
    }

    private function nothing(): Response
    {
        return new Response('', 204, self::NOT_KEPT);
    }
}
