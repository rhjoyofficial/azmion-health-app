<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Backups;

use RuntimeException;

/** No moment was found in which nobody wrote: without one the counts belong to no exact place of the log. */
final class NoQuietMoment extends RuntimeException {}
