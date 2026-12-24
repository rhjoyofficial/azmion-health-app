<?php

declare(strict_types=1);

namespace App\Modules\Vault\Support;

use RuntimeException;

/** The database refers to files in a way FilesPointedAt does not know. Nothing may be deleted until its list is right again. */
final class UnknownFileReference extends RuntimeException {}
