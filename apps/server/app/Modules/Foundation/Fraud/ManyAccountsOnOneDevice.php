<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Fraud;

use App\Core\People\Contracts\Households;
use App\Core\Settings\SettingsService;
use App\Modules\Foundation\Actions\RaiseFraudSignal;

/** More than `fraud.max_accounts_per_device` households on one device (FR-FND-12). Three adults of one family count as one. */
final readonly class ManyAccountsOnOneDevice implements FraudRule
{
    public const string SIGNAL = 'many_accounts_one_device';

    /** Low: a phone is lent, sold and shared. */
    private const int SCORE = 30;

    public function __construct(private MarkedDevices $devices, private Households $households, private SettingsService $settings, private RaiseFraudSignal $raise) {}

    public function look(): void
    {
        $most = $this->settings->int('fraud.max_accounts_per_device');
        foreach ($this->devices->withMoreThan($most) as $mark => $logins) {
            $homes = count(array_unique($this->households->of($logins)));
            if ($homes > $most) {
                $hash = (string) hex2bin($mark);
                $this->raise->handle(self::SIGNAL, 'device', FraudSubject::id($hash), self::SCORE, ['accounts' => count($logins)], $homes, $hash);
            }
        }
    }
}
