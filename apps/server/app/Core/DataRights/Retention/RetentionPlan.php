<?php

declare(strict_types=1);

namespace App\Core\DataRights\Retention;

use App\Core\Settings\SettingsService;
use Carbon\CarbonImmutable;

/** Reads database/data/retention-plan.php: which retention setting a job of its own answers, and which waits because nothing is old enough. */
final class RetentionPlan
{
    /** @var array{jobs: array<string, string>, made_with: array<string, array<string, string>>, not_yet: array<string, string>}|null */
    private ?array $data = null;

    public function __construct(private readonly SettingsService $settings) {}

    /** @return array<string, string> setting => class of the job, or name of the command */
    public function jobs(): array
    {
        return $this->data()['jobs'];
    }

    /** @return array<string, string> what this job is made with */
    public function madeWith(string $job): array
    {
        return $this->data()['made_with'][$job] ?? [];
    }

    /** @return array<string, array{what: string, first: CarbonImmutable}> setting => what waits, and the day its first row can come due */
    public function notYet(): array
    {
        $lines = [];
        foreach ($this->data()['not_yet'] as $setting => $what) {
            $lines[$setting] = ['what' => $what, 'first' => $this->first($setting)];
        }

        return $lines;
    }

    /**
     * What has to be built soon: a year before its day, or half of its time when that is shorter.
     *
     * @return list<string> settings
     */
    public function comesDue(CarbonImmutable $now): array
    {
        $due = [];
        foreach ($this->notYet() as $setting => $line) {
            $half = (int) ($this->start()->diffInDays($line['first']) / 2);
            if ($now->greaterThanOrEqualTo($line['first']->subYear()->max($line['first']->subDays($half)))) {
                $due[] = $setting;
            }
        }

        return $due;
    }

    /** No row is older than the first month of the product. */
    private function start(): CarbonImmutable
    {
        return CarbonImmutable::parse(config()->string('core.partitions.first_month').'-01', 'UTC');
    }

    private function first(string $setting): CarbonImmutable
    {
        return (new RetentionTerm($setting, $this->settings->int($setting), $this->start()))->until;
    }

    /** @return array{jobs: array<string, string>, made_with: array<string, array<string, string>>, not_yet: array<string, string>} */
    private function data(): array
    {
        return $this->data ??= require database_path('data/retention-plan.php');
    }
}
