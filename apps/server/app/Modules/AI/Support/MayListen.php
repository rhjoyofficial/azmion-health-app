<?php

declare(strict_types=1);

namespace App\Modules\AI\Support;

use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Modules\Accounts\Actions\Consent\AiListeningStatus;
use App\Modules\AI\Contracts\AiAbout;
use App\Modules\Calls\Support\ConsultFacts;
use App\Modules\Doctors\Support\DoctorConsentStatus;

/**
 * Does everybody want it (plan-WP-20 decision 9)? The switch of the office, the yes of this person and the yes of the doctor. Asked when
 * a task is made, when it is sent, and once more while the answer is stored: always from the database, never from the cache.
 */
final class MayListen
{
    public const string SWITCH_OFF = 'switch_off';

    public const string PERSON_SAID_NO = 'person_said_no';

    public const string DOCTOR_HAS_NOT_AGREED = 'doctor_has_not_agreed';

    /** A task that hangs on no switch. */
    public const string NO_SWITCH = 'evaluation';

    public function __construct(
        private readonly SettingsService $settings,
        private readonly AiListeningStatus $listening,
        private readonly DoctorConsentStatus $doctors,
        private readonly ConsultFacts $consults,
    ) {}

    /** Null: yes. */
    public function no(string $capability, AiAbout $about): ?Ending
    {
        return match (true) {
            $capability !== self::NO_SWITCH && $this->settings->fresh($capability, self::scope($about)) !== true => Ending::switchedOff(self::SWITCH_OFF),
            $about->personId !== null && ! $this->listening->allowed($about->personId),
            $about->consultId !== null && ! $this->consults->mayAiListen($about->consultId) => Ending::switchedOff(self::PERSON_SAID_NO),
            $about->doctorId !== null && ! $this->doctors->isCurrent($about->doctorId) => Ending::switchedOff(self::DOCTOR_HAS_NOT_AGREED),
            default => null,
        };
    }

    private static function scope(AiAbout $about): SettingScope
    {
        return $about->specialityId === null ? SettingScope::global() : SettingScope::speciality($about->specialityId);
    }
}
