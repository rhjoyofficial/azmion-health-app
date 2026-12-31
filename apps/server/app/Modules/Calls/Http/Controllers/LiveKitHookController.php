<?php

declare(strict_types=1);

namespace App\Modules\Calls\Http\Controllers;

use App\Modules\Calls\Jobs\LookAtRoomJob;
use App\Modules\Calls\Support\LiveKit\HookSignature;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The notices of the call server (plan-WP-16 decision 9): a doorbell, not a fact. Checked, not stored; it starts one look at the room it
 * names, and that look asks the call server itself. Old, twice, or in the wrong order: the tables end the same.
 */
final class LiveKitHookController
{
    private const array LEFT = ['participant_left', 'participant_connection_aborted'];

    /** Notices that can change what a look sees. The others are only answered. */
    private const array WORTH_A_LOOK = ['participant_joined', ...self::LEFT, 'track_published', 'track_unpublished', 'room_finished',
        'egress_started', 'egress_updated', 'egress_ended'];

    public function store(Request $request, HookSignature $signature): Response
    {
        $body = $request->getContent();
        if (! $signature->holds((string) $request->header('Authorization'), $body)) {
            return new Response('', 401);
        }
        $notice = json_decode($body, true);
        // A notice about a recording names its room in the job.
        $room = is_array($notice) ? ($notice['room']['name'] ?? $notice['egressInfo']['roomName'] ?? null) : null;
        if (is_string($room) && preg_match('/^c-[0-9a-f-]{36}-[0-9a-f]{16}$/', $room) === 1 && in_array($notice['event'] ?? null, self::WORTH_A_LOOK, true)) {
            LookAtRoomJob::dispatch($room, ...$this->whoLeft($notice));
        }

        return new Response('', 200);
    }

    /**
     * @param  array<array-key, mixed>  $notice
     * @return array{0: string|null, 1: int|null} whose place, and the milliseconds
     */
    private function whoLeft(array $notice): array
    {
        $place = $notice['participant']['identity'] ?? null;
        $seconds = $notice['createdAt'] ?? null;
        if (! in_array($notice['event'], self::LEFT, true) || ! is_string($place) || ! is_numeric($seconds)) {
            return [null, null];
        }

        return [$place, (int) $seconds * 1000];
    }
}
