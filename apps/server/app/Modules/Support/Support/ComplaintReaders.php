<?php

declare(strict_types=1);

namespace App\Modules\Support\Support;

use App\Models\User;
use App\Modules\Doctors\Enums\MemberRole;
use App\Modules\Doctors\Support\DoctorRows;
use App\Modules\Foundation\Support\PermissionSet;
use App\Modules\Support\Models\Complaint;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as Rows;
use Illuminate\Support\Facades\DB;

/**
 * Who of ours lists and who reads a complaint (plan-WP-15 decision 30), the one place that says it; the right to handle is asked before.
 *
 * - admins: all of them; what is about one of our people, or about privacy, nobody but them;
 * - operations: the rest, but of what is about a treatment or came from the contact page only number, topic, state and date;
 * - the medical lead: what is about a treatment, and what came from the contact page;
 * - a supervisor: what belongs to a visit of a shift they ran;
 * - a party: nothing (ComplaintParties), whatever role it holds.
 *
 * Whoever reads the words may handle the case. The database says the same for a question to a doctor (015025).
 */
final class ComplaintReaders
{
    public const array ADMINS_ONLY = ['staff_conduct', 'privacy'];

    public function __construct(private readonly PermissionSet $roles) {}

    /** @return Builder<Complaint> what stands in the list of this login, also without its words */
    public function listed(User $staff): Builder
    {
        return $this->of($staff, false);
    }

    /** @return Builder<Complaint> what this login may open and handle */
    public function readable(User $staff): Builder
    {
        return $this->of($staff, true);
    }

    /**
     * The roles that read a case of this kind. A supervisor also needs the shift.
     *
     * @return list<string>
     */
    public static function roles(string $category, bool $clinical, bool $isFromContactPage): array
    {
        return match (true) {
            in_array($category, self::ADMINS_ONLY, true) => ['ADM'],
            $isFromContactPage => ['ADM', 'ML'],
            $clinical => ['ADM', 'ML', 'SUP'],
            default => ['ADM', 'OPS', 'SUP'],
        };
    }

    public function holds(User $staff, string ...$roles): bool
    {
        return array_intersect($roles, $this->roles->rolesFor($staff)) !== [];
    }

    /**
     * Whose work a case is when nobody has taken it: operations, or who stands in for them where they may not read. Never a party.
     *
     * @return list<User>
     */
    public static function desk(Complaint $complaint): array
    {
        $roles = self::roles($complaint->category, $complaint->clinical, $complaint->contact_message_id !== null);

        return self::without($complaint, StaffWho::hold(...(in_array('OPS', $roles, true) ? ['OPS'] : array_diff($roles, ['SUP']))));
    }

    /** @return list<User> the admins who are no party */
    public static function admins(Complaint $complaint): array
    {
        return self::without($complaint, StaffWho::hold('ADM'));
    }

    /**
     * @param  list<User>  $staff
     * @return list<User>
     */
    private static function without(Complaint $complaint, array $staff): array
    {
        return array_values(array_filter($staff, fn (User $one): bool => ! ComplaintParties::isParty($complaint, $one)));
    }

    /** @return Builder<Complaint> */
    private function of(User $staff, bool $words): Builder
    {
        $roles = $staff->can(SupportPermissions::COMPLAINT_HANDLE) ? $this->roles->rolesFor($staff) : [];
        $complaints = ComplaintParties::without(Complaint::query(), $staff);
        if (in_array('ADM', $roles, true)) {
            return $complaints;
        }

        return $complaints->whereNotIn('category', self::ADMINS_ONLY)->where(function (Builder $any) use ($staff, $roles, $words): void {
            $any->whereRaw('false');
            if (in_array('OPS', $roles, true)) {
                $any->orWhere(fn (Builder $q) => $words ? $q->where('clinical', false)->whereNull('contact_message_id') : $q->whereRaw('true'));
            }
            if (in_array('ML', $roles, true)) {
                $any->orWhere('clinical', true)->orWhereNotNull('contact_message_id');
            }
            if (in_array('SUP', $roles, true)) {
                $any->orWhere(fn (Builder $q) => $q->whereNull('contact_message_id')->where(fn (Builder $visit) => $visit
                    // The consult says whose shift it was; before there is one, the place in the queue.
                    ->whereIn('booking_id', DB::table('consults')->select('booking_id')->whereIn('duty_shift_id', self::shifts($staff)))
                    ->orWhereIn('booking_id', DB::table('queue_entries')->select('booking_id')->whereIn('duty_shift_id', self::shifts($staff)))));
            }
        });
    }

    /** The shifts this login ran as their supervisor; only while the doctor is approved. */
    private static function shifts(User $supervisor): Rows
    {
        return DB::table('duty_shift_members')->select('duty_shift_id')->where('role', MemberRole::Supervisor->value)->whereIn('doctor_id', DoctorRows::supervisingIds($supervisor));
    }
}
