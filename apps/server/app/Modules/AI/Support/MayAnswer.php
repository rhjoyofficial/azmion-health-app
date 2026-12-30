<?php

declare(strict_types=1);

namespace App\Modules\AI\Support;

use App\Core\Settings\SettingsService;
use App\Modules\AI\Enums\AiKind;
use App\Modules\AI\Models\AiVendor;
use Illuminate\Contracts\Foundation\Application;

/**
 * Who answers, and may it (plan-WP-20 decisions 5 and 6)? THE LOCK OF THE PRACTICE AI: its answers are made up, so it speaks only on a
 * computer or in a test, and only in sample mode. On a real website every task of it ends `unavailable`, whatever a setting says. A
 * company outside gets nothing but evaluation clips; the database holds that too (ai_jobs_guard).
 */
final class MayAnswer
{
    public const string PRACTICE_NOT_ALLOWED = 'practice_not_allowed';

    public const string VENDOR_OFF = 'vendor_off';

    public const string OUTSIDE_NOT_ALLOWED = 'outside_not_allowed';

    private const array PRACTICE_ENVIRONMENTS = ['local', 'testing'];

    /** What `ai.vendor_mode` lets through: it is the ceiling, the adapters choose below it. */
    public const array UNDER = [
        'fake' => ['fake'],
        'self_hosted' => ['fake', 'self_hosted'],
        'test_vendor' => ['fake', 'self_hosted', 'external'],
    ];

    public function __construct(
        private readonly SettingsService $settings,
        private readonly Application $app,
    ) {}

    /** The vendor the office chose for this kind of work. Null: he does not stand in the table (AiVendorSeeder did not run). */
    public function vendor(AiKind $kind): ?AiVendor
    {
        $key = $this->settings->fresh("ai.adapter.{$kind->adapter()}");

        return AiVendor::query()->where('key', $key)->first();
    }

    /** Null: yes. */
    public function no(AiKind $kind, ?AiVendor $vendor): ?Ending
    {
        if ($vendor === null) {
            return Ending::unavailable(self::VENDOR_OFF);
        }

        return match (true) {
            ! $vendor->is_active, ! in_array($kind->adapter(), $vendor->capabilities, true),
            ! in_array($vendor->kind, self::UNDER[$this->settings->fresh('ai.vendor_mode')] ?? [], true) => Ending::unavailable(self::VENDOR_OFF),
            $vendor->kind === 'fake' && ! $this->isPractice() => Ending::unavailable(self::PRACTICE_NOT_ALLOWED),
            $vendor->kind === 'external' && $kind !== AiKind::Evaluation => Ending::unavailable(self::OUTSIDE_NOT_ALLOWED),
            default => null,
        };
    }

    /** The committed value: a cached one could be older than the switch to real patients. */
    private function isPractice(): bool
    {
        return $this->app->environment(self::PRACTICE_ENVIRONMENTS) && $this->settings->fresh('system.sample_mode') === true;
    }
}
