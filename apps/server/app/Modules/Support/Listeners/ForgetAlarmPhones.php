<?php

declare(strict_types=1);

namespace App\Modules\Support\Listeners;

use App\Core\Settings\AlarmPhoneNumbers;
use App\Core\Settings\Checks\AlarmPhones;
use App\Core\Settings\SettingChanged;

/** After every change of the alarm phones, also one of the general settings page: a number that nobody is woken by is not kept. */
final class ForgetAlarmPhones
{
    public function __construct(private readonly AlarmPhoneNumbers $numbers) {}

    public function handle(SettingChanged $changed): void
    {
        if ($changed->key === AlarmPhones::KEY) {
            // The change stands already; what is left over goes with the next one.
            rescue(fn () => $this->numbers->forgetOthers());
        }
    }
}
