<?php

declare(strict_types=1);

namespace App\Modules\Calls\Support\LiveKit;

use Carbon\CarbonImmutable;

/**
 * The call server as our code sees it (plan-WP-16, "Files"): make and delete a room, look into it, change what a place may do, take
 * one out. Never called inside a database transaction: write what we want, commit, ask, write the answer.
 *
 * Each method throws CallServerAway when there was no answer. "I do not know this room" is an answer, never an exception.
 */
interface CallServer
{
    /** Makes the room, or finds it as it is: asked twice it is one room. */
    public function createRoom(string $room): void;

    /** The room is gone afterwards; one that was gone already is fine. */
    public function deleteRoom(string $room): void;

    /** Null: the server answers and does not know this room. */
    public function look(string $room): ?RoomView;

    /** Changes the rights of a place. False: nobody is in it now, so the next token or the next look has to give them. */
    public function allow(string $room, string $identity, CallRights $rights): bool;

    /** Takes a place out and makes every token it holds worthless (decision 5). Nobody in it: the tokens die all the same. */
    public function remove(string $room, string $identity): void;

    /** When this server was started: whoever joined before it counts as gone (decision 10). */
    public function startedAt(): CarbonImmutable;
}
