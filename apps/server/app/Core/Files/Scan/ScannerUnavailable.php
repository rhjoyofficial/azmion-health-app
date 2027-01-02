<?php

declare(strict_types=1);

namespace App\Core\Files\Scan;

use RuntimeException;

/** The scanner is away, slow, has no signatures or too old ones, or said something we do not know. The file waits. */
final class ScannerUnavailable extends RuntimeException {}
