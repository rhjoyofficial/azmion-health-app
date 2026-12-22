<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use App\Core\Database\Casts\Bytea;
use App\Core\Time\DhakaTime;
use App\Models\User;
use App\Modules\Accounts\Models\PhoneChangeRequest;
use App\Modules\Foundation\Actions\RecordSecurityEvent;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The mark of a wrong move (plan-WP-08 decision 37, the way back): `users.frozen_phone_hash`, the number a locked patient
 * account left and may get back. Two things set it: the link that number got after the move (FreezeFromLink), and an admin
 * who found the account by that number (LockForReturn). A plain staff lock never does. The unlock (UnlockAccount), the
 * return of the number and an erasure clear it; the table lets it stand on a locked account only.
 */
final class ReturnMark
{
    /** auth_events.event */
    public const string BY_LINK = 'frozen_by_link';

    public const string BY_ADMIN = 'frozen_by_admin';

    public function __construct(private readonly RecordSecurityEvent $events) {}

    /**
     * Marks $phoneHash on the account, in the transaction that locked it. With two such numbers the one it left EARLIER
     * stands, in whatever order they come: a thief who moved the account twice also has a link of the number in between.
     */
    public function set(string $userId, string $phoneHash, string $by): void
    {
        $account = User::query()->findOrFail($userId);
        $left = self::moveFrom($userId, $phoneHash);
        // Only a number the account has left can come back to it; the accounts of staff and doctors have no way back.
        if ($account->account_kind !== 'patient' || $left === null || hash_equals((string) $account->phone_hash, $phoneHash)) {
            return;
        }
        $standing = $account->frozen_phone_hash === null ? null : self::moveFrom($userId, $account->frozen_phone_hash);
        if ($standing !== null && [$standing->completed_at, $standing->id] <= [$left->completed_at, $left->id]) {
            return;
        }
        $account->forceFill(['frozen_phone_hash' => $phoneHash])->save();
        $this->events->handle($account, $by);
    }

    /** An open way back whose number is still the mark: only this kind of request opens, waits or is decided while the mark stands. */
    public static function stands(PhoneChangeRequest $request): bool
    {
        return $request->returns && in_array($request->status, ['pending', 'verified'], true)
            && User::query()->whereKey($request->user_id)->where('frozen_phone_hash', Bytea::literal((string) $request->getAttribute('new_phone_hash')))->exists();
    }

    /** The move by which the account left this number (the last one, when it left it more than once). */
    public static function moveFrom(string $userId, string $phoneHash): ?PhoneChangeRequest
    {
        return PhoneChangeRequest::query()->where('user_id', $userId)->where('old_phone_hash', Bytea::literal($phoneHash))
            ->where('status', 'completed')->whereNotNull('completed_at')->orderByDesc('completed_at')->orderByDesc('id')->first();
    }

    /**
     * What the lock of a locked account is, for the staff pages: null when it is not locked.
     *
     * @return array{for: string, by: string|null, at: string|null}|null AccountLock of types/admin-pages.d.ts
     */
    public static function lockOf(User $account): ?array
    {
        if ($account->status !== 'locked') {
            return null;
        }
        if ($account->frozen_phone_hash === null) {
            return ['for' => 'staff', 'by' => null, 'at' => null];
        }

        return ['for' => 'left_number', ...self::lastSet($account->id)];
    }

    /**
     * Who marked the account last, and when; null for both once the security events of that time are pruned.
     *
     * @return array{by: string|null, at: string|null}
     */
    public static function lastSet(string $userId): array
    {
        $event = DB::table('auth_events')->where('user_id', $userId)->whereIn('event', [self::BY_LINK, self::BY_ADMIN])
            ->orderByDesc('occurred_at')->orderByDesc('id')->first(['event', 'occurred_at']);

        return $event === null ? ['by' => null, 'at' => null] : [
            'by' => $event->event === self::BY_LINK ? 'link' : 'admin',
            'at' => DhakaTime::toDhaka(CarbonImmutable::parse((string) $event->occurred_at))->toIso8601String(),
        ];
    }

    /** The move a way back undoes; null for every other request. */
    public static function undoes(PhoneChangeRequest $request): ?PhoneChangeRequest
    {
        return $request->returns ? self::moveFrom($request->user_id, (string) $request->getAttribute('new_phone_hash')) : null;
    }
}
