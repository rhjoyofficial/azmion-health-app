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

    /**
     * Shown with three files made on the spot: it finds the harmless EICAR text, it says so when a file goes past its limits, and it lets a
     * good one through. Costs a second, so ScannerProof asks for it and not every file.
     *
     * @throws ScannerUnavailable
     */
    public function isSound(): bool;
}
