<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Accounts\Actions\FreezeFromLink;
use App\Modules\Doctors\Actions\Review\UnlockDoctorLogin;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Support\RecoveryPairRule;
use App\Modules\Foundation\Actions\LockAccount;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;
use Tests\Support\RecoveryFixtures as Recovery;
use Tests\Support\ReviewFixtures;

/*
 * The alarm of the owner is not answered by the admin it is about (plan-WP-11 decision 50): a login that was locked after a
 * change of the number is opened, given a new PIN or moved to one more number by another admin only, however much time went by.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    $this->one = AccessFixtures::staff(['ADM'], 'Admin One');
    $this->two = AccessFixtures::staff(['ADM'], 'Admin Two');
    $this->doctor = Recovery::doctor();
});

/** The last link "this was not me" that went to this number is used. */
function wp11r5_alarm(string $oldNumber): void
{
    $texts = AccessFixtures::texts($oldNumber, 'security.phone_change_not_me');
    preg_match('#/freeze/([A-Za-z0-9_-]{43})#', (string) end($texts), $match);
    app(FreezeFromLink::class)->handle($match[1]);
}

/** Admin One moves the number, and the owner locks the login 30 hours later: the window of the two admins is over by then. */
function wp11r5_frozenLate(): void
{
    Recovery::change(test()->one, test()->doctor);
    test()->clock->advance('+30 hours');
    wp11r5_alarm(Recovery::OLD);
    expect(wp11r5_status(test()->doctor))->toBe('locked');
}

function wp11r5_unlock(User $by, Doctor $doctor): void
{
    AccessFixtures::signIn($by);
    app(UnlockDoctorLogin::class)->handle($by, $doctor->id, 'Called back, it was the doctor', RecoveryPairRule::lockVersion($doctor->id));
}

function wp11r5_status(Doctor $doctor): string
{
    return (string) $doctor->user->refresh()->status;
}

dataset('later', ['30 hours after the change' => ['+0 seconds'], '80 hours after it' => ['+50 hours'], 'weeks after it' => ['+30 days']]);

it('keeps the login locked for the admin who moved the number, and opens it for another one', function (string $later): void {
    wp11r5_frozenLate();
    $this->clock->advance($later);
    $count = DB::table('audit_logs')->count();

    expect(ReviewFixtures::refusal(fn () => wp11r5_unlock($this->one, $this->doctor)))->toBe(['unlock_other_admin', 409])
        ->and(wp11r5_status($this->doctor))->toBe('locked')
        ->and(DB::table('audit_logs')->count())->toBe($count);

    wp11r5_unlock($this->two, $this->doctor);
    expect(wp11r5_status($this->doctor))->toBe('active');
})->with('later');

it('says no as well when the time of the lock is not kept any more', function (): void {
    wp11r5_frozenLate();
    DB::table('auth_events')->where('user_id', $this->doctor->user_id)->where('event', 'account_locked')->delete();

    expect(ReviewFixtures::refusal(fn () => wp11r5_unlock($this->one, $this->doctor)))->toBe(['unlock_other_admin', 409])
        ->and(ReviewFixtures::refusal(fn () => Recovery::reset($this->one, $this->doctor)))->toBe(['second_admin_required', 409]);
    wp11r5_unlock($this->two, $this->doctor);
    expect(wp11r5_status($this->doctor))->toBe('active');
});

it('gives no new PIN to a locked login by the admin who moved its number', function (string $later): void {
    wp11r5_frozenLate();
    $this->clock->advance($later);
    $before = [Recovery::factors($this->doctor), Recovery::marks($this->doctor)];

    expect(ReviewFixtures::refusal(fn () => Recovery::reset($this->one, $this->doctor)))->toBe(['second_admin_required', 409])
        ->and([Recovery::factors($this->doctor), Recovery::marks($this->doctor)])->toBe($before);

    // Another admin may, and the login stays locked until somebody unlocks it.
    Recovery::reset($this->two, $this->doctor);
    expect(Recovery::factors($this->doctor))->not->toBe($before[0])
        ->and(wp11r5_status($this->doctor))->toBe('locked');
})->with('later');

it('lets the same admin again once another one has answered the alarm', function (): void {
    wp11r5_frozenLate();
    wp11r5_unlock($this->two, $this->doctor);

    expect(Recovery::reset($this->one, $this->doctor))->toBeFalse();
});

it('is not got round with one more change of the number', function (): void {
    wp11r5_frozenLate();
    $this->clock->advance('+50 hours');
    $marks = Recovery::marks($this->doctor);

    // The lock would be older than the last change, and so no longer speak against the admin who made it.
    expect(ReviewFixtures::refusal(fn () => Recovery::change($this->one, $this->doctor, '01833-333333')))->toBe(['second_admin_required', 409])
        ->and($this->doctor->user->refresh()->phone_enc)->toBe(Recovery::NEW)
        ->and(Recovery::marks($this->doctor))->toBe($marks);

    // Another admin puts the right number back and opens the login.
    Recovery::change($this->two, $this->doctor, Recovery::OLD);
    wp11r5_unlock($this->two, $this->doctor);
    expect([wp11r5_status($this->doctor), $this->doctor->user->phone_enc])->toBe(['active', Recovery::OLD]);
});

it('does not count a lock from before the change against the admin who made it, until the owner speaks up', function (): void {
    AccessFixtures::signIn($this->two);
    app(LockAccount::class)->handle($this->two, $this->doctor->user_id, 'Phone reported stolen');
    $this->clock->advance('+1 second');
    Recovery::change($this->one, $this->doctor);
    wp11r5_unlock($this->one, $this->doctor);
    expect(wp11r5_status($this->doctor))->toBe('active');

    // Locked, moved, and then the link on the old number: the login was locked already, and the alarm counts all the same.
    app(LockAccount::class)->handle($this->two, $this->doctor->user_id, 'Phone reported stolen');
    $this->clock->advance('+1 second');
    Recovery::change($this->one, $this->doctor, '01833-333333');
    $this->clock->advance('+30 hours');
    wp11r5_alarm(Recovery::NEW);
    expect(ReviewFixtures::refusal(fn () => wp11r5_unlock($this->one, $this->doctor)))->toBe(['unlock_other_admin', 409]);
});

it('speaks of no time in the words of the refusals', function (string $locale, string $time): void {
    $words = json_decode((string) file_get_contents(lang_path("json/doctors_admin/{$locale}.json")), true, flags: JSON_THROW_ON_ERROR);

    foreach (['problem.unlock_other_admin', 'problem.second_admin_required', 'account.unlock.body'] as $key) {
        expect($words["doctors_admin.{$key}"])->not->toContain($time);
    }
})->with([['en', 'short time'], ['bn', 'একটু আগে']]);
