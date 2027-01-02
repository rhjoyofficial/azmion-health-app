<?php

declare(strict_types=1);

namespace App\Modules\AI\Support;

use App\Modules\AI\Enums\AiKind;
use App\Modules\AI\Work\TrackWork;
use App\Modules\Calls\Contracts\AiInCall;

/** The same questions TrackWork is asked before it gets the sound of a call, so the sign on the page never says more than what happens. */
final readonly class HearsCalls implements AiInCall
{
    public function __construct(private VisitReader $reader, private MayListen $listen, private MayAnswer $answer) {}

    public function hears(string $bookingId): bool
    {
        $about = $this->reader->about($bookingId);

        return $about !== null
            && $this->listen->no(TrackWork::SWITCH, $about) === null
            && $this->answer->no(AiKind::Track, $this->answer->vendor(AiKind::Track)) === null;
    }
}
