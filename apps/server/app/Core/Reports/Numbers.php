<?php

declare(strict_types=1);

namespace App\Core\Reports;

use Illuminate\Contracts\Container\Container;
use LogicException;

/** All numbers the modules have given. */
final readonly class Numbers
{
    public function __construct(private Container $app) {}

    /** @return array<string, Number> by key */
    public function all(): array
    {
        $numbers = [];
        foreach ($this->app->tagged(Number::TAG) as $number) {
            /** @var Number $number */
            $numbers[$number->key()] = $number;
        }

        return $numbers;
    }

    public function get(string $key): Number
    {
        return $this->all()[$key] ?? throw new LogicException("no module gives the number {$key}");
    }
}
