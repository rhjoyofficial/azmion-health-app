<?php

declare(strict_types=1);

namespace App\Core\Reports;

use App\Models\User;
use Illuminate\Contracts\Container\Container;
use LogicException;

/** Every report a module gives, by its key and in the order they were given (plan-WP-24 decision 6). */
final class Reports
{
    /** @var array<string, Report>|null */
    private ?array $all = null;

    public function __construct(private readonly Container $app) {}

    public function get(string $key): ?Report
    {
        return $this->all()[$key] ?? null;
    }

    /** @return array<string, Report> those this person may see */
    public function of(User $user): array
    {
        return array_filter($this->all(), static fn (Report $report): bool => $report->sight($user) !== null);
    }

    /** @return array<string, Report> */
    public function all(): array
    {
        if ($this->all === null) {
            $this->all = [];
            foreach ($this->app->tagged(Report::TAG) as $report) {
                /** @var Report $report */
                isset($this->all[$report->key()]) && throw new LogicException("two reports are called {$report->key()}");
                $this->all[$report->key()] = $report;
            }
        }

        return $this->all;
    }
}
