<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Console;

use RuntimeException;

/** A command by hand refuses, with the words for who typed it. Never a full number in them. */
final class NotDone extends RuntimeException {}
