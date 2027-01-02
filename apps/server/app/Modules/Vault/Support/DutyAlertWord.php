<?php

declare(strict_types=1);

namespace App\Modules\Vault\Support;

use App\Core\Settings\SettingsService;
use App\Core\Ui\AskedAgain;
use App\Models\User;
use App\Modules\Calls\Support\DoctorTalks;
use Illuminate\Routing\Route;
use Inertia\Inertia;
use Inertia\ProvidesInertiaProperties;
use Inertia\RenderContext;

/**
 * The shared prop `dutyAlerts` of the console (walk, finding 48): a dangerous value waits and nobody has taken it. Only for who sits at the
 * desk of the alerts now, and only numbers and times: no person, no kind of value (plan-WP-18 decision 31).
 *
 * It is there only while something waits. A page that asks again gets it only when it names it, and then also a null, because the old word
 * would stay otherwise. A question that fails is reported and leaves the word out: no page may fall over it.
 */
final class DutyAlertWord implements ProvidesInertiaProperties
{
    public const string PROP = 'dutyAlerts';

    /** Once per response factory, as RecoveryCodeNotice::share(). */
    public static function share(): void
    {
        foreach (Inertia::getShared() as $shared) {
            if ($shared instanceof self) {
                return;
            }
        }

        Inertia::share(new self);
    }

    /** @return array{dutyAlerts?: array{waiting: int, newestAt: string, againMinutes: int, isInCall: bool}|null} */
    public function toInertiaProperties(RenderContext $context): array
    {
        $user = $context->request->user();
        $route = $context->request->route();
        $isNamed = AskedAgain::names($context, self::PROP);
        if (! $user instanceof User || $isNamed === false || ! $route instanceof Route || ! in_array('surface:console', $route->gatherMiddleware(), true)) {
            return [];
        }
        $word = rescue(fn (): ?array => self::word($user));

        return $word === null && $isNamed === null ? [] : [self::PROP => $word];
    }

    /** @return array{waiting: int, newestAt: string, againMinutes: int, isInCall: bool}|null */
    private static function word(User $user): ?array
    {
        $alerts = app(OpenAlertCount::class)->onThisPage($user);

        return $alerts?->newestAt === null ? null : [
            'waiting' => $alerts->untaken,
            'newestAt' => $alerts->newestAt->toIso8601ZuluString(),
            // It rings again when the time to take it is over, and again after the same time.
            'againMinutes' => app(SettingsService::class)->int('alerts.critical_ack_minutes'),
            'isInCall' => app(DoctorTalks::class)->now($alerts->seat->doctorId),
        ];
    }
}
