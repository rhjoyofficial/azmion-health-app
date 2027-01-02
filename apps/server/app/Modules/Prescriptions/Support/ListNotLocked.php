<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Support;

use RuntimeException;

/** The store took a list of seals and would give it up again before its day. */
final class ListNotLocked extends RuntimeException {}
