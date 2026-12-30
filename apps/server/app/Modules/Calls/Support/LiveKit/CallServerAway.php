<?php

declare(strict_types=1);

namespace App\Modules\Calls\Support\LiveKit;

use RuntimeException;

/** The call server did not answer, or not with what we asked for. Nobody knows what it holds now: nothing may be concluded from it. */
final class CallServerAway extends RuntimeException {}
