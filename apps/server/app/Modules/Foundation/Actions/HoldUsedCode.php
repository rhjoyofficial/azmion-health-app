<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Actions;

use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Foundation\Models\OtpCode;
use App\Modules\Foundation\Support\CodePurpose;
use App\Modules\Foundation\Support\UsedCode;

/**
 * A code that VerifyCode has used up a moment ago, for the step that follows from it (plan-WP-24 decision 22). It must be of this purpose and
 * asked for by this login, and no older than a code lives. Called inside the transaction of that step: the row stays locked to its end, so two
 * clicks with one code come one after the other.
 */
final readonly class HoldUsedCode
{
    public function __construct(private SettingsService $settings, private Clock $clock) {}

    public function handle(string $codeId, CodePurpose $purpose, User $askedBy): ?UsedCode
    {
        $since = $this->clock->now()->subMinutes($this->settings->int('otp.valid_minutes'));
        $code = OtpCode::query()->whereKey($codeId)->where('purpose', $purpose->value)->where('asked_by_user_id', $askedBy->id)
            ->where('consumed_at', '>', $since->format('Y-m-d H:i:s.uP'))->lockForUpdate()->first();

        return $code?->consumed_at === null ? null : new UsedCode($code->id, (string) $code->getAttribute('phone_hash'), $code->consumed_at);
    }
}
