<?php

declare(strict_types=1);

/*
 * One picture through ImageVariants in a process of its own, so a test can give that process any memory_limit and
 * see how it ends (ImageVariantsTest). Running out of memory is a fatal error no test can catch in its own process.
 *
 *   php -d memory_limit=64M variants-under-limit.php <file> <width>,<width>,...
 *
 * <file> is a picture ImageReencoder wrote (a JPEG or a PNG). Prints "READY <bytes held>" once the file is in memory,
 * then one line: "copies:<width>,<width>,... peak=<bytes>" with the widths that were made ("copies:" when none was).
 * The peak is PHP's own, counted from the moment the file was held. A process that dies prints no second line and
 * exits with 255.
 */

use App\Core\Files\ImageVariants;
use App\Core\Files\ReencodedImage;

require __DIR__.'/../../../vendor/autoload.php';

// Every class of the folder is loaded before the count starts: from READY on, only the copies themselves allocate.
foreach ((array) glob(__DIR__.'/../../../app/Core/Files/*.php') as $class) {
    class_exists('App\\Core\\Files\\'.basename((string) $class, '.php'));
}

$bytes = (string) file_get_contents($argv[1]);
$widths = array_map(intval(...), explode(',', $argv[2]));
$info = getimagesizefromstring($bytes);
if ($info === false) {
    fwrite(STDERR, "not a picture\n");
    exit(2);
}
$image = new ReencodedImage($bytes, $info['mime'], $info[0], $info[1]);
$variants = new ImageVariants;
memory_reset_peak_usage();
$held = memory_get_usage();
echo 'READY ', $held, "\n";

$made = array_map(fn ($copy): int => $copy->width, $variants->make($image, $widths));

echo 'copies:', implode(',', $made), ' peak=', memory_get_peak_usage() - $held, "\n";
