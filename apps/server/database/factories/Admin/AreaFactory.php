<?php

declare(strict_types=1);

namespace Database\Factories\Admin;

use App\Modules\Admin\Models\Area;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Default: an upazila, with its district, division and country made for it (each level's parent is exactly one level
 * up, as the database requires). `->level('district')` and the like make an area of another level, parents included.
 * Codes are random test codes, never BBS codes (the reference seeder writes those).
 *
 * @extends Factory<Area>
 */
final class AreaFactory extends Factory
{
    protected $model = Area::class;

    /** spec/02 areas.level, top down. */
    public const array LEVELS = ['country', 'division', 'district', 'upazila', 'union'];

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'level' => 'upazila',
            'parent_id' => fn (array $attributes): ?string => self::parentFor((string) $attributes['level']),
            'code' => 'T-'.Str::upper(Str::random(12)),
            'name_en' => 'Sample area',
            'name_bn' => 'নমুনা এলাকা',
            'in_coverage' => false,
            'sort' => 1,
        ];
    }

    public function level(string $level): self
    {
        return $this->state(['level' => $level]);
    }

    public function covered(): self
    {
        return $this->state(['in_coverage' => true]);
    }

    /** A new parent one level above $level (null for a country). */
    private static function parentFor(string $level): ?string
    {
        $index = array_search($level, self::LEVELS, true);
        if ($index === false || $index === 0) {
            return null;
        }

        return Area::factory()->level(self::LEVELS[$index - 1])->create()->id;
    }
}
