<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Http\Support\Tabs;

use App\Models\User;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Policies\DoctorAdminPolicy;
use Illuminate\Http\Request;

/**
 * The tabs of AD-12 with the class that fills each. A group writes its class and the lead adds its line here; a tab with no
 * class yet is named on the page and sent empty.
 */
final class DoctorTabs
{
    /** @var array<string, class-string<DoctorTab>> */
    public const array CLASSES = [
        'profile' => ProfileTab::class,
        'credentials' => CredentialsTab::class,
        'fees' => FeesTab::class,
        'schedule' => ScheduleTab::class,
        'duty' => DutyTab::class,
        'history' => HistoryTab::class,
    ];

    /**
     * Every tab key, with content for the open one only.
     *
     * @return array<string, array<string, mixed>|null>
     */
    public static function props(Request $request, User $reader, Doctor $doctor, ?string $open): array
    {
        $props = array_fill_keys(array_keys(DoctorAdminPolicy::TABS), null);
        $class = $open === null ? null : (self::CLASSES[$open] ?? null);
        if ($open !== null && $class !== null) {
            $props[$open] = app($class)->props($request, $reader, $doctor);
        }

        return $props;
    }
}
