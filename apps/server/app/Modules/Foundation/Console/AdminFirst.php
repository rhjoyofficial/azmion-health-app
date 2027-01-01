<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Console;

use App\Core\Audit\AuditLogger;
use App\Core\Crypto\BlindIndex;
use App\Core\Ids\SystemActor;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Foundation\Actions\GrantRole;
use App\Modules\Foundation\Actions\InviteStaff;
use App\Modules\Foundation\Models\StaffAccount;
use App\Modules\Foundation\Models\UserTwoFactor;
use App\Modules\Foundation\Support\ActiveAdmins;
use App\Modules\Foundation\Support\NewStaffAccount;
use App\Modules\Foundation\Support\StaffTexts;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * The first admin of an empty system (runbooks/release.md, B9). No seeder makes a login and the staff page needs an admin, so this is
 * the one door, and it is shut for ever once anybody held the admin role. Every admin after the first comes through the page.
 */
#[Signature('admin:first {phone : the mobile number of the admin} {name : the name colleagues see} {--reason= : ten letters or more, stays in the audit trail} {--mail= : the mail address} {--do : make the account, without it nothing changes}')]
#[Description('Make the first admin of an empty system')]
final class AdminFirst extends Command
{
    use ByHand;

    private function look(): string
    {
        [$phone, $name, $mail] = $this->typed();
        $waiting = $this->waiting($phone, $mail);

        return $waiting === null
            ? "First admin: {$name}, number ends with ".self::lastThree($phone).'.'
            : 'The first admin never signed in and the hour is over. It opens again. Number ends with '.self::lastThree($phone).'.';
    }

    private function change(string $reason): string
    {
        [$phone, $name, $mail] = $this->typed();
        DB::transaction(function () use ($phone, $name, $mail, $reason): void {
            // Two first admins at the same moment: the second one waits here and then sees the first. An UPDATE and no mere lock, so
            // that it starts again with a fresh view at REPEATABLE READ too.
            if (DB::update("UPDATE roles SET updated_at = updated_at WHERE code = 'ADM'") !== 1) {
                throw new NotDone('the roles are not there yet, run the seeders first (db:seed).');
            }
            app(ActiveAdmins::class)->lockAll();
            $waiting = $this->waiting($phone, $mail);
            $waiting === null ? $this->make($phone, $name, $mail, $reason) : $this->openAgain($waiting, $phone, $reason);
        }, 2);

        return 'Done. They sign in at '.StaffTexts::signInLink().' within '.self::HOURS.' hour with the code on the phone that ends with '
            .self::lastThree($phone).', and set a PIN.';
    }

    private function make(string $phone, string $name, ?string $mail, string $reason): void
    {
        $system = User::query()->findOrFail(SystemActor::ID);
        app(NewStaffAccount::class)->make($system, $phone, $name, null, $mail, self::HOURS, function (User $user) use ($system, $reason): void {
            app(GrantRole::class)->handle($user, 'ADM', $system);
            app(AuditLogger::class)->audit('account.first_admin_made', StaffAccount::subject($user->id), [], [
                'roles' => ['ADM'], 'enrol_until' => app(Clock::class)->now()->addHours(self::HOURS),
            ], $reason);
        });
    }

    private function openAgain(User $user, string $phone, string $reason): void
    {
        $until = app(Clock::class)->now()->addHours(self::HOURS);
        UserTwoFactor::query()->where('user_id', $user->id)->sole()
            ->forceFill(['enabled' => true, 'enrol_until' => $until, 'enrol_opened_by' => SystemActor::ID])->save();
        app(AuditLogger::class)->audit('staff.invite_reopened', StaffAccount::subject($user->id), [], ['enrol_until' => $until], $reason);
        StaffTexts::sendAfterCommit($user, $phone, StaffTexts::INVITE, ['hours' => self::HOURS, 'link' => StaffTexts::signInLink()]);
    }

    /**
     * The first admin who never came in, or null when there never was one.
     *
     * @throws NotDone when anybody else holds or ever held the role
     */
    private function waiting(string $phone, ?string $mail): ?User
    {
        // A role that was taken away keeps its row, so this is "ever held", whatever became of the account.
        $holders = DB::table('user_roles')->join('roles', 'roles.id', '=', 'user_roles.role_id')->where('roles.code', 'ADM')
            ->get(['user_roles.user_id', 'user_roles.revoked_at']);
        if ($holders->isEmpty()) {
            app(NewStaffAccount::class)->checkFree($phone);
            if ($mail !== null && DB::table('users')->where('account_kind', 'staff')->where('email', $mail)->exists()) {
                throw new NotDone('a staff account has this mail address already.');
            }

            return null;
        }
        $only = $holders->whereNull('revoked_at')->count() === 1 && $holders->count() === 1 ? (string) $holders->sole()->user_id : null;
        if ($only !== null) {
            $user = User::query()->findOrFail($only);
            $step = UserTwoFactor::query()->where('user_id', $only)->first();
            $neverIn = $user->status === 'active' && $user->closed_at === null && $user->pin_hash === null && $user->pin_changed_at === null
                && $step?->enrol_until !== null && ! DB::table('device_sessions')->where('user_id', $only)->exists();
            if ($neverIn && hash_equals((string) $user->phone_hash, BlindIndex::of(BlindIndex::PHONE, $phone))) {
                if ($step->enrol_until->greaterThan(app(Clock::class)->now())) {
                    throw new NotDone('this admin was made already and the hour still runs. They sign in at '.StaffTexts::signInLink().'.');
                }

                return $user;
            }
        }

        throw new NotDone('somebody is an admin, or was one. Who is locked out comes back with admin:back, a new admin is made at /admin/staff.');
    }

    /** @return array{0: string, 1: string, 2: string|null} the number, the name and the mail address */
    private function typed(): array
    {
        $mail = NewStaffAccount::email($this->option('mail'));
        if (Validator::make(['mail' => $mail], ['mail' => NewStaffAccount::EMAIL_RULES])->fails()) {
            throw new NotDone('this is no mail address.');
        }

        return [NewStaffAccount::phone($this->argument('phone')), InviteStaff::name($this->argument('name')), $mail];
    }
}
