<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Actions;

use App\Core\Audit\AuditLogger;
use App\Core\Crypto\BlindIndex;
use App\Core\Database\Casts\Bytea;
use App\Core\Phone\BdPhone;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Foundation\Models\StaffAccount;
use App\Modules\Foundation\Models\StaffProfile;
use App\Modules\Foundation\Models\UserTwoFactor;
use App\Modules\Foundation\Support\AccessGuard;
use App\Modules\Foundation\Support\AccessProblem;
use App\Modules\Foundation\Support\SecondStepLock;
use App\Modules\Foundation\Support\StaffEnrolment;
use App\Modules\Foundation\Support\StaffTexts;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

/**
 * A login for somebody who works at a partner (plan-WP-22 decision 13), as InviteStaff opens one for a colleague: the second step is
 * always on, and the first sign-in is a code to the phone within 24 hours, then an own PIN. A login of that kind with this number that
 * works nowhere any more is used again. Which partner it is for, and the role with its scope, the caller writes in the same transaction.
 */
final class OpenPartnerLogin
{
    public function __construct(
        private readonly AccessGuard $guard,
        private readonly SecondStepLock $lock,
        private readonly StaffEnrolment $enrolment,
        private readonly Clock $clock,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  string  $permission  what the actor needs for it, a fresh second step on top
     *
     * @throws AccessProblem phone_invalid (422), own_number, partner_login_closed, phone_in_use (409)
     * @throws ValidationException|AuthorizationException
     */
    public function handle(User $actor, string $permission, #[SensitiveParameter] string $phone, string $displayName, string $reason): User
    {
        $reason = $this->guard->check($actor, $permission, $reason);
        $e164 = BdPhone::tryParse($phone) ?? throw new AccessProblem('phone_invalid', 422, 'phone');
        $name = InviteStaff::name($displayName);
        $hash = BlindIndex::of(BlindIndex::PHONE, $e164);
        // One human on both sides would decide about their own share (TwoPeople).
        if (is_string($actor->phone_hash) && hash_equals($actor->phone_hash, $hash)) {
            throw new AccessProblem('own_number', 409, 'phone');
        }

        try {
            return DB::transaction(function () use ($actor, $e164, $hash, $name, $reason): User {
                $id = DB::table('users')->where('account_kind', 'partner')->where('phone_hash', Bytea::literal($hash))->value('id');
                $user = is_string($id) ? $this->again($id) : $this->open($e164, $hash);

                StaffProfile::query()->updateOrCreate(['user_id' => $user->id], ['display_name' => $name, 'updated_by' => $actor->id]
                    + (is_string($id) ? [] : ['created_by' => $actor->id]));
                if (! $this->enrolment->isEnrolled($user->id)) {
                    UserTwoFactor::query()->updateOrCreate(['user_id' => $user->id], ['method' => 'pin', 'enabled' => true,
                        'enrol_until' => $this->clock->now()->addHours(ResetSecondStep::ENROL_WINDOW_HOURS), 'enrol_opened_by' => $actor->id]);
                    StaffTexts::sendAfterCommit($user, $e164, StaffTexts::INVITE, ['hours' => ResetSecondStep::ENROL_WINDOW_HOURS, 'link' => StaffTexts::signInLink()]);
                }
                $this->audit->audit('partner_login.opened', StaffAccount::subject($user->id), [], ['is_used_again' => is_string($id)], $reason);

                return $user;
            }, 2);
        } catch (QueryException $e) {
            // The same number typed twice at once: the unique index decides.
            if ($e->getCode() === '23505' && str_contains($e->getMessage(), 'users_phone_hash_kind_unique')) {
                throw new AccessProblem('phone_in_use', 409, 'phone');
            }
            throw $e;
        }
    }

    private function open(#[SensitiveParameter] string $e164, string $hash): User
    {
        $user = new User;
        $user->forceFill(['account_kind' => 'partner', 'status' => 'active', 'phone_enc' => $e164, 'phone_hash' => $hash,
            'locale' => StaffTexts::staffLocale(), 'two_factor_required' => true])->save();

        return $user;
    }

    private function again(string $id): User
    {
        $this->lock->lockUser($id);
        $user = User::query()->findOrFail($id);

        return $user->status === 'active' ? $user : throw new AccessProblem('partner_login_closed', 409, 'phone');
    }
}
