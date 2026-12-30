<?php

declare(strict_types=1);

namespace App\Modules\Calls\Support\LiveKit;

/** One look into one room, as the call server answers it. */
final readonly class RoomView
{
    /** @param  list<PersonThere>  $people */
    public function __construct(public string $room, public array $people = []) {}

    public function find(string $identity): ?PersonThere
    {
        foreach ($this->people as $person) {
            if ($person->identity === $identity) {
                return $person;
            }
        }

        return null;
    }
}
