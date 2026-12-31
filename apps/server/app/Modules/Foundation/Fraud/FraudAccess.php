<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Fraud;

use App\Core\People\Contracts\Households;
use App\Models\User;
use App\Modules\Foundation\Models\FraudSignal;
use App\Modules\Foundation\Support\PermissionSet;
use Illuminate\Container\Attributes\Tag;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Who sees which lines of misuse, and who may decide (spec/03 "Work the fraud queue", spec/05): operations and admins all of it, finance
 * reads refunds and coupons and decides nothing. A line somebody may not see is a 404. Nobody decides about themselves or their own family.
 */
final readonly class FraudAccess
{
    public const string KEY = 'foundation.fraud.work';

    /** In the order of the filter. */
    public const array SIGNALS = ['many_accounts_one_device', 'repeated_refunds', 'coupon_abuse', 'otp_flood', 'other'];

    private const array OF_FINANCE = ['repeated_refunds', 'coupon_abuse'];

    /** A line about one of these is about no login: anybody can use a number or a network. */
    private const array OF_NOBODY = ['number', 'network'];

    /** @param  iterable<DeviceLogins>  $devices */
    public function __construct(private PermissionSet $permissions, #[Tag(DeviceLogins::TAG)] private iterable $devices, private Households $households) {}

    /** @return list<string> */
    public function signals(User $staff): array
    {
        return match (true) {
            $this->mayDecide($staff) => self::SIGNALS,
            in_array('FIN', $this->permissions->rolesFor($staff), true) => self::OF_FINANCE,
            default => [],
        };
    }

    public function mayDecide(User $staff): bool
    {
        return array_intersect(['OPS', 'ADM'], $this->permissions->rolesFor($staff)) !== [];
    }

    public function find(User $staff, string $id, bool $lock = false): FraudSignal
    {
        $lines = FraudSignal::query()->where('id', Str::isUuid($id) ? $id : throw new NotFoundHttpException)->whereIn('signal', $this->signals($staff));
        if ($lock) {
            $lines->lockForUpdate();
        }

        return $lines->first() ?? throw new NotFoundHttpException;
    }

    /** @return list<string> the logins a line is about; none for a number or a network, which anybody can use */
    public function logins(FraudSignal $line): array
    {
        return match ($line->subject_type) {
            'user', 'users' => [$line->subject_id],
            'device' => $line->device_fingerprint_hash === null ? [] : $this->onDevice($line->device_fingerprint_hash),
            default => [],
        };
    }

    /**
     * Should the line be about somebody, and nobody was found? That is no "it is not my family": nobody can tell, so only an admin decides.
     *
     * @param  list<string>  $logins  those of the line
     */
    public function isNobodyFound(FraudSignal $line, array $logins): bool
    {
        return $logins === [] && ! in_array($line->subject_type, self::OF_NOBODY, true);
    }

    public function isAdmin(User $staff): bool
    {
        return in_array('ADM', $this->permissions->rolesFor($staff), true);
    }

    /** @return list<string> */
    private function onDevice(string $hash): array
    {
        $logins = [];
        foreach ($this->devices as $place) {
            $logins = [...$logins, ...$place->loginsOn($hash)];
        }

        return array_values(array_unique($logins));
    }

    /** @param  list<string>  $logins  those of the line */
    public function isOwnSide(User $staff, FraudSignal $line, array $logins): bool
    {
        if ($line->subject_type === 'number') {
            return is_string($staff->phone_hash) && FraudSubject::id($staff->phone_hash) === $line->subject_id;
        }

        return $this->households->isClose($staff->id, $logins);
    }
}
