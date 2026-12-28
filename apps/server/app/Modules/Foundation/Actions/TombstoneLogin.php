<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Actions;

use App\Core\Database\Casts\Bytea;
use App\Core\DataRights\ErasureRun;
use App\Core\Notify\EndMessagesOf;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Foundation\Support\DeviceSessionRevoker;
use App\Modules\Foundation\Support\SecondStepLock;
use App\Modules\Foundation\Support\TwoStepForcer;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * The login half of every erasure (plan-WP-08 decision 33, hand-over 8.2 of plan-WP-11): ONE shape for an erased
 * `users` row, whoever erases (EraseAccount for a patient, WP-11 for a doctor applicant). Runs in the caller's
 * transaction, after the user row lock: every role revoked (two-step forced on by the forcer, WP-07 B7), every device
 * session revoked and its tokens deleted, then the device sessions, web sessions, auth tickets and the phone's codes
 * deleted, the two-step secrets cleared, and the row emptied (`status = 'erased'`). One `deletion_logs` row per row it
 * deleted, and one for the tombstoned login, all with the run's values. A login that still holds a person is refused
 * unless the run names that person: only EraseAccount makes such a run (RulesTest). It sends nothing itself;
 * SecurityNotices re-reads the account after commit and tells an erased one nothing.
 *
 * Its messages end here too (EndMessagesOf), so nothing of the login stays in the message log whoever erases. In EraseAccount the
 * section of the login did it before; this then finds only what was written since.
 */
final class TombstoneLogin
{
    public function __construct(
        private readonly SecondStepLock $lock,
        private readonly RevokeRole $revokeRole,
        private readonly TwoStepForcer $forcer,
        private readonly DeviceSessionRevoker $devices,
        private readonly EndMessagesOf $messages,
        private readonly Clock $clock,
    ) {}

    public function handle(User $user, ErasureRun $run): void
    {
        DB::transaction(function () use ($user, $run): void {
            $this->lock->lockUser($user->id);
            $personId = DB::table('persons')->where('user_id', $user->id)->value('id');
            if ($personId !== null && $run->personId !== strtolower((string) $personId)) {
                throw new LogicException('this login still holds a person: only the erasure of that person tombstones it');
            }
            // Read as hex: PDO hands a bytea back as a stream.
            $phoneHex = DB::selectOne("SELECT encode(phone_hash, 'hex') AS h FROM users WHERE id = ?", [$user->id])?->h;
            $phoneHash = is_string($phoneHex) ? hex2bin($phoneHex) : null;

            $codes = DB::table('user_roles')->join('roles', 'roles.id', '=', 'user_roles.role_id')
                ->where('user_roles.user_id', $user->id)->whereNull('user_roles.revoked_at')
                ->distinct()->orderBy('roles.code')->pluck('roles.code');
            foreach ($codes as $code) {
                $this->revokeRole->handle($user, (string) $code);
            }
            $this->forcer->apply($user);
            $this->devices->revokeAll($user->id);

            $deleted = [
                'auth_tickets' => $this->deleteReturning('DELETE FROM auth_tickets WHERE user_id = ? RETURNING id', [$user->id]),
                'device_sessions' => $this->deleteReturning('DELETE FROM device_sessions WHERE user_id = ? RETURNING id', [$user->id]),
                'otp_codes' => ! is_string($phoneHash) ? [] : $this->deleteReturning('DELETE FROM otp_codes WHERE phone_hash = ? RETURNING id', [Bytea::literal($phoneHash)]),
            ];
            DB::table('personal_access_tokens')->where('tokenable_type', $user->getMorphClass())->where('tokenable_id', $user->id)->delete();
            DB::table('sessions')->where('user_id', $user->id)->delete();
            DB::table('user_two_factor')->where('user_id', $user->id)
                ->update([
                    // A TOTP row may not lose its secret (user_two_factor_totp_secret_check): the method falls back to the
                    // PIN, which the emptied row no longer has either, so nothing is left to sign in with.
                    'method' => 'pin', 'secret_enc' => null, 'pending_secret_enc' => null, 'recovery_codes_enc' => null,
                    'totp_last_step' => null, 'updated_at' => $this->lock->time($this->clock->now()),
                ]);

            $now = $this->lock->time($this->clock->now());
            DB::update("UPDATE users SET phone_enc = NULL, phone_hash = NULL, frozen_phone_hash = NULL, email = NULL, pin_hash = NULL, status = 'erased',
                erased_at = ?, updated_at = ? WHERE id = ?", [$now, $now, $user->id]);

            $ended = $this->messages->erased($run->personId, $user->id, is_string($phoneHash) ? $phoneHash : null);
            $deleted['message_logs'] = $ended['deleted'];
            foreach ([...$ended['emptied'], ...$ended['held']] as $id) {
                $this->log($run, 'message_logs', $id, 'anonymised');
            }

            foreach ($deleted as $table => $ids) {
                foreach ($ids as $id) {
                    $this->log($run, $table, $id, 'deleted');
                }
            }
            $this->log($run, 'users', $user->id, 'tombstoned');
        });
    }

    /**
     * @param  list<mixed>  $bindings
     * @return list<string>
     */
    private function deleteReturning(string $sql, array $bindings): array
    {
        return array_values(array_map(fn (object $row): string => (string) data_get($row, 'id'), DB::select($sql, $bindings)));
    }

    private function log(ErasureRun $run, string $table, string $recordId, string $method): void
    {
        DB::insert('INSERT INTO deletion_logs (data_type, record_id, person_id, method, trigger, rule_key, rule_value, files_deleted, job_run_id, deleted_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, 0, ?, now())', [
            $table, $recordId, $run->personId, $method, $run->trigger, $run->ruleKey, $run->ruleValue, $run->jobRunId,
        ]);
    }
}
