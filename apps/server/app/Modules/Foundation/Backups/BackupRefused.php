<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Backups;

use RuntimeException;

/** The book of the copies does not take this step; its words are for whoever reads the output of the nightly program. */
final class BackupRefused extends RuntimeException {}
