<?php

declare(strict_types=1);

namespace App\Modules\Education\Support;

use App\Core\Settings\SettingsService;
use Closure;

/**
 * Which copies of a cover a page sends, for guests and for patients. Normally every copy, the largest as `url`; in low data the smallest
 * alone, and none when even that is too heavy. Null is the plain tile in the brand colour.
 *
 * @phpstan-type Picture array{url: string, copies: list<array{url: string, width: int}>}
 */
final class CoverPicture
{
    public function __construct(private readonly SettingsService $settings) {}

    /**
     * @param  list<array{width: int, bytes: int}>  $cover  small to large
     * @param  Closure(int): string  $address  the address of the copy of this width
     * @return Picture|null
     */
    public function of(array $cover, bool $lowData, Closure $address): ?array
    {
        if ($cover === []) {
            return null;
        }
        if ($lowData) {
            return $cover[0]['bytes'] <= $this->settings->int('low_data.image_max_kb') * 1024 ? ['url' => $address($cover[0]['width']), 'copies' => []] : null;
        }

        return [
            'url' => $address($cover[count($cover) - 1]['width']),
            'copies' => array_map(fn (array $copy): array => ['url' => $address($copy['width']), 'width' => $copy['width']], $cover),
        ];
    }
}
