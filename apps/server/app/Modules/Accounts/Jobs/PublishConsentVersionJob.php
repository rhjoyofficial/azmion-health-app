<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Jobs;

use App\Models\User;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * After a new version of a sign-up text is published (plan-WP-08 decision 25, FR-ACC-08): every patient account is asked
 * to read its consent again at the next request. In steps of 1,000, each its own statement, so no long lock; twice is
 * the same as once. Somebody who agreed in the meantime is flagged too, and the gate clears that at their next request.
 * A run that never happens is repaired by ConsentVersionCheckJob.
 */
final class PublishConsentVersionJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var list<int> seconds between the tries (spec/01 section 7) */
    public array $backoff = [60, 300, 900];

    private const int AT_ONCE = 1000;

    public function __construct(public readonly string $key) {}

    public function handle(): void
    {
        User::query()->toBase()->select('id')->where('account_kind', 'patient')->where('consent_check_due', false)
            ->chunkById(self::AT_ONCE, function ($rows): void {
                User::query()->toBase()->whereIn('id', $rows->pluck('id')->all())->update(['consent_check_due' => true]);
            });
    }
}
