<?php

declare(strict_types=1);

namespace App\Modules\DoctorPortal\Actions\Work;

use App\Core\Settings\SettingsService;
use App\Models\User;
use App\Modules\Accounts\Support\PatientProfile;
use App\Modules\Booking\Support\ReferralOffer;
use App\Modules\Calls\Enums\ConsultStatus;
use App\Modules\Calls\Http\Support\DoctorsCall;
use App\Modules\Calls\Support\ConsultState;
use App\Modules\Calls\Support\ConsultStates;
use App\Modules\DoctorPortal\Support\NoteState;
use App\Modules\DoctorPortal\Support\WorkAccess;
use App\Modules\DoctorPortal\Support\WorkPermissions;
use App\Modules\Foundation\Support\EmergencyWindows;
use App\Modules\Prescriptions\Actions\Drafts\ShowDraft;
use App\Modules\Prescriptions\Http\Support\RxAddresses;

/**
 * The one page of a consult for its doctor (plan-WP-19 decision 4, FR-DPT-03): call, patient, notes, prescription. Each part is asked of
 * the module it belongs to, and each has its own state: before the call there is nothing to write yet, after a pass there is no record
 * before the consent. One line in the access log for the opening.
 */
final readonly class ShowWorkspace
{
    /** The two have talked: there is something to write. */
    private const array BEGUN = ['in_progress', 'interrupted', 'ended', 'closed'];

    public function __construct(
        private WorkAccess $access,
        private ConsultStates $consults,
        private PatientProfile $profiles,
        private DoctorsCall $call,
        private ShowDraft $draft,
        private RxAddresses $addresses,
        private SettingsService $settings,
        private ReferralOffer $referrals,
    ) {}

    /** The consult of this page, with the line in the access log. */
    public function open(User $doctor, string $consultId): ConsultState
    {
        $consult = $this->access->consult($doctor, $consultId);
        $this->consults->wasRead($consult->id);

        return $consult;
    }

    /** @return array<string, mixed> WorkConsult */
    public function consult(User $doctor, ConsultState $consult): array
    {
        $opens = $this->access->opensRecord($consult);
        // Before the yes of the patient the doctor sees the first name and the age alone (plan-WP-19 decision 16).
        $profile = $opens ? $this->profiles->of($consult->personId) : $this->profiles->beforeTheYes($consult->personId);
        $at = "/console/consults/{$consult->id}";

        return [
            'id' => $consult->id, 'status' => $consult->status, 'mode' => $consult->mode, 'label' => $consult->label,
            'closedForDoctor' => $consult->closedForDoctor,
            'patient' => [
                'name' => $profile['name'] ?? null,
                'age' => $profile['age'] ?? null, 'sex' => $profile['sex'] ?? null,
            ],
            'referral' => $this->referrals->of($doctor, $consult->id),
            'reasonMinChars' => $this->settings->int('rx.amend_reason_min_chars'),
            'urls' => [
                'history' => $opens ? "{$at}/history" : null,
                // Only while there is something to ask for: a patient of the shift whose record is not open to this doctor.
                'emergency' => ! $opens && $consult->dutyShiftId !== null && in_array($consult->status, ConsultStatus::OPEN, true)
                    ? EmergencyWindows::askUrl($doctor, 'consult', $consult->id) : null,
                'incident' => $doctor->can(WorkPermissions::INCIDENT) ? "/console/incidents/new?consult={$consult->id}" : null,
                'notes' => "{$at}/notes",
                'correct' => "{$at}/notes/correct",
                'back' => "/console/bookings/{$consult->bookingId}",
                'templates' => '/console/templates',
                'favourites' => '/console/favourites',
                // What the AI proposes is asked for apart: the page is whole without it.
                'ai' => $opens && $doctor->can(WorkPermissions::AI) ? "{$at}/work/ai" : null,
            ],
        ];
    }

    /** @return array<string, mixed>|null CallPage; null when the consult is closed, or when this doctor may not call now */
    public function call(User $doctor, ConsultState $consult): ?array
    {
        return $consult->status === 'closed' ? null : $this->call->of($doctor, $consult->id);
    }

    /** @return array<string, mixed>|null RxWritingPage */
    public function writing(User $doctor, ConsultState $consult, string $locale): ?array
    {
        return in_array($consult->status, self::BEGUN, true)
            ? $this->addresses->added($this->draft->read($doctor, $consult->id, $locale), $doctor, $consult) : null;
    }

    /** @return array<string, mixed>|null WorkNotes */
    public function notes(ConsultState $consult): ?array
    {
        return in_array($consult->status, self::BEGUN, true) ? NoteState::now($consult)->toArray() : null;
    }
}
