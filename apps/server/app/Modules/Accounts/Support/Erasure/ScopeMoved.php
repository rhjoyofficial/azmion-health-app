<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support\Erasure;

use RuntimeException;

/** The families or the logins of a person changed between the read and the locks: roll back and take them once more. */
final class ScopeMoved extends RuntimeException {}
