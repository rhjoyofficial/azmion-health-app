<?php

declare(strict_types=1);

namespace App\Core\Files\Events;

use App\Core\Files\Scan\ScanState;
use Illuminate\Foundation\Events\Dispatchable;

/** The scanner has spoken: clean or refused. Told after the commit. */
final readonly class FileScanned
{
    use Dispatchable;

    /** @param  bool  $isFirst  false: the file was clean before and was asked for long after */
    public function __construct(public string $fileId, public ScanState $state, public bool $isFirst) {}
}
