<?php

declare(strict_types=1);

namespace App\Modules\Calls\Support\LiveKit;

use Carbon\CarbonImmutable;

/** One place the call server holds in a room. `identity` is the id of our `call_participants` row, of a job of the recorder, or a stranger's. */
final readonly class PersonThere
{
    public function __construct(
        public string $identity,
        public CarbonImmutable $joinedAt,
        public CallRights $rights,
        public bool $hidden = false,
        public bool $sendsSound = false,
        public bool $sendsPicture = false,
        /** @var list<TrackThere> */
        public array $tracks = [],
        /** It says it records; whether we asked for it, only our rows know. */
        public bool $isRecorder = false,
    ) {}

    /** The same rights as these? A right we never give counts too: `withPicture` says which sources the place has. */
    public function has(CallRights $rights): bool
    {
        return $this->rights == $rights;
    }
}
