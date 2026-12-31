<?php

declare(strict_types=1);

use App\Core\Audit\Models\AccessLog;
use App\Models\User;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\AccessFixtures;
use Tests\Support\DeletionFixtures;
use Tests\Support\HelperFixtures as Help;
use Tests\Support\PayFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\SettingsFixtures;

/*
 * The look-up of a health worker (plan-WP-24 decision 21, RL-06, T55). One whole number, in a POST. The answer is "found" with the first
 * letters of the name, or "not found"; nothing in the answer, in the work it takes or in the limit tells an account that is locked, closed or
 * switched off from a number nobody has.
 */

const LOOK_UP_UNKNOWN = '+8801911000001';

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    $this->worker = Help::worker();
    AccessFixtures::signIn($this->worker, stepUp: false);
    [$this->user, $this->person] = PeopleFixtures::patient('Rahima Begum');
    $this->phone = (string) $this->user->phone_enc;
});

/** @return TestResponse<Response> as the page posts it */
function lookUpAsk(mixed $test, string $phone): TestResponse
{
    $response = $test->withHeaders(SettingsFixtures::inertia('http://localhost/hw'))->post('/hw/lookup', ['phone' => $phone]);
    $test->flushHeaders();

    return $response;
}

/** @return array<string, mixed>|null what the page shows after the look-up */
function lookUpShown(mixed $test): ?array
{
    $response = $test->withHeaders(SettingsFixtures::inertia())->get('/hw');
    $test->flushHeaders();

    return $response->assertOk()->json('props.lookup');
}

describe('the answer', function (): void {
    it('is "found" and the first letters of the name', function (): void {
        lookUpAsk($this, $this->phone)->assertStatus(303);

        expect(lookUpShown($this))->toBe(['match' => true, 'initials' => 'R. B.']);
    });

    it('is the same "not found" for a number nobody has and for an account that is not open', function (Closure $change): void {
        $change->call($this);

        lookUpAsk($this, $this->phone)->assertStatus(303);

        expect(lookUpShown($this))->toBe(['match' => false, 'initials' => null]);
    })->with([
        'nobody' => [fn () => $this->phone = LOOK_UP_UNKNOWN],
        'locked' => [fn () => User::query()->whereKey($this->user->id)->update(['status' => 'locked'])],
        'closed' => [fn () => User::query()->whereKey($this->user->id)->update(['status' => 'closed', 'closed_at' => now()])],
        'switched off' => [fn () => DeletionFixtures::off($this->person)],
        'one of our staff' => [fn () => $this->phone = (string) Help::worker()->phone_enc],
    ]);

    it('takes the same questions to the database for every "not found"', function (): void {
        [$locked] = PeopleFixtures::patient('Karim Uddin');
        User::query()->whereKey($locked->id)->update(['status' => 'locked']);
        $count = function (string $phone): int {
            app()->forgetScopedInstances();
            DB::flushQueryLog();
            DB::enableQueryLog();
            lookUpAsk($this, $phone)->assertStatus(303);
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        // The first request fills what every request reads once.
        $count('+8801911000009');

        expect($count((string) $locked->phone_enc))->toBe($count(LOOK_UP_UNKNOWN));
    });

    it('never tells the number, the whole name or an id', function (): void {
        lookUpAsk($this, $this->phone);
        $page = json_encode($this->withHeaders(SettingsFixtures::inertia())->get('/hw')->assertOk()->json('props'), JSON_THROW_ON_ERROR);

        expect($page)->not->toContain(substr($this->phone, 3))->not->toContain('Rahima')->not->toContain($this->person->id)->not->toContain($this->user->id);
    });

    it('refuses what is not a whole number, with the field', function (string $typed): void {
        lookUpAsk($this, $typed)->assertRedirect()->assertSessionHasErrors('phone');
    })->with(['', '01711', 'Rahima', '%']);
});

describe('the worker', function (): void {
    it('cannot look themselves up, nor their own family', function (string $who): void {
        if ($who === 'family') {
            $group = PeopleFixtures::group($this->person);
            [$other, $adult] = PeopleFixtures::patient('Karim Uddin');
            PeopleFixtures::adult($group, $adult);
            $this->phone = (string) $other->phone_enc;
        }
        PayFixtures::samePhone($this->worker, $this->user);

        lookUpAsk($this, $this->phone)->assertStatus(303);

        expect(lookUpShown($this))->toBe(['match' => false, 'initials' => null]);
    })->with(['themselves', 'family']);

    it('needs the right for it', function (): void {
        AccessFixtures::actor(['OPS'], stepUp: false);

        lookUpAsk($this, $this->phone)->assertForbidden();
        $this->get('/hw')->assertForbidden();
    });
});

describe('the limits', function (): void {
    it('stops one worker after 20 numbers in an hour', function (): void {
        foreach (range(1, 20) as $n) {
            lookUpAsk($this, '+88019110001'.str_pad((string) $n, 2, '0', STR_PAD_LEFT))->assertSessionHasNoErrors();
        }

        lookUpAsk($this, $this->phone)->assertStatus(429)->assertJsonPath('code', 'too_many_attempts');
    });

    it('stops everybody at the fourth look-up of one number in a day, whether or not somebody has it', function (string $whose): void {
        $phone = match ($whose) {
            'found' => $this->phone,
            'nobody' => LOOK_UP_UNKNOWN,
            default => tap($this->phone, fn () => User::query()->whereKey($this->user->id)->update(['status' => 'locked'])),
        };
        foreach ([1, 2, 3] as $_) {
            AccessFixtures::signIn(Help::worker(), stepUp: false);
            lookUpAsk($this, $phone)->assertSessionMissing('auth_problem');
        }
        AccessFixtures::signIn(Help::worker(), stepUp: false);

        expect(lookUpAsk($this, $phone)->assertStatus(303)->getSession()->get('auth_problem.code'))->toBe('too_many_attempts');
    })->with(['found', 'nobody', 'locked']);
});

describe('what is written down', function (): void {
    it('is every look-up in the audit log, without the number', function (): void {
        lookUpAsk($this, $this->phone);
        lookUpAsk($this, LOOK_UP_UNKNOWN);

        $rows = DB::table('audit_logs')->where('action', 'assist.looked_up')->where('actor_user_id', $this->worker->id)->get();
        expect($rows)->toHaveCount(2)->and(json_encode($rows->map(fn (object $row): array => array_filter((array) $row, is_scalar(...))), JSON_THROW_ON_ERROR))->not->toContain(substr($this->phone, 3))->not->toContain(substr(LOOK_UP_UNKNOWN, 3));
    });

    it('is a line for the patient who was found, and only for them', function (): void {
        lookUpAsk($this, $this->phone);
        lookUpAsk($this, LOOK_UP_UNKNOWN);

        expect(AccessLog::query()->where('user_id', $this->worker->id)->pluck('person_id')->all())->toBe([$this->person->id]);
    });

    it('is no number in an address or in a log line', function (): void {
        $lines = [];
        Event::listen(MessageLogged::class, function (MessageLogged $line) use (&$lines): void {
            $lines[] = $line->message.json_encode($line->context);
        });

        $to = (string) lookUpAsk($this, $this->phone)->headers->get('Location');

        expect($to)->toEndWith('/hw')->and(implode(' ', $lines))->not->toContain(substr($this->phone, 3));
    });
});
