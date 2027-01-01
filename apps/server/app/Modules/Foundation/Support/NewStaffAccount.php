<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Support;

use App\Core\Crypto\BlindIndex;
use App\Core\Database\Casts\Bytea;
use App\Core\Phone\BdPhone;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Foundation\Models\StaffProfile;
use App\Modules\Foundation\Models\UserTwoFactor;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * A new staff account that waits for its owner: the login, the staff profile, the open window for the second step and the invite text.
 * InviteStaff and the command for the first admin share it. It asks nobody for a right and gives no role: that is the work of the caller.
 */
final class NewStaffAccount
{
    /** @var list<string> */
    public const array EMAIL_RULES = ['nullable', 'email:rfc', 'max:120'];

    public function __construct(private readonly Clock $clock) {}

    /** @throws AccessProblem phone_invalid */
    public static function phone(string $typed): string
    {
        return BdPhone::tryParse($typed) ?? throw new AccessProblem('phone_invalid', 422, 'phone');
    }

    public static function email(?string $typed): ?string
    {
        $email = strtolower(trim((string) $typed));

        return $email === '' ? null : $email;
    }

    /** @throws AccessProblem phone_in_use */
    public function checkFree(string $e164): void
    {
        $hash = Bytea::literal(BlindIndex::of(BlindIndex::PHONE, $e164));
        if (DB::table('users')->where('account_kind', 'staff')->where('phone_hash', $hash)->exists()) {
            throw new AccessProblem('phone_in_use', 409, 'phone');
        }
    }

    /**
     * $with runs in the same transaction: the roles and the audit row.
     *
     * @param  Closure(User): void  $with
     *
     * @throws AccessProblem phone_in_use
     */
    public function make(User $by, string $e164, string $name, ?string $title, ?string $email, int $hours, Closure $with): User
    {
        $this->checkFree($e164);
        try {
            $user = DB::transaction(function () use ($by, $e164, $name, $title, $email, $hours, $with): User {
                $user = new User;
                $user->forceFill([
                    'account_kind' => 'staff', 'status' => 'active', 'phone_enc' => $e164, 'phone_hash' => BlindIndex::of(BlindIndex::PHONE, $e164),
                    'email' => $email, 'locale' => StaffTexts::staffLocale(), 'two_factor_required' => true,
                ])->save();
                StaffProfile::query()->create([
                    'user_id' => $user->id, 'display_name' => $name, 'title' => $title,
                    'created_by' => $by->id, 'updated_by' => $by->id,
                ]);
                UserTwoFactor::query()->create([
                    'user_id' => $user->id, 'method' => 'pin', 'enabled' => true,
                    'enrol_until' => $this->clock->now()->addHours($hours), 'enrol_opened_by' => $by->id,
                ]);
                $with($user);
                self::tell($user, $e164, $hours);

                return $user;
            }, 2);
        } catch (QueryException $e) {
            // The same number invited twice at once: the unique index decides.
            if ($e->getCode() === '23505' && str_contains($e->getMessage(), 'users_phone_hash_kind_unique')) {
                throw new AccessProblem('phone_in_use', 409, 'phone');
            }
            throw $e;
        }

        return $user->refresh();
    }

    /** The invite text, and the same by mail when there is an address (decision 36, verifier round 1, R1-L1). */
    private static function tell(User $user, string $e164, int $hours): void
    {
        $values = ['hours' => $hours, 'link' => StaffTexts::signInLink()];
        StaffTexts::sendAfterCommit($user, $e164, StaffTexts::INVITE, $values);
        if ($user->email !== null) {
            StaffTexts::mailAfterCommit($user, StaffTexts::INVITE, $values);
        }
    }
}
