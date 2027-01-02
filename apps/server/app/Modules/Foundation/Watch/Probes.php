<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Watch;

use App\Core\Health\HealthCheck;
use App\Core\Logging\ErrorText;
use Illuminate\Support\Str;
use Throwable;

/** Asks every service that is watched. As HealthReport, but it keeps the reason: this answer is for our own people. */
final readonly class Probes
{
    public const string DATABASE = 'database';

    /** @param  list<HealthCheck>  $checks */
    public function __construct(private array $checks) {}

    /** @return list<string> */
    public function names(): array
    {
        return array_map(fn (HealthCheck $check): string => $check->name(), $this->checks);
    }

    /**
     * The database first: without it nothing else can be judged, and nobody else is asked.
     *
     * @return array<string, Probe>
     */
    public function ask(): array
    {
        $answers = [];
        foreach ($this->checks as $check) {
            $answers[$check->name()] = $answer = self::one($check);
            if ($check->name() === self::DATABASE && $answer->fault !== null) {
                return $answers;
            }
        }

        return $answers;
    }

    private static function one(HealthCheck $check): Probe
    {
        $began = hrtime(true);
        $fault = null;
        try {
            $check->run();
        } catch (Throwable $e) {
            $fault = Str::limit(ErrorText::message($e), 300) ?: $e::class;
        }

        return new Probe($fault, (int) round((hrtime(true) - $began) / 1_000_000));
    }
}
