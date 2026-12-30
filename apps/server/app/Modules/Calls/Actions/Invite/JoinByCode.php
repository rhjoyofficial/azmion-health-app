<?php

declare(strict_types=1);

namespace App\Modules\Calls\Actions\Invite;

use App\Core\Audit\AuditLogger;
use App\Core\Crypto\InviteCodeMac;
use App\Core\Database\Casts\Bytea;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Actions\Consent\GiveCallTerms;
use App\Modules\Accounts\Support\Families;
use App\Modules\Accounts\Support\PersonGuard;
use App\Modules\Calls\Enums\ConsultStatus;
use App\Modules\Calls\Models\CallInvite;
use App\Modules\Calls\Support\CallProblem;
use App\Modules\Calls\Support\ConsultRows;
use App\Modules\Calls\Support\Invitations;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use SensitiveParameter;

/**
 * Somebody types the code of an invitation and ticks the terms of a call (plan-WP-16 decision 6). The code opens only an invitation to
 * the number of this login, and the same words answer a wrong code, an old one, a dead one and a number that nobody invited.
 *
 * A wrong code counts as a try of every open invitation to this number, and the count is committed before the answer goes: a request
 * that rolls back never gives a free try. The code is compared under the locks, so of many guesses at one moment no more than five
 * count. The locks: the own person, the text, the consults, the invitations by id.
 */
final class JoinByCode
{
    public function __construct(
        private readonly Families $families,
        private readonly PersonGuard $people,
        private readonly ConsultRows $rows,
        private readonly Invitations $invitations,
        private readonly GiveCallTerms $terms,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    /**
     * @param  string  $code  six Latin digits
     * @param  string  $shownLocale  the language of the text that was ticked
     * @return string the consult whose room is open now
     *
     * @throws CallProblem
     */
    public function handle(User $user, #[SensitiveParameter] string $code, int $version, string $shownLocale): string
    {
        $answer = DB::transaction(function () use ($user, $code, $version, $shownLocale): string|CallProblem {
            $personId = $this->families->ownPerson($user)->id;
            $this->people->lock($personId);
            if (! $this->terms->holds($version, $shownLocale)) {
                throw new CallProblem('terms_changed', 422, 'agreed');
            }

            $open = $this->lockedInvitations($user);
            foreach ($open as $invite) {
                if ($this->invitations->takesACode($invite) && InviteCodeMac::matches($invite->id, $code, $invite->code_hash)) {
                    return $this->join($user, $personId, $invite, $version, $shownLocale);
                }
            }
            foreach ($open as $invite) {
                if ($this->invitations->takesACode($invite)) {
                    $invite->forceFill(['wrong_tries' => $invite->wrong_tries + 1, 'updated_at' => $this->clock->now()])->save();
                }
            }

            return new CallProblem('code_wrong', 422, 'code');
        }, 3);

        return $answer instanceof CallProblem ? throw $answer : $answer;
    }

    /** @return list<CallInvite> the invitations to the number of this login that nobody took yet, locked, the newest first */
    private function lockedInvitations(User $user): array
    {
        if ($user->phone_hash === null) {
            return [];
        }
        $mine = fn (): Builder => CallInvite::query()->where('phone_hash', Bytea::literal($user->phone_hash))->whereNull('accepted_at')->whereNull('revoked_at')
            ->where('expires_at', '>', $this->clock->now()->format('Y-m-d H:i:s.uP'));
        // The consult before its invitations, as in InviteToCall.
        foreach ($mine()->distinct()->orderBy('consult_id')->pluck('consult_id') as $consultId) {
            $this->rows->lock((string) $consultId);
        }

        return array_values($mine()->orderBy('id')->lockForUpdate()->get()->sortByDesc('id')->all());
    }

    private function join(User $user, string $personId, CallInvite $invite, int $version, string $shownLocale): string|CallProblem
    {
        if (! in_array($invite->consult()->value('status'), ConsultStatus::OPEN, true)) {
            return new CallProblem('call_over', 409, 'code');
        }
        $now = $this->clock->now();
        // Somebody whose number has changed may be in already: one place in the consult, the newer one.
        CallInvite::query()->where('consult_id', $invite->consult_id)->where('invited_user_id', $user->id)->whereNull('revoked_at')->whereKeyNot($invite->id)
            ->update(['revoked_at' => $now, 'updated_at' => $now]);
        $invite->forceFill(['invited_user_id' => $user->id, 'accepted_at' => $now, 'terms_version' => $version, 'updated_at' => $now])->save();
        $this->terms->handle($user, $personId, $version, $shownLocale);
        $this->audit->audit('call.invite_accepted', $invite, after: ['consult_id' => $invite->consult_id]);

        return $invite->consult_id;
    }
}
