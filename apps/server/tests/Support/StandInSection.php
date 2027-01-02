<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\DataRights\ErasureContext;
use App\Core\DataRights\ErasureReport;
use App\Core\DataRights\ExportBundle;
use App\Core\DataRights\PersonDataSection;
use Closure;

/** A section of a copy of the data that gives what the test says, in the place of a real one. */
final readonly class StandInSection implements PersonDataSection
{
    /** @param  Closure(ExportBundle): void  $give */
    public function __construct(private string $key, private Closure $give) {}

    public function key(): string
    {
        return $this->key;
    }

    public function tables(): array
    {
        return ['person_allergies'];
    }

    public function export(string $personId, ExportBundle $bundle): void
    {
        ($this->give)($bundle);
    }

    public function erase(string $personId, ErasureContext $ctx): ErasureReport
    {
        return new ErasureReport;
    }
}
