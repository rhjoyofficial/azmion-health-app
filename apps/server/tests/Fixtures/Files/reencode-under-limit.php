<?php

declare(strict_types=1);

/*
 * One picture through ImageReencoder in a process of its own, so a test can give that process any memory_limit
 * and see how it ends (ImageReencoderMemoryTest). Running out of memory is a fatal error no test can catch in its
 * own process.
 *
 *   php -d memory_limit=64M reencode-under-limit.php <file> [<long side>]     with a long side: on white, made smaller
 *
 * Prints "READY <bytes held>" once the file is in memory, then one line: "ok <width>x<height> peak=<bytes>" or
 * "refused:<reason> peak=<bytes>". The peak is PHP's own, counted from the moment the file was held. A process
 * that dies prints no second line and exits with 255.
 */

use App\Core\Files\FileRefused;
use App\Core\Files\ImageLimits;
use App\Core\Files\ImageReencoder;

require __DIR__.'/../../../vendor/autoload.php';

// Every class of the folder is loaded before the count starts: from READY on, only the re-encode itself allocates.
foreach ((array) glob(__DIR__.'/../../../app/Core/Files/*.php') as $class) {
    class_exists('App\\Core\\Files\\'.basename((string) $class, '.php'));
}

$bytes = (string) file_get_contents($argv[1]);
$reencoder = new ImageReencoder;
$limits = isset($argv[2]) ? new ImageLimits(maxSide: (int) $argv[2], downscale: true, onWhite: true) : new ImageLimits(downscale: true);
memory_reset_peak_usage();
$held = memory_get_usage();
echo 'READY ', $held, "\n";

try {
    $image = $reencoder->reencode($bytes, $limits);
    $line = "ok {$image->width}x{$image->height}";
} catch (FileRefused $refused) {
    $line = 'refused:'.$refused->reason;
}

echo $line, ' peak=', memory_get_peak_usage() - $held, "\n";
