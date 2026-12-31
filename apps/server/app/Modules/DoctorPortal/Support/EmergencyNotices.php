<?php

declare(strict_types=1);

namespace App\Modules\DoctorPortal\Support;

use App\Core\Notify\NotificationLink;
use App\Core\Notify\Notifier;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/** Who hears of an emergency access (plan-WP-19 decision 22, CR-19-04): every admin and every medical lead, but not the human who opened it. */
final readonly class EmergencyNotices
{
    public const string OPENED = 'staff.emergency_access';

    public const string LINK = 'emergency_access';

    /** @var list<string> */
    private const array ROLES = ['ADM', 'ML'];

    public function __construct(private Notifier $notifier) {}

    /** @return list<User> without every login that has the phone number of $opener */
    public static function readers(User $opener): array
    {
        return array_values(User::query()->where('status', 'active')->whereKeyNot($opener->id)
            ->when($opener->phone_hash !== null, static fn ($other) => $other->whereRaw('phone_hash IS DISTINCT FROM (SELECT me.phone_hash FROM users me WHERE me.id = ?)', [$opener->id]))
            ->whereIn('id', DB::table('user_roles as held')->join('roles as r', 'r.id', '=', 'held.role_id')->whereNull('held.revoked_at')->whereIn('r.code', self::ROLES)->select('held.user_id'))
            ->orderBy('id')->get()->all());
    }

    /**
     * Inside the transaction that opens the access: a notice that cannot be written takes the access with it. Names nobody.
     *
     * @throws WorkProblem emergency_nobody_to_tell (409)
     */
    public function opened(User $opener, string $accessId): void
    {
        $readers = self::readers($opener);
        if ($readers === []) {
            throw new WorkProblem('emergency_nobody_to_tell');
        }
        foreach ($readers as $reader) {
            $this->notifier->notify($reader, self::OPENED, [], new NotificationLink(self::LINK, $accessId), once: self::OPENED.":{$accessId}:{$reader->id}");
        }
    }
}
