<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Http\ETag;
use App\Core\Notify\Models\NotificationTemplate;
use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Doctors\Actions\Roster\Swap\AnswerShiftSwap;
use App\Modules\Doctors\Actions\Roster\Swap\DecideShiftSwap;
use App\Modules\Doctors\Actions\Roster\Swap\RequestShiftSwap;
use App\Modules\Doctors\Enums\SwapKind;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\DutyShift;
use App\Modules\Doctors\Models\DutyShiftSwapRequest;

/** Swap and give-up requests (plan-WP-11 decision 45, group E2), on top of RosterFixtures. */
final class SwapFixtures
{
    /** The five notices of group E2; their real words are seeded by NotificationTemplateSeeder. */
    public const array NOTICES = ['doctor.shift_swap_asked', 'doctor.shift_swap_answered', 'doctor.shift_swap_decided', 'doctor.shift_swap_closed', 'staff.shift_swap_waiting'];

    public static function boot(): TestClock
    {
        $clock = RosterFixtures::boot();
        foreach (self::NOTICES as $key) {
            foreach (['bn', 'en'] as $locale) {
                if (! NotificationTemplate::query()->where(['key' => $key, 'channel' => 'in_app', 'locale' => $locale])->exists()) {
                    NotificationTemplate::query()->create([
                        'key' => $key, 'channel' => 'in_app', 'locale' => $locale, 'version' => 1, 'status' => 'published',
                        'title' => 'Swap', 'body' => '{{date}} {{time}}', 'edited_by' => NotificationTemplate::SEEDED_BY,
                    ]);
                }
            }
        }

        return $clock;
    }

    /** $from asks to hand the seat to $to, or gives it up when nobody is named. */
    public static function ask(DutyShift $shift, Doctor $from, ?Doctor $to = null, ?string $note = null): DutyShiftSwapRequest
    {
        return app(RequestShiftSwap::class)->handle(RosterFixtures::login($from), $shift, $to === null ? SwapKind::GiveUp : SwapKind::Swap, $to?->id, $note);
    }

    /** The named colleague answers from a page that is up to date. */
    public static function answer(DutyShiftSwapRequest $request, Doctor $by, bool $accepts = true): DutyShiftSwapRequest
    {
        return app(AnswerShiftSwap::class)->handle(RosterFixtures::login($by), self::read($request), $accepts, self::version($request));
    }

    /** $version: of the page the decider reads; one that is up to date when it is not given. */
    public static function approve(User $by, DutyShiftSwapRequest $request, ?Doctor $to = null, ?string $reason = 'Fits', ?string $version = null): DutyShiftSwapRequest
    {
        return app(DecideShiftSwap::class)->handle($by, self::read($request), true, $to?->id, $reason, $version ?? self::version($request));
    }

    public static function decline(User $by, DutyShiftSwapRequest $request, ?string $reason = 'Nobody is free', ?string $version = null): DutyShiftSwapRequest
    {
        return app(DecideShiftSwap::class)->handle($by, self::read($request), false, null, $reason, $version ?? self::version($request));
    }

    /** Asked and accepted: it waits for a decision. */
    public static function accepted(DutyShift $shift, Doctor $from, Doctor $to): DutyShiftSwapRequest
    {
        return self::answer(self::ask($shift, $from, $to), $to);
    }

    /** As a new visit reads it: on the connection of the caller, which matters in a race. */
    public static function read(DutyShiftSwapRequest $request): DutyShiftSwapRequest
    {
        return DutyShiftSwapRequest::query()->findOrFail($request->id);
    }

    public static function version(DutyShiftSwapRequest $request): string
    {
        return (string) ETag::of('duty_shift_swap_requests', $request->id);
    }
}
