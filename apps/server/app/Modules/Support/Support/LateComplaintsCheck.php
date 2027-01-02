<?php

declare(strict_types=1);

namespace App\Modules\Support\Support;

use App\Core\Health\HealthCheck;
use App\Core\Time\Clock;
use App\Modules\Support\Actions\Complaints\ListComplaints;
use App\Modules\Support\Models\Complaint;
use RuntimeException;

/** Red when a late complaint has nobody of ours left who may read it (plan-WP-15 decision 27): how many, without a number or a name. */
final class LateComplaintsCheck implements HealthCheck
{
    private const int MOST = 200;

    public function __construct(private readonly Clock $clock) {}

    public function name(): string
    {
        return 'late_complaints';
    }

    public function run(): void
    {
        $late = Complaint::query()->whereIn('status', ListComplaints::IN_WORK)->where('due_at', '<', $this->clock->now())->orderBy('due_at')->limit(self::MOST)->get();
        $alone = $late->filter(fn (Complaint $one): bool => ComplaintReaders::admins($one) === [])->count();
        if ($alone > 0) {
            throw new RuntimeException("{$alone} late complaints have no admin who may read them: name a second admin");
        }
    }
}
