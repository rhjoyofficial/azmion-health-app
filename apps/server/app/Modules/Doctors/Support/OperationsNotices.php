<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Support;

use App\Core\Notify\NotificationLink;
use Illuminate\Support\Facades\DB;

/** Something of this module needs a pair of eyes: one notice in the app to every active operations and admin login. */
final class OperationsNotices
{
    private const string NOT_ERASED = 'staff.doctor_application_not_erased';

    private const string FILES_LEFT = 'accounts.erased_files_left';

    /**
     * An application, or the working data of a doctor who left, could not be erased on its day. Told once for each, however
     * many nights it takes.
     *
     * @param  'doctor_application'|'doctor'  $what  where the link of the notice leads
     */
    public static function notErased(string $doctorId, string $what = 'doctor_application'): void
    {
        $link = new NotificationLink($what, $doctorId);
        DB::transaction(function () use ($link): void {
            // Two runs meet here, so the second one sees the notice of the first: it is written before the lock goes.
            DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', [self::NOT_ERASED.$link->id]);
            $told = DB::table('notifications')->where('template_key', self::NOT_ERASED)
                ->whereRaw('data @> ?::jsonb', [json_encode($link->toArray(), JSON_THROW_ON_ERROR)])->exists();
            if (! $told) {
                foreach (self::staff() as $userId) {
                    DoctorNotices::sendNow($userId, self::NOT_ERASED, link: $link);
                }
            }
        });
    }

    /** An application is erased and a file of it is still in the storage after every try. */
    public static function filesLeft(): void
    {
        foreach (self::staff() as $userId) {
            DoctorNotices::sendAfterCommit($userId, self::FILES_LEFT);
        }
    }

    /** @return list<string> */
    private static function staff(): array
    {
        return array_values(DB::table('users as u')->where('u.account_kind', 'staff')->where('u.status', 'active')
            ->whereExists(fn ($held) => $held->selectRaw('1')->from('user_roles as ur')->join('roles as r', 'r.id', '=', 'ur.role_id')
                ->whereColumn('ur.user_id', 'u.id')->whereNull('ur.revoked_at')->whereIn('r.code', ['OPS', 'ADM']))
            ->orderBy('u.id')->pluck('u.id')->map(fn (mixed $id): string => (string) $id)->all());
    }
}
