<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Documents;

use InvalidArgumentException;
use SimpleXMLElement;

/**
 * The drawings of resources/svg/rx as plain values, so that the sheet prints them like every other value. The page of the patient shows the
 * same files, so paper and phone have one set of pictures.
 */
final class RxDrawings
{
    public const array NAMES = ['sunrise', 'sun', 'moon', 'plate', 'clock'];

    /** @return array{circles: list<array{cx: string, cy: string, r: string}>, paths: list<string>} on a field of 48 to 48 */
    public static function shapes(string $name): array
    {
        if (! in_array($name, self::NAMES, true)) {
            throw new InvalidArgumentException("there is no drawing {$name}");
        }
        $svg = new SimpleXMLElement((string) file_get_contents(resource_path("svg/rx/{$name}.svg")), LIBXML_NONET);
        $circles = [];
        foreach ($svg->circle as $circle) {
            $circles[] = ['cx' => (string) $circle['cx'], 'cy' => (string) $circle['cy'], 'r' => (string) $circle['r']];
        }
        $paths = [];
        foreach ($svg->path as $path) {
            $paths[] = (string) $path['d'];
        }

        return ['circles' => $circles, 'paths' => $paths];
    }
}
