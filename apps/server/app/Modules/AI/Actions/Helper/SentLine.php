<?php

declare(strict_types=1);

namespace App\Modules\AI\Actions\Helper;

/** What became of a line: in which talk it stands, and whether 999 belongs on the screen now. */
final readonly class SentLine
{
    /** @param  bool  $isKept  false: it warned of a danger and could not be stored */
    public function __construct(public string $talkId, public bool $isDanger, public bool $isKept = true) {}
}
