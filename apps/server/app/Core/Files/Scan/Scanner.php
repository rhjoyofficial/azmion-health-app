<?php

declare(strict_types=1);

namespace App\Core\Files\Scan;

/** Looks for harmful content in a file. Only the workers reach it; never ask it in a request. */
interface Scanner
{
    /** @throws ScannerUnavailable */
    public function signatures(): Signatures;

    /**
     * @param  iterable<string>  $pieces  the plain bytes
     *
     * @throws ScannerUnavailable
     */
    public function scan(iterable $pieces): Verdict;
}
