<?php

declare(strict_types=1);

namespace App\Modules\Calls\Http\Controllers;

use App\Core\Settings\SettingsService;
use App\Modules\Calls\Actions\Invite\InviteToCall;
use App\Modules\Calls\Actions\Invite\TakeBackInvitation;
use App\Modules\Calls\Http\Requests\InviteToCallRequest;
use App\Modules\Calls\Http\Support\CallRequest;
use App\Modules\Calls\Models\CallInvite;
use App\Modules\Calls\Support\Invitations;
use App\Modules\Calls\Support\MayInvite;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Whom the patient or a manager asked into the call (CallInvitations in calls-pages.d.ts). Every answer is the whole list. */
final class InvitationsController
{
    public function __construct(private readonly Invitations $invitations, private readonly SettingsService $settings) {}

    public function index(Request $request): JsonResponse
    {
        $call = CallRequest::of($request);
        MayInvite::assert($call->role);

        return $this->answer($call->consult->id);
    }

    public function store(InviteToCallRequest $request, InviteToCall $invite): JsonResponse
    {
        $call = CallRequest::of($request);
        $invite->handle($call->user, $call->consult->id, $request->phone());

        return $this->answer($call->consult->id, 201);
    }

    public function destroy(Request $request, TakeBackInvitation $takeBack): JsonResponse
    {
        $call = CallRequest::of($request);
        $takeBack->handle($call->user, $call->consult->id, strtolower((string) $request->route('invitation')));

        return $this->answer($call->consult->id);
    }

    private function answer(string $consultId, int $status = 200): JsonResponse
    {
        return new JsonResponse([
            'invitations' => $this->invitations->of($consultId)->map(fn (CallInvite $one): array => [
                'id' => $one->id,
                'phone' => '*******'.$one->phone_last3,
                'state' => $this->invitations->state($one),
                'expiresAt' => $one->expires_at->toIso8601ZuluString(),
            ])->values()->all(),
            'codeMinutes' => $this->settings->int('calls.invite_code.expiry_minutes'),
        ], $status, ['Cache-Control' => 'no-store, private']);
    }
}
