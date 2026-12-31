<?php

declare(strict_types=1);

namespace App\Modules\AI\Support;

/** How far the hearing of a call is (TalkProgress). */
final readonly class TalkNow
{
    /** Everything that can be heard is heard. */
    public const string HEARD = 'heard';

    /**
     * @param  'not_recorded'|'running'|'hearing'|'heard'  $state
     * @param  int  $missingMs  how much of the talk nobody could hear; only when it is heard
     * @param  list<string>  $unasked  pieces that lie there and that no task was made for
     */
    public function __construct(public string $state, public int $missingMs = 0, public array $unasked = []) {}
}
