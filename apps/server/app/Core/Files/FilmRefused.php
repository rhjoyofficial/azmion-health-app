<?php

declare(strict_types=1);

namespace App\Core\Files;

use RuntimeException;

/** FilmBoxes does not believe a film. The message is for us and says which rule; it holds nothing of the film. */
final class FilmRefused extends RuntimeException {}
