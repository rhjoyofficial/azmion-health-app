<?php

declare(strict_types=1);

namespace App\Modules\DoctorPortal\Support;

use App\Core\Notify\NotificationLink;
use App\Core\Notify\Notifier;
use App\Core\Time\Clock;
use App\Core\Time\DateFormat;
use App\Core\Time\DhakaTime;
use App\Models\User;
use App\Modules\Accounts\Support\PersonSide;
use App\Modules\Accounts\Support\Scope;
use App\Modules\Foundation\Support\EmergencyCase;
use App\Modules\Foundation\Support\EmergencyReviews;
use Illuminate\Support\Facades\DB;

/** Who hears of an emergency access (plan-WP-19 decision 22, CR-19-04): every admin and every medical lead, but not the human who opened it. */
final readonly class EmergencyNotices
{
    public const string OPENED = 'staff.emergency_access';

    public const string LATE = 'staff.emergency_access_late';

    /** To the person and the managers of the family, when the window has ended. */
    public const string ENDED = 'record.emergency_opened';

    public const string LINK = 'emergency_access';

    /** @var list<string> */
    private const array ROLES = ['ADM', 'ML'];

    public function __construct(private Notifier $notifier, private EmergencyReviews $reviews, private PersonSide $side, private Clock $clock) {}

    /** @return list<User> without every login that has the phone number of $opener */
    public static function readers(?User $opener = null): array
    {
        return array_values(User::query()->where('status', 'active')
            ->when($opener !== null, static fn ($other) => $other->whereKeyNot($opener?->id))
            ->when($opener?->phone_hash !== null, static fn ($other) => $other->whereRaw('phone_hash IS DISTINCT FROM (SELECT me.phone_hash FROM users me WHERE me.id = ?)', [$opener?->id]))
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

    /** Once a day to each reader who has a late one to look at; none that they opened themselves is counted. */
    public function late(): void
    {
        $day = DhakaTime::date($this->clock->now());
        foreach (self::readers() as $reader) {
            $count = $this->reviews->lateFor($reader);
            if ($count > 0) {
                $this->notifier->notify($reader, self::LATE, ['count' => $count], once: self::LATE.":{$day}:{$reader->id}");
            }
        }
    }

    /** Inside the transaction that marks it as told. No caregiver: they cannot open the page that says who looked. */
    public function ended(EmergencyCase $case): void
    {
        $at = $case->openedAt;
        foreach (User::query()->whereKey($this->side->userIds($case->personId, Scope::Manage))->orderBy('id')->get() as $user) {
            $this->notifier->notify($user, self::ENDED, ['date' => DateFormat::date($at), 'time' => DateFormat::time($at)], new NotificationLink('record_access', $case->id), $case->personId, once: self::ENDED.":{$case->id}:{$user->id}");
        }
    }
}
