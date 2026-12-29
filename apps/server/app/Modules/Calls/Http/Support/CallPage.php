<?php

declare(strict_types=1);

namespace App\Modules\Calls\Http\Support;

use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Models\User;
use App\Modules\Booking\Support\CallBooking;
use App\Modules\Booking\Support\ConsentHolds;
use App\Modules\Calls\Enums\CallRole;
use App\Modules\Calls\Models\Consult;
use App\Modules\Calls\Support\MayEnter;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The props of the page of a call (CallPage in calls-pages.d.ts): who the two are, how the picture is sent, every address the page may
 * call, and the state of now. A page builds no address by itself; what a person may not do has none.
 */
final class CallPage
{
    public function __construct(
        private readonly CallState $state,
        private readonly CallNames $names,
        private readonly CallBooking $bookings,
        private readonly ConsentHolds $consent,
        private readonly MayEnter $mayEnter,
        private readonly SettingsService $settings,
        private readonly Clock $clock,
    ) {}

    /** @return array<string, mixed> */
    public function of(User $user, Consult $consult, CallRole $role, CallDoors $doors): array
    {
        $facts = $this->bookings->facts($consult->booking_id);
        $isPatientSide = $this->mayEnter->isPatientSide($user, $role, $consult);

        return [
            'consult' => [
                'id' => $consult->id,
                'mode' => $consult->mode,
                'startsAt' => $facts->from?->toIso8601ZuluString(),
                'opensAt' => $facts->from?->subMinutes($facts->isInstant ? 0 : $this->settings->int('calls.open_before_minutes'))->toIso8601ZuluString(),
                'isInstant' => $facts->isInstant,
            ],
            'role' => $role->value,
            'isPatientSide' => $isPatientSide,
            'doctor' => $this->names->doctor($consult->doctor_id),
            'patient' => $this->patient($consult, $role, $facts->from),
            'media' => [
                'lines' => (int) $this->settings->string('calls.video_lines'),
                'kbps' => $this->settings->int('calls.video_kbps'),
                'reconnectSeconds' => $this->settings->int('calls.reconnect_seconds'),
                'maxPeople' => $this->settings->int('calls.max_people'),
            ],
            'enoughMinutes' => $role === CallRole::Doctor ? $this->settings->int('calls.enough_minutes') : null,
            'channel' => "consults.{$consult->id}",
            'urls' => $doors->urls($consult, $role, $isPatientSide),
            'state' => $this->state->of($consult, $user->id, $role),
        ];
    }

    /**
     * The doctor sees whom they treat, a guest whom they came for. After a pass the new doctor learns no more than the name before the
     * consent was given again (plan-WP-19 decision 16).
     *
     * @return array{name: string|null, age: int|null, sex: string|null}
     */
    private function patient(Consult $consult, CallRole $role, ?CarbonImmutable $from): array
    {
        $person = DB::table('persons')->where('id', $consult->person_id)->whereNull('erased_at')->first(['display_name', 'birth_date', 'sex']);
        $isFull = $role === CallRole::Doctor && ! $this->consent->mustBeAskedAgain($consult->booking_id, $consult->consent_record_id);

        return [
            'name' => $person?->display_name,
            'age' => $isFull && $person?->birth_date !== null
                ? max(0, (int) CarbonImmutable::parse($person->birth_date, 'UTC')->diffInYears(CarbonImmutable::parse(DhakaTime::date($from ?? $this->clock->now()), 'UTC'))) : null,
            'sex' => $isFull && in_array($person?->sex, ['female', 'male', 'other'], true) ? $person->sex : null,
        ];
    }
}
