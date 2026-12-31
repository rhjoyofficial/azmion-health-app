<?php

declare(strict_types=1);

namespace App\Modules\Calls\Support;

use RuntimeException;

/** The file that lies there is no sound and no picture of the recorder. The fault is in the file, not in our store or our keys: only this counts as refused. */
final class NotATrack extends RuntimeException {}
