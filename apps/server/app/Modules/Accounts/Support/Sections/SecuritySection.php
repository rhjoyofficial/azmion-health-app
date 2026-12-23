<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support\Sections;

use App\Core\Audit\AuditActorReader;
use App\Core\DataRights\ErasureContext;
use App\Core\DataRights\ErasureReport;
use App\Core\DataRights\ExportBundle;
use App\Core\DataRights\PersonDataSection;
use App\Core\Database\Casts\Bytea;
use App\Core\Database\Casts\PgArray;
use App\Core\Notify\Models\Notification;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Models\PhoneChangeEvidence;
use App\Modules\Accounts\Models\PhoneChangeRequest;
use App\Modules\Accounts\Support\Erasure\ErasureLog;
use App\Modules\Accounts\Support\FamilyNames;
use App\Modules\Accounts\Support\OpenMoves;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * `foundation.security` (plan-WP-08 decisions 30 and 31): the login of the person, if they have one: its number, since
 * when, the devices it is signed in on and its number changes. Never a PIN, a token, a hash, an address of a device or
 * the security log. ExportDataJob asks this section only when the login itself asked for the export: a family manager
 * does not get the devices or the number of someone else's login (decision 48 gives them no such field).
 */
final class SecuritySection implements PersonDataSection
{
    public const string KEY = 'foundation.security';

    /** Notices about a cared-for person that name the caregiver. */
    private const array CAREGIVER_NOTICES = ['accounts.caregiver_link_active', 'accounts.caregiver_link_ended'];

    /** Notices that name a family, and so perhaps the first name of who made it. */
    private const array FAMILY_NOTICES = ['accounts.holder_transferred', 'accounts.family_member_removed'];

    public function __construct(
        private readonly OpenMoves $moves,
        private readonly AuditActorReader $trail,
        private readonly SettingsService $settings,
        private readonly Clock $clock,
    ) {}

    public function key(): string
    {
        return self::KEY;
    }

    public function tables(): array
    {
        return [
            'users', 'user_roles', 'user_two_factor', 'device_sessions', 'sessions', 'personal_access_tokens', 'auth_tickets', 'otp_codes', 'auth_events',
            'phone_change_requests', 'idempotency_keys', 'notifications', 'message_logs', 'access_logs', AuditActorReader::TABLE, 'deletion_logs',
        ];
    }

    public function export(string $personId, ExportBundle $bundle): void
    {
        $part = new SectionPart;
        $userId = Person::query()->whereKey($personId)->value('user_id');
        $user = is_string($userId) ? User::query()->find($userId) : null;
        if ($user !== null) {
            $part->line('phone', is_string($user->phone_enc) ? $user->phone_enc : null)
                ->line('account_since', SectionPart::day($user->created_at));
            $roles = DB::table('user_roles as ur')->join('roles as r', 'r.id', '=', 'ur.role_id')->where('ur.user_id', $user->id)->whereNull('ur.revoked_at')
                ->orderBy('r.code')->distinct()->get(['r.code', 'r.name_bn', 'r.name_en']);
            $part->line('roles', ...array_map(fn (object $role): string => "{$role->name_bn} ({$role->name_en})", $roles->all()));
            $devices = DB::table('device_sessions')->where('user_id', $user->id)->whereNull('revoked_at')->orderBy('created_at')->orderBy('id')
                ->get(['device_name', 'platform', 'app', 'created_at', 'last_seen_at']);
            foreach ($devices as $device) {
                $part->line('device', (string) ($device->device_name ?? $device->platform), (string) $device->app, SectionPart::word('since'), SectionPart::day($device->created_at),
                    $device->last_seen_at === null ? null : SectionPart::word('last_seen'), SectionPart::day($device->last_seen_at));
            }
            $changes = DB::table('phone_change_requests')->where('user_id', $user->id)->orderBy('created_at')->orderBy('id')->get(['status', 'created_at', 'completed_at']);
            foreach ($changes as $change) {
                $part->line('phone_change', SectionPart::word('status.'.$change->status), SectionPart::day($change->created_at), SectionPart::day($change->completed_at));
            }
        }

        $bundle->put(self::KEY, $part->toArray());
    }

    public function erase(string $personId, ErasureContext $ctx): ErasureReport
    {
        $report = new ErasureReport;
        $name = (string) Person::query()->whereKey($personId)->value('display_name');
        $user = $ctx->userId === null ? null : User::query()->findOrFail($ctx->userId);
        if ($user !== null) {
            $this->loginThatTombstoneLoginEmpties($user, $report);
            $this->numberMoves($user, $ctx, $report);
            $report->deleted('idempotency_keys', ErasureLog::delete($ctx, 'idempotency_keys', 'DELETE FROM idempotency_keys WHERE user_id = ? RETURNING id', [$user->id]));
        }

        $notices = ErasureLog::delete($ctx, 'notifications', 'DELETE FROM notifications WHERE user_id = ? OR person_id = ? RETURNING id', [$ctx->userId, $personId]);
        $report->deleted('notifications', $notices + $this->otherPeoplesNotices($personId, $user, FamilyNames::namesOf($name), $ctx));

        $hash = $user === null ? null : self::phoneHash($user->id);
        $report->kept('message_logs', $hash === null ? 0 : DB::table('message_logs')->where('to_hash', $hash)->count(), 'no name in the text, retention.message_logs.days, plan-WP-08 decision 33 (R20)');
        $report->kept('access_logs', DB::table('access_logs')->where('person_id', $personId)->count(), 'who opened the record, retention.access_logs.years, plan-WP-08 decision 31');
        $report->kept(AuditActorReader::TABLE, $user === null ? 0 : $this->trail->countOf($user->id), 'personal values are keyed hashes, retention.audit_logs.years, plan-WP-08 decision 33 (R20)');
        $report->kept('deletion_logs', DB::table('deletion_logs')->where('person_id', $personId)->count(), 'the proof of the erasure, retention.deletion_logs.years, plan-WP-08 decision 33');

        return $report;
    }

    /**
     * What EraseAccount leaves to its one call of TombstoneLogin, right after the sections: counted here, before it is gone.
     * That Action writes the log rows of what it deletes; web sessions and app tokens have no uuid and so no row.
     */
    private function loginThatTombstoneLoginEmpties(User $user, ErasureReport $report): void
    {
        $count = fn (string $table): int => DB::table($table)->where('user_id', $user->id)->count();
        $hash = self::phoneHash($user->id);
        $report->anonymised('users', 1, ['phone_enc', 'phone_hash', 'frozen_phone_hash', 'email', 'pin_hash']);
        $report->anonymised('user_two_factor', $count('user_two_factor'), ['secret_enc', 'pending_secret_enc', 'recovery_codes_enc']);
        $report->kept('user_roles', $count('user_roles'), 'revoked; the record of who held which role, plan-WP-08 decision 31');
        $report->kept('auth_events', $count('auth_events'), 'the security log, retention.auth_events.days, plan-WP-08 decision 33');
        $report->deleted('device_sessions', $count('device_sessions'));
        $report->deleted('sessions', $count('sessions'));
        $report->deleted('personal_access_tokens', DB::table('personal_access_tokens')->where('tokenable_type', $user->getMorphClass())->where('tokenable_id', $user->id)->count());
        $report->deleted('auth_tickets', $count('auth_tickets'));
        $report->deleted('otp_codes', $hash === null ? 0 : DB::table('otp_codes')->where('phone_hash', $hash)->count());
    }

    /**
     * The number moves of the login (R20): open ones end, no number stays readable, the ID photos go, and so do the rows.
     * Only a completed one inside the reuse block stays, two keyed hashes, so that nobody signs up with the old number
     * early; PurgePhoneMoveEvidenceJob deletes it when the block ends.
     */
    private function numberMoves(User $user, ErasureContext $ctx, ErasureReport $report): void
    {
        $this->moves->reject($this->moves->lock($user->id), 'account deleted');

        $photos = PhoneChangeEvidence::query()->whereIn('request_id', PhoneChangeRequest::query()->select('id')->where('user_id', $user->id));
        $report->files(array_values((clone $photos)->pluck('file_id')->map(strval(...))->all()));
        $report->deleted('phone_change_evidence', ErasureLog::delete($ctx, 'phone_change_evidence',
            'DELETE FROM phone_change_evidence e USING phone_change_requests r WHERE r.id = e.request_id AND r.user_id = ? RETURNING e.id', [$user->id]));

        $blockedSince = $this->clock->now()->subDays($this->settings->int('accounts.number_reuse_block_days'))->format('Y-m-d H:i:s.uP');
        $report->deleted('phone_change_requests', ErasureLog::delete($ctx, 'phone_change_requests',
            "DELETE FROM phone_change_requests WHERE user_id = ? AND NOT (status = 'completed' AND completed_at > ?) RETURNING id", [$user->id, $blockedSince]));
        ErasureLog::anonymise($ctx, 'phone_change_requests', 'UPDATE phone_change_requests SET new_phone_enc = NULL WHERE user_id = ? AND new_phone_enc IS NOT NULL RETURNING id', [$user->id]);
        $report->kept('phone_change_requests', DB::table('phone_change_requests')->where('user_id', $user->id)->count(), 'keyed hashes only, until accounts.number_reuse_block_days ends, plan-WP-08 decision 33 (R20)');
    }

    /**
     * Notices in the hands of others that name this person and carry somebody else's person_id or none (finding L11 of
     * RW8A-SEC): the caregiver in a caregiver notice, and the first name in the name of a family.
     *
     * @param  list<string>  $names
     */
    private function otherPeoplesNotices(string $personId, ?User $user, array $names, ErasureContext $ctx): int
    {
        if ($user === null) {
            return 0;
        }
        $links = DB::table('caregiver_links')->where('caregiver_user_id', $user->id)->pluck('person_id', 'id')->map(strval(...))->all();
        $groups = DB::table('family_members')->select('family_group_id')->where('person_id', $personId);
        $neighbours = DB::table('persons')->whereNotNull('user_id')->where('user_id', '<>', $user->id)
            ->whereIn('id', DB::table('family_members')->select('person_id')->whereIn('family_group_id', $groups))->pluck('user_id')->all();

        $ids = [];
        $asked = Notification::query()->where(fn (Builder $any) => $any
            ->where(fn (Builder $care) => $care->whereIn('template_key', self::CAREGIVER_NOTICES)->whereIn('person_id', array_values(array_unique($links))))
            ->orWhere(fn (Builder $family) => $family->whereIn('template_key', self::FAMILY_NOTICES)->whereIn('user_id', $neighbours)));
        foreach ($asked->orderBy('id')->cursor() as $notice) {
            // The link of the notice is surer than the name, which may have been changed since.
            if (isset($links[$notice->data['id'] ?? '']) || FamilyNames::mentions($notice->title.' '.$notice->body_enc, $names)) {
                $ids[] = (string) $notice->id;
            }
        }

        return $ids === [] ? 0 : ErasureLog::delete($ctx, 'notifications', 'DELETE FROM notifications WHERE id = ANY (?::uuid[]) RETURNING id', [PgArray::literal($ids)]);
    }

    /** The keyed hash of the number as a value for a query, or null for a login without one. */
    private static function phoneHash(string $userId): ?string
    {
        $hex = data_get(DB::selectOne("SELECT encode(phone_hash, 'hex') AS h FROM users WHERE id = ?", [$userId]), 'h');

        return is_string($hex) ? Bytea::literal((string) hex2bin($hex)) : null;
    }
}
