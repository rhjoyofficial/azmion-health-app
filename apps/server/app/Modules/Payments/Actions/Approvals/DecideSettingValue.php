<?php

declare(strict_types=1);

namespace App\Modules\Payments\Actions\Approvals;

use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Models\User;
use App\Modules\Payments\Models\MoneyApproval;
use App\Modules\Payments\Support\PaymentProblem;
use App\Modules\Payments\Support\SettingSecondPerson;
use App\Modules\Payments\Support\TwoPeople;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * The second person answers a change of a setting (plan-WP-13 decision 47). Yes and the change are one transaction, and the setting is
 * written by the one who agrees: SettingsService asks their right and their fresh second step, as for every change of theirs.
 */
final readonly class DecideSettingValue
{
    public function __construct(private TwoPeople $people, private SettingsService $settings) {}

    /**
     * @throws PaymentProblem nothing_waits, second_person_same (409)
     * @throws AuthorizationException may not change settings
     */
    public function handle(User $by, string $approvalId, bool $agrees): MoneyApproval
    {
        Gate::forUser($by)->authorize('settings.edit');

        return DB::transaction(function () use ($by, $approvalId, $agrees): MoneyApproval {
            $row = MoneyApproval::query()->whereKey($approvalId)->where('kind', SettingSecondPerson::KIND)->first() ?? throw new PaymentProblem('nothing_waits');
            $row = $this->people->decide($row->id, $by, $agrees);
            if ($agrees) {
                $this->settings->agreedByTwo()->set((string) $row->payload['key'], $row->payload['value'], SettingScope::global(), $row->reason);
            }

            return $row;
        });
    }
}
