<?php

declare(strict_types=1);

namespace App\Modules\Calls\Http\Controllers\Console;

use App\Modules\Calls\Actions\Consent\AgreeByVoice;
use App\Modules\Calls\Actions\Consent\ConfirmSpokenConsent;
use App\Modules\Calls\Actions\Room\AnswerEnough;
use App\Modules\Calls\Actions\Room\BeginWithoutRecording;
use App\Modules\Calls\Actions\Room\CallAgain;
use App\Modules\Calls\Actions\Room\EndCall;
use App\Modules\Calls\Actions\Room\RingAgain;
use App\Modules\Calls\Actions\Room\StartCall;
use App\Modules\Calls\Actions\Room\TickPoint;
use App\Modules\Calls\Http\Support\CallRequest;
use App\Modules\Calls\Http\Support\CallState;
use App\Modules\Calls\Models\Consult;
use App\Modules\Calls\Support\CallChecklist;
use App\Modules\Calls\Support\MayEnter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** What only the doctor of the consult does. Each answer is the new state, so the page needs no second question. */
final class DoctorCallController
{
    public function __construct(private readonly CallState $state, private readonly MayEnter $mayEnter) {}

    public function start(Request $request, StartCall $start): JsonResponse
    {
        $call = CallRequest::of($request);
        $start->handle($call->user, $call->consult->id);

        return $this->now($call);
    }

    /** The recorder does not work, and the doctor begins all the same (Question 2). */
    public function withoutRecording(Request $request, BeginWithoutRecording $begin): JsonResponse
    {
        $call = CallRequest::of($request);
        $begin->handle($call->user, $call->consult->id);

        return $this->now($call);
    }

    /** The three steps of a consent by voice (decision 24); a no ends the call, and everything goes back. */
    public function spokenConsent(Request $request, AgreeByVoice $agree, ConfirmSpokenConsent $confirm, EndCall $end): JsonResponse
    {
        $call = CallRequest::of($request);
        $request->validate(['step' => ['bail', 'required', 'string', Rule::in(['agreed', 'confirmed', 'refused'])]]);
        match ($request->string('step')->toString()) {
            'agreed' => $agree->handle($call->user, $call->consult->id),
            'confirmed' => $confirm->handle($call->user, $call->consult->id),
            default => $end->refusedByVoice($call->consult->id, $call->user),
        };

        return $this->now($call);
    }

    public function ring(Request $request, RingAgain $ring): JsonResponse
    {
        $call = CallRequest::of($request);
        $ring->handle($call->user, $call->consult->id);

        return $this->now($call);
    }

    /** Always allowed, whatever is still open (RT-24). */
    public function end(Request $request, EndCall $end): JsonResponse
    {
        $call = CallRequest::of($request);
        $end->byDoctor($call->consult->id, $call->user);

        return $this->now($call);
    }

    public function checklist(Request $request, TickPoint $tick): JsonResponse
    {
        $call = CallRequest::of($request);
        $request->validate(['key' => ['bail', 'required', 'string', Rule::in(CallChecklist::KEYS)], 'state' => ['bail', 'required', 'string', Rule::in(['open', 'done', 'not_applicable'])]]);
        /** @var 'open'|'done'|'not_applicable' $state */
        $state = $request->string('state')->toString();
        $tick->handle($call->user, $call->consult->id, $request->string('key')->toString(), $state);

        return $this->now($call);
    }

    /** 200 also when the clock has run out: the answer is kept beside the case, and `isInTime` says that the office decides. */
    public function enough(Request $request, AnswerEnough $answer): JsonResponse
    {
        $call = CallRequest::of($request);
        $request->validate(['is_enough' => ['bail', 'required', 'boolean'], 'note' => ['bail', 'nullable', 'string', 'max:500']]);
        $isInTime = $answer->byDoctor($call->user, $call->consult->id, $request->boolean('is_enough'), $request->string('note')->toString());

        return $this->now($call, ['isInTime' => $isInTime]);
    }

    public function callAgain(Request $request, CallAgain $again): JsonResponse
    {
        $call = CallRequest::of($request);
        $again->handle($call->user, $call->consult->id);

        return $this->now($call);
    }

    /** @param  array<string, mixed>  $also */
    private function now(CallRequest $call, array $also = []): JsonResponse
    {
        // Asked again after the write: what stands here is for the doctor of this moment.
        $consult = Consult::query()->findOrFail($call->consult->id);
        $state = $this->state->of($consult, $call->user->id, $this->mayEnter->assert($call->user, $consult));

        return new JsonResponse([...$also, 'state' => $state], 200, ['Cache-Control' => 'no-store, private']);
    }
}
