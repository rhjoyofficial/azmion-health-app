<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Support;

use App\Core\Notify\BesideTheChange;
use App\Core\Notify\MessageAbout;
use App\Core\Notify\Models\Notification;
use App\Core\Notify\NotificationLink;
use App\Core\Notify\Notifier;
use App\Core\Time\DateFormat;
use App\Core\Time\DhakaTime;
use App\Models\User;
use App\Modules\Accounts\Support\HiddenItemType;
use App\Modules\Accounts\Support\PersonSide;
use App\Modules\Accounts\Support\PrivacyFilter;
use App\Modules\Accounts\Support\Scope;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Prescriptions\Models\Prescription;
use App\Modules\Prescriptions\Models\PrescriptionVersion;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * What the patient's side hears about a prescription (plan-WP-17 decisions 17, 26, 36 and 37, and "Interfaces"): written with the change that
 * causes it, to everybody who may read this prescription at that moment. No medicine, no illness and no reason ever stands in one.
 */
final readonly class PrescriptionNotices
{
    /** What a notice is about: the version, asked again when its SMS leaves (PaperStillSays). The notices write the word out: a test reads it there. */
    public const string ABOUT = 'prescription_version';

    /** To the office: somebody cancelled for their own side. */
    public const string OWN_SIDE = 'staff.prescription_cancelled_own_side';

    public function __construct(private Notifier $notifier, private PersonSide $side, private PrivacyFilter $privacy, private PrivateNotes $notes) {}

    public function signed(Prescription $prescription, PrescriptionVersion $version, bool $isChange): void
    {
        $this->tell($isChange ? 'prescription.changed' : 'prescription.signed', $prescription, $version, $this->readers($prescription), $version->signed_at);
    }

    public function cancelled(Prescription $prescription, PrescriptionVersion $version): void
    {
        $this->tell('prescription.cancelled', $prescription, $version, $this->readers($prescription), $version->signed_at);
    }

    /** Only to whoever may see the hidden medicine as well; a serious one also by SMS. Who may not hears nothing, and nothing says so. */
    public function privateNotes(Prescription $prescription, PrescriptionVersion $version): void
    {
        foreach ($this->readers($prescription) as $user) {
            $notes = $this->notes->of($user, $prescription->person_id, $version->id);
            if ($notes->isNotEmpty()) {
                $isSerious = $notes->contains(static fn (PrivateNote $note): bool => $note->isSerious);
                $this->tell($isSerious ? 'prescription.note' : 'prescription.quiet_note', $prescription, $version, [$user], $version->signed_at);
            }
        }
    }

    /** A week before a medicine "until the next visit" ends. Told once for each version, however often the clock comes by. */
    public function visitDue(Prescription $prescription, PrescriptionVersion $version): void
    {
        $this->tell('prescription.visit_due', $prescription, $version, $this->readers($prescription), $version->signed_at);
    }

    /** The doctor who signed hears that there is something to look at; which medicine stands on the page alone (decision 17). */
    public function shownToDoctor(Prescription $prescription, string $itemId): void
    {
        $version = PrescriptionVersion::query()->findOrFail((string) $prescription->current_version_id);
        $doctor = User::query()->whereIn('id', Doctor::query()->select('user_id')->whereKey($version->signed_by_doctor_id))->first();
        if ($doctor === null || $version->signed_at === null) {
            return;
        }
        BesideTheChange::write(fn (): ?Notification => $this->notifier->notify(
            $doctor, 'prescription.shown_to_doctor', ['date' => DateFormat::date(DhakaTime::toDhaka($version->signed_at))], new NotificationLink('consult_prescription', $prescription->consult_id),
            once: implode(':', ['prescription.shown_to_doctor', $itemId, $doctor->id]), about: new MessageAbout('prescription_version', $version->id),
        ));
    }

    /**
     * A medical lead has cancelled a prescription of their own side (decision 26): the other medical leads and the admins hear the number, in the
     * app. Only a medical lead gets the way to the page, where a reason is written before anything can be read.
     */
    public function cancelledOnOwnSide(Prescription $prescription, User $by): void
    {
        $leads = self::staffWith(['ML']);
        foreach (User::query()->where('account_kind', 'staff')->where('status', 'active')->whereKeyNot($by->id)->whereIn('id', self::staffWith(['ML', 'ADM']))->orderBy('id')->get() as $one) {
            BesideTheChange::write(fn (): ?Notification => $this->notifier->notify(
                $one, self::OWN_SIDE, ['number' => (string) $prescription->number], in_array($one->id, $leads, true) ? new NotificationLink('prescription', $prescription->id) : null,
                once: implode(':', [self::OWN_SIDE, $prescription->id, $one->id]),
            ));
        }
    }

    /**
     * @param  list<string>  $roles
     * @return list<string> the logins that hold one of them now
     */
    private static function staffWith(array $roles): array
    {
        return array_values(DB::table('user_roles')->join('roles', 'roles.id', '=', 'user_roles.role_id')->whereIn('roles.code', $roles)
            ->whereNull('user_roles.revoked_at')->distinct()->pluck('user_roles.user_id')->map(strval(...))->all());
    }

    /** @return list<User> the person, the managers of the family and the caregivers who may read this one */
    public function readers(Prescription $prescription): array
    {
        $users = array_values(User::query()->whereIn('id', $this->side->userIds($prescription->person_id, Scope::Prescriptions))->orderBy('id')->get()->all());
        $hides = $this->privacy->hidesMany(array_map(static fn (User $user): array => [$user, $prescription->person_id, $prescription->id], $users), HiddenItemType::Prescription->value);

        return array_values(array_filter($users, static fn (User $user, int $index): bool => ! $hides[$index], ARRAY_FILTER_USE_BOTH));
    }

    /** @param  list<User>  $users */
    private function tell(string $key, Prescription $prescription, PrescriptionVersion $version, array $users, ?CarbonImmutable $day): void
    {
        $values = ['person' => Patient::get($prescription->person_id)->name, 'date' => $day === null ? '' : DateFormat::date(DhakaTime::toDhaka($day))];
        foreach ($users as $user) {
            BesideTheChange::write(fn (): ?Notification => $this->notifier->notify(
                $user, $key, $values, new NotificationLink('prescription', $prescription->id), $prescription->person_id,
                once: implode(':', [$key, $version->id, $user->id]), about: new MessageAbout('prescription_version', $version->id),
            ));
        }
    }
}
