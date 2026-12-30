<?php

declare(strict_types=1);

namespace App\Modules\Calls\Http\Controllers;

use App\Modules\Calls\Actions\Chat\ReadMessages;
use App\Modules\Calls\Actions\Chat\WriteMessage;
use App\Modules\Calls\Http\Requests\WriteMessageRequest;
use App\Modules\Calls\Http\Support\CallRequest;
use App\Modules\Calls\Http\Support\Senders;
use App\Modules\Calls\Http\Support\TakenOver;
use App\Modules\Calls\Models\CallMessage;
use App\Modules\Calls\Support\BesideTheCall;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/** The lines beside a call, for the patient's side, a guest and the doctor (CallMessages in calls-pages.d.ts). Always JSON, never kept. */
final class MessagesController
{
    private const array NOT_KEPT = ['Cache-Control' => 'no-store, private'];

    public function __construct(private readonly Senders $senders) {}

    public function index(Request $request, ReadMessages $read, BesideTheCall $beside, TakenOver $over): JsonResponse
    {
        $call = CallRequest::of($request);
        $request->validate(['after' => ['bail', 'nullable', 'string', 'uuid']]);
        [$lines, $hasMore] = $read->handle($call->user, $call->consult, $call->role, $request->filled('after') ? strtolower($request->string('after')->toString()) : null);

        return new JsonResponse([
            'messages' => $this->rows($lines, $call->user->id),
            'isOpen' => $beside->isOpen($call->consult, $call->role),
            'hasMore' => $hasMore,
            'takenOver' => $over->of($call->user, $call->consult, $call->role),
        ], 200, self::NOT_KEPT);
    }

    public function store(WriteMessageRequest $request, WriteMessage $write): JsonResponse
    {
        $call = CallRequest::of($request);
        $line = $write->handle($call->user, $call->consult->id, $request->body());

        return new JsonResponse($this->rows(new Collection([$line]), $call->user->id)[0], 201, self::NOT_KEPT);
    }

    /**
     * @param  Collection<int, CallMessage>  $lines
     * @return list<array<string, mixed>>
     */
    private function rows(Collection $lines, string $userId): array
    {
        $senders = $this->senders->of($lines->pluck('sender_user_id')->all());

        return array_values($lines->map(static fn (CallMessage $line): array => [
            'id' => $line->id,
            'body' => (string) $line->body_enc,
            ...$senders[$line->sender_user_id],
            'isMe' => $line->sender_user_id === $userId,
            'sentAt' => $line->sent_at->toIso8601ZuluString(),
        ])->all());
    }
}
