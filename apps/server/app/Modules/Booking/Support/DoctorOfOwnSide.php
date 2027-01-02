<?php

declare(strict_types=1);

namespace App\Modules\Booking\Support;

use App\Core\Auth\HelpedLogin;
use App\Core\Ui\Words;
use App\Models\User;
use App\Modules\Accounts\Support\CaregiverLinks;
use App\Modules\Accounts\Support\PersonAccess;
use App\Modules\Accounts\Support\PersonBasis;
use App\Modules\Doctors\Support\NotSelfRule;
use Illuminate\Support\Facades\DB;

/**
 * One human cannot sit on both sides of a call: a doctor never sells a booked time to themselves, nor to anybody they act for, a child or
 * a person in their care, whatever that link opens (plan-WP-12 decision 50). Other adults of the family may book: they
 * choose this doctor knowingly. The stricter rule of "a doctor now" is NotTheirDoctor.
 *
 * A doctor has a second login as a patient, with the same phone number, so the logins of that number are asked too. What is read about the
 * person is remembered for the request: ask after PersonGuard::hold(), which forgets it and makes a new link wait.
 */
final class DoctorOfOwnSide
{
    public function __construct(private readonly PersonAccess $access, private readonly CaregiverLinks $links, private readonly HelpedLogin $helped, private readonly NotSelfRule $notSelf) {}

    /** @throws BookingProblem own_doctor (409) */
    public function assertNot(string $doctorId, string $personId, User $viewer, string $field = 'slot'): void
    {
        $words = $this->words($doctorId, $personId, $viewer);
        if ($words !== null) {
            throw new BookingProblem('own_doctor', field: $field, sentence: $words);
        }
    }

    public function is(string $doctorId, string $personId): bool
    {
        return $this->words($doctorId, $personId, null) !== null;
    }

    /**
     * Why this person has no time with this doctor, or null. Only the doctor reads what the reason is. Everybody else reads one neutral
     * sentence, which says nothing of who acts for whom.
     */
    public function words(string $doctorId, string $personId, ?User $viewer): ?string
    {
        // Nor does a doctor who works as a health worker help somebody to a time with themselves (plan-WP-24 decision 24).
        $helper = $viewer === null ? null : $this->helped->helperOf($viewer->id);
        if ($helper !== null && $this->notSelf->isSelf(User::query()->findOrFail($helper), $doctorId)) {
            return Words::get('booking_errors.own_doctor_helper');
        }
        $logins = User::query()->whereIn('id', DB::table('users as u')
            ->join('users as me', fn ($join) => $join->on('u.id', '=', 'me.id')->orOn('u.phone_hash', '=', 'me.phone_hash'))
            ->join('doctors as d', 'd.user_id', '=', 'me.id')->where('d.id', $doctorId)->select('u.id'))->get();
        $isOwn = $logins->isNotEmpty() && DB::table('persons')->where('id', $personId)->whereIn('user_id', $logins->modelKeys())->exists();
        $isClose = $isOwn || $logins->contains(fn (User $login): bool => $this->managesOrCares($login, $personId))
            // An accepted link that opens nothing has no basis: this rule asks who is close to whom, not who may see what.
            || $this->links->live()->where('person_id', $personId)->whereIn('caregiver_user_id', $logins->modelKeys())->exists();
        if (! $isClose) {
            return null;
        }

        return Words::get('booking_errors.'.match (true) {
            $viewer === null || ! $logins->contains($viewer) => 'own_doctor_other',
            $isOwn => 'own_doctor',
            default => 'own_doctor_acts_for',
        });
    }

    private function managesOrCares(User $login, string $personId): bool
    {
        return in_array($this->access->anyBasis($login, $personId), [PersonBasis::FamilyManager, PersonBasis::Caregiver], true);
    }
}
