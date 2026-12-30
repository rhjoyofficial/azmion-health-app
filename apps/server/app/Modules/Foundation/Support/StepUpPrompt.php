<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Support;

use App\Core\Settings\SettingsService;
use App\Models\User;
use App\Modules\Foundation\Models\UserTwoFactor;

/** What the "is it you?" dialog of a page has to know: where it sends the second step, and which one this login has. */
final readonly class StepUpPrompt
{
    public const string URL = '/step-up';

    public function __construct(private SettingsService $settings) {}

    /** @return array{url: string, method: 'pin'|'totp', minutes: int} */
    public function for(User $user): array
    {
        $method = UserTwoFactor::query()->where('user_id', $user->id)->value('method') === 'totp' ? 'totp' : 'pin';

        return ['url' => self::URL, 'method' => $method, 'minutes' => $this->settings->int('sessions.step_up_minutes')];
    }
}
