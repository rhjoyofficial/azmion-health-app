<?php

declare(strict_types=1);

namespace App\Modules\Calls\Http\Support;

use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Core\Ui\UiPreferences;
use App\Models\User;
use App\Modules\Accounts\Support\PersonFacts;
use App\Modules\Accounts\Support\PersonNames;
use App\Modules\Booking\Support\CallBooking;
use App\Modules\Booking\Support\ConsentHolds;
use App\Modules\Calls\Enums\CallRole;
use App\Modules\Calls\Models\Consult;
use App\Modules\Calls\Support\MayEnter;
use App\Modules\Calls\Support\RoomOpens;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;

/**
 * The props of the page of a call (CallPage in calls-pages.d.ts): who the two are, how the picture is sent, every address the page may
 * call, and the state of now. A page builds no address by itself; what a person may not do has none.
 */
final class CallPage
{
    public function __construct(
        private readonly CallState $state,
        private readonly CallNames $names,
        private readonly PersonFacts $people,
        private readonly CallBooking $bookings,
        private readonly ConsentHolds $consent,
        private readonly MayEnter $mayEnter,
        private readonly SettingsService $settings,
        private readonly RoomOpens $opens,
        private readonly Clock $clock,
        private readonly Request $request,
    ) {}

    /** @return array<string, mixed> */
    public function of(User $user, Consult $consult, CallRole $role, CallDoors $doors, ?string $helpId = null): array
    {
        $facts = $this->bookings->facts($consult->booking_id);
        $isPatientSide = $this->mayEnter->isPatientSide($user, $role, $consult);

        return [
            'consult' => [
                'id' => $consult->id,
                'mode' => $consult->mode,
                'startsAt' => $facts->from?->toIso8601ZuluString(),
                'opensAt' => $facts->from === null ? null : $this->opens->at($facts->from, $facts->isInstant)->toIso8601ZuluString(),
                'isInstant' => $facts->isInstant,
            ],
            'role' => $role->value,
            'isPatientSide' => $isPatientSide,
            'doctor' => $this->names->doctor($consult->doctor_id),
            'patient' => $this->patient($consult, $role, $facts->from),
            'media' => [
                'lines' => (int) $this->settings->enum('calls.video_lines'),
                'kbps' => $this->settings->int('calls.video_kbps'),
                'reconnectSeconds' => $this->settings->int('calls.reconnect_seconds'),
                'maxPeople' => $this->settings->int('calls.max_people'),
                'startsWithPicture' => ! ($this->settings->bool('low_data.video_off_by_default') && UiPreferences::for($this->request)->lowData()),
            ],
            'enoughMinutes' => $role === CallRole::Doctor ? $this->settings->int('calls.enough_minutes') : null,
            'channel' => "consults.{$consult->id}",
            'urls' => $doors->urls($consult, $role, $isPatientSide, $helpId),
            'state' => $this->state->of($consult, $user->id, $role),
        ];
    }

    /**
     * The doctor sees whom they treat, a guest whom they came for. After a pass the new doctor learns no more than first name and age before
     * the consent was given again (plan-WP-19 decision 16).
     *
     * @return array{name: string|null, age: int|null, sex: string|null}
     */
    private function patient(Consult $consult, CallRole $role, ?CarbonImmutable $from): array
    {
        $person = $this->people->forCall($consult->person_id);
        $isDoctor = $role === CallRole::Doctor;
        $waitsForYes = $isDoctor && $this->consent->mustBeAskedAgain($consult->booking_id, $consult->consent_record_id);

        return [
            'name' => $waitsForYes ? PersonNames::first($person?->name) : $person?->name,
            'age' => $isDoctor && $person?->birthDate !== null
                ? max(0, (int) $person->birthDate->diffInYears(CarbonImmutable::parse(DhakaTime::date($from ?? $this->clock->now()), 'UTC'))) : null,
            'sex' => $isDoctor && ! $waitsForYes && in_array($person?->sex, ['female', 'male', 'other'], true) ? $person->sex : null,
        ];
    }
}
