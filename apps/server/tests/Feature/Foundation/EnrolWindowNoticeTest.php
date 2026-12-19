<?php

declare(strict_types=1);

use App\Core\Notify\Models\NotificationTemplate;
use App\Core\Notify\NotifyChannel;
use App\Models\User;
use App\Modules\Foundation\Actions\ConfirmTotp;
use App\Modules\Foundation\Actions\SetPin;
use App\Modules\Foundation\Actions\StartTotpEnrolment;
use App\Modules\Foundation\Models\UserTwoFactor;
use Illuminate\Support\Facades\DB;
use Tests\Support\FactorsFixtures;
use Tests\Support\FlowsFixtures;

// plan-WP-07 R7: every use of an admin-opened enrolment window (the first PIN, or the authenticator, of a staff or
// doctor account) sends a notice to every active admin. Not when no window was open.

const ENROL_NOTICE = 'security.enrol_window_used';
const ENROL_NEW_PIN = '507218';

beforeEach(function (): void {
    $this->clock = FlowsFixtures::boot();
    $this->admin = FactorsFixtures::user(['ADM']);
    $this->otherAdmin = FactorsFixtures::user(['ADM']);
    $this->lockedAdmin = FactorsFixtures::user(['ADM']);
    $this->lockedAdmin->forceFill(['status' => 'locked'])->save();
});

function enrolNotices(User $user): int
{
    return DB::table('notifications')->where('user_id', $user->id)->where('template_key', ENROL_NOTICE)->count();
}

/** A staff or doctor login without a PIN whose enrolment window an admin opened until tomorrow. */
function enrolWindowOpenFor(array $roles, User $admin): User
{
    $user = FactorsFixtures::user($roles, pin: null);
    UserTwoFactor::query()->where('user_id', $user->id)->update(['enrol_until' => '2027-01-16 06:00:00+00', 'enrol_opened_by' => $admin->id]);

    return $user->refresh();
}

it('has a published in_app template in Bangla and English', function (): void {
    foreach (['bn', 'en'] as $locale) {
        expect(NotificationTemplate::query()->publishedFor(ENROL_NOTICE, NotifyChannel::InApp, $locale)->exists())->toBeTrue($locale);
    }
});

it('tells every active admin, once each, when a first PIN uses the window', function (): void {
    $staff = enrolWindowOpenFor(['OPS'], $this->admin);

    app(SetPin::class)->handle($staff, ENROL_NEW_PIN, ENROL_NEW_PIN);

    expect(enrolNotices($this->admin))->toBe(1)
        ->and(enrolNotices($this->otherAdmin))->toBe(1)
        ->and(enrolNotices($this->lockedAdmin))->toBe(0)
        ->and(enrolNotices($staff))->toBe(0)
        ->and(UserTwoFactor::query()->where('user_id', $staff->id)->value('enrol_until'))->toBeNull();
});

it('tells every active admin when the authenticator enrolment uses the window', function (): void {
    $doctor = enrolWindowOpenFor(['DOC'], $this->admin);
    $secret = app(StartTotpEnrolment::class)->handle($doctor)['secret'];

    app(ConfirmTotp::class)->handle($doctor, FactorsFixtures::totpCode(secret: $secret));

    expect(enrolNotices($this->admin))->toBe(1)
        ->and(enrolNotices($this->otherAdmin))->toBe(1)
        ->and(enrolNotices($this->lockedAdmin))->toBe(0);
});

it('tells nobody when no window was open (a first PIN without one, or an authenticator change)', function (): void {
    $staff = FactorsFixtures::user(['OPS'], pin: null);
    UserTwoFactor::query()->where('user_id', $staff->id)->delete();
    app(SetPin::class)->handle($staff, ENROL_NEW_PIN, ENROL_NEW_PIN);

    $doctor = FactorsFixtures::user(['DOC']);
    $secret = app(StartTotpEnrolment::class)->handle($doctor)['secret'];
    app(ConfirmTotp::class)->handle($doctor, FactorsFixtures::totpCode(secret: $secret));

    expect(DB::table('notifications')->where('template_key', ENROL_NOTICE)->count())->toBe(0);
});

it('tells nobody when the change rolls back', function (): void {
    $staff = enrolWindowOpenFor(['OPS'], $this->admin);

    try {
        DB::transaction(function () use ($staff): void {
            app(SetPin::class)->handle($staff, ENROL_NEW_PIN, ENROL_NEW_PIN);
            throw new RuntimeException('rolled back');
        });
    } catch (RuntimeException) {
    }

    expect(DB::table('notifications')->where('template_key', ENROL_NOTICE)->count())->toBe(0);
});
