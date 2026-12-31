<?php

declare(strict_types=1);

namespace App\Core\DataRights\Retention;

use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * The time of one run: the setting, its value when the run began and that moment. A run keeps them to its end, so that what it counted
 * and what it takes are the same rows, also when somebody changes the setting meanwhile. The name of the setting says days or years.
 */
final readonly class RetentionTerm
{
    public CarbonImmutable $before;

    /** The day a row that begins now comes due. */
    public CarbonImmutable $until;

    public function __construct(public string $setting, public int $value, public CarbonImmutable $now)
    {
        if (preg_match('/[._](days|years)(_|\z)/', $setting) !== 1) {
            throw new InvalidArgumentException("the name of {$setting} says neither days nor years");
        }
        [$this->before, $this->until] = self::isInDays($setting)
            ? [$now->subDays($value), $now->addDays($value)]
            : [$now->subYearsNoOverflow($value), $now->addYearsNoOverflow($value)];
    }

    public static function isInDays(string $setting): bool
    {
        return preg_match('/[._]days(_|\z)/', $setting) === 1;
    }

    /** What is older than this may go; for a comparison in SQL. */
    public function beforeSql(): string
    {
        return $this->before->format('Y-m-d H:i:s.uP');
    }
}
