<?php

declare(strict_types=1);

namespace App\Core\Files;

use App\Core\Files\Scan\ScanState;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * The scanner has not found this file clean, so it is not handed out (plan-WP-25 decision 25). A page asks FileStore::stateOf() first and says
 * it in words; who comes by an older link gets 409.
 */
final class FileNotChecked extends ConflictHttpException
{
    public function __construct(public readonly ScanState $state, string $fileId)
    {
        parent::__construct($state === ScanState::Refused ? "File {$fileId} was refused by the scanner." : "File {$fileId} is still being checked.");
    }
}
