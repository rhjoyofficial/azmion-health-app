<?php

declare(strict_types=1);

use App\Core\Audit\Models\AccessLog;
use App\Core\Notify\Models\MessageLog;
use App\Core\Notify\Models\Notification;
use App\Models\User;
use App\Modules\Accounts\Support\PersonBasis;
use App\Modules\Booking\Actions\Assist\OpenAssistSession;
use App\Modules\Booking\Models\AssistSession;
use App\Modules\Booking\Support\BookingProblem;
use App\Modules\Foundation\Models\DeviceSession;
use App\Modules\Foundation\Models\OtpCode;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Support\AccessFixtures;
use Tests\Support\DeletionFixtures;
use Tests\Support\HelperFixtures as Help;
use Tests\Support\MessageFixtures;
use Tests\Support\PayFixtures;
use Tests\Support\PeopleFixtures;

/*
 * The code opens the session, nothing else does (plan-WP-24 decision 22): it goes to the number that was looked up, belongs to the worker who
 * asked, and what it opens is one person, the holder of the number or a child of that family.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    $this->worker = Help::worker();
    AccessFixtures::signIn($this->worker, stepUp: false);
    [$this->user, $this->person] = PeopleFixtures::patient('Rahima Begum');
    $this->phone = (string) $this->user->phone_enc;
});

describe('the code', function (): void {
    it('says in the language of the patient who asks and to whom it may be told', function (string $locale, string $words): void {
        $this->person->update(['preferred_language' => $locale]);
        Help::code($this->phone);

        $text = (string) MessageLog::query()->where('template_key', 'otp.assist_session')->sole()->body_enc;
        expect($text)->toContain('Rina Helper')->toContain($words);
    })->with(['English' => ['en', 'next to you'], 'Bangla' => ['bn', 'পাশে']]);

    it('is asked for only after a number was found, and never with a number in the form', function (): void {
        expect(Help::send('sessions')->assertStatus(303)->getSession()->get('auth_problem.code'))->toBe('look_up_first');
        Help::send('lookup', ['phone' => '+8801911000001']);
        expect(Help::send('sessions', ['phone' => $this->phone])->assertStatus(303)->getSession()->get('auth_problem.code'))->toBe('look_up_first')
            ->and(OtpCode::query()->count())->toBe(0);
    });

    it('is no code for whoever was locked since the look-up, and the page does not say so', function (): void {
        Help::send('lookup', ['phone' => $this->phone]);
        User::query()->whereKey($this->user->id)->update(['status' => 'locked']);

        Help::send('sessions')->assertStatus(303)->assertSessionMissing('auth_problem');

        expect(Help::page()['step'])->toBe('code')->and(MessageLog::query()->where('template_key', 'otp.assist_session')->count())->toBe(0);
    });

    it('is refused when it is wrong, and opens nothing', function (): void {
        $code = Help::code($this->phone);

        expect(Help::send('sessions/verify', ['code' => $code === '111111' ? '222222' : '111111'])->assertStatus(303)->getSession()->get('auth_problem.code'))->toBe('code_invalid')
            ->and(AssistSession::query()->count())->toBe(0)->and(Help::page()['step'])->toBe('code');
        Help::send('sessions/verify', ['code' => 'abc'])->assertSessionHasErrors('code');
    });

    it('opens nothing for a second worker who looked the same number up', function (): void {
        $code = Help::code($this->phone);
        $second = Help::worker();
        $this->flushSession();
        AccessFixtures::signIn($second, stepUp: false);
        $theirs = Help::code($this->phone);

        // Their page stands at the code, and the code of the first worker is a wrong one there.
        expect(Help::page()['step'])->toBe('code');
        if ($theirs !== $code) {
            expect(Help::send('sessions/verify', ['code' => $code])->getSession()->get('auth_problem.code'))->toBe('code_invalid');
        }

        expect(AssistSession::query()->count())->toBe(0)->and(Help::basis($second, $this->person))->toBeNull();
    });
});

describe('the session', function (): void {
    it('opens for the holder of the number, for the hours of the setting', function (): void {
        MessageFixtures::setting('hw.assist_session_hours', 3);
        Help::send('sessions/verify', ['code' => Help::code($this->phone)])->assertStatus(303)->assertSessionMissing('auth_problem');

        $session = AssistSession::query()->sole();
        expect([$session->person_id, $session->health_worker_user_id, $session->opened_by, $session->status])->toBe([$this->person->id, $this->worker->id, 'lookup_code', 'open'])
            ->and($session->code_id)->toBe(OtpCode::query()->sole()->id)
            ->and($session->expires_at->equalTo($this->clock->now()->addHours(3)))->toBeTrue()
            ->and(Help::basis($this->worker, $this->person))->toBe(PersonBasis::Assisted);
        $page = Help::page();
        expect($page['step'])->toBe('look')->and($page['lookup'])->toBeNull()
            ->and($page['sessions'])->toHaveCount(1)->and($page['sessions'][0])->toMatchArray(['id' => $session->id, 'name' => 'Rahima Begum']);
    });

    it('lets the worker pick between the holder and the children of the family, and nobody else', function (): void {
        $group = PeopleFixtures::group($this->person);
        $child = PeopleFixtures::dependant($group, 'Tuni');
        [, $husband] = PeopleFixtures::patient('Karim Uddin');
        PeopleFixtures::adult($group, $husband);

        Help::send('sessions/verify', ['code' => Help::code($this->phone)])->assertStatus(303);

        $page = Help::page();
        expect(AssistSession::query()->count())->toBe(0)->and($page['step'])->toBe('pick')
            ->and(array_column($page['people'], 'name'))->toBe(['Rahima Begum', 'Tuni']);
        Help::send('sessions/person', ['person' => $husband->id])->assertNotFound();
        Help::send('sessions/person', ['person' => $child->id])->assertStatus(303)->assertSessionMissing('auth_problem');
        expect(AssistSession::query()->sole()->person_id)->toBe($child->id)->and(Help::basis($this->worker, $this->person))->toBeNull();
        // One code, one session.
        expect(Help::send('sessions/person', ['person' => $this->person->id])->getSession()->get('auth_problem.code'))->toBe('look_up_first')
            ->and(AssistSession::query()->count())->toBe(1);
    });

    it('is not opened any more when the pick comes too late', function (): void {
        $group = PeopleFixtures::group($this->person);
        $child = PeopleFixtures::dependant($group, 'Tuni');
        Help::send('sessions/verify', ['code' => Help::code($this->phone)]);
        $id = OtpCode::query()->sole()->id;
        $this->clock->advance('16 minutes');

        expect(Help::send('sessions/person', ['person' => $child->id])->getSession()->get('auth_problem.code'))->toBe('look_up_first')
            ->and(fn () => app(OpenAssistSession::class)->handle($this->worker, $id, $child->id))->toThrow(BookingProblem::class, 'look_up_first')
            ->and(AssistSession::query()->count())->toBe(0);
    });

    it('is refused in the Action itself for a code of somebody else, a stranger, a locked holder and somebody switched off', function (): void {
        Help::send('sessions/verify', ['code' => Help::code($this->phone)]);
        AssistSession::query()->delete();
        $code = OtpCode::query()->sole()->id;
        [, $stranger] = PeopleFixtures::patient('Karim Uddin');
        $open = fn (User $worker, string $person) => fn () => app(OpenAssistSession::class)->handle($worker, $code, $person);

        expect($open(Help::worker(), $this->person->id))->toThrow(BookingProblem::class, 'look_up_first')
            ->and($open($this->worker, $stranger->id))->toThrow(NotFoundHttpException::class);
        User::query()->whereKey($this->user->id)->update(['status' => 'locked']);
        expect($open($this->worker, $this->person->id))->toThrow(NotFoundHttpException::class);
        User::query()->whereKey($this->user->id)->update(['status' => 'active']);
        DeletionFixtures::off($this->person);
        app()->forgetScopedInstances();
        expect($open($this->worker, $this->person->id))->toThrow(NotFoundHttpException::class)->and(AssistSession::query()->count())->toBe(0);
    });

    it('is never one with the own family, even when the family grew after the look-up', function (): void {
        $group = PeopleFixtures::group($this->person);
        PeopleFixtures::dependant($group, 'Tuni');
        Help::send('sessions/verify', ['code' => Help::code($this->phone)]);
        [$own, $ownPerson] = PeopleFixtures::patient('Rina Helper');
        PayFixtures::samePhone($this->worker, $own);
        PeopleFixtures::adult($group, $ownPerson);

        Help::send('sessions/person', ['person' => $this->person->id])->assertNotFound();
        expect(AssistSession::query()->count())->toBe(0);
    });

    it('ends the older one of the same patient, whoever holds it', function (): void {
        $older = Help::session(Help::worker(), $this->person);

        Help::send('sessions/verify', ['code' => Help::code($this->phone)]);

        expect($older->refresh()->only(['status', 'closed_by']))->toBe(['status' => 'closed', 'closed_by' => 'newer'])
            ->and(AssistSession::query()->where('status', 'open')->sole()->health_worker_user_id)->toBe($this->worker->id);
    });

    it('is one for two clicks', function (): void {
        Help::send('sessions/verify', ['code' => Help::code($this->phone)]);
        $session = AssistSession::query()->sole();

        expect(app(OpenAssistSession::class)->handle($this->worker, (string) $session->code_id, $this->person->id)->id)->toBe($session->id)
            ->and(AssistSession::query()->count())->toBe(1);
    });

    it('stands in the audit log with who and for whom, and among those who opened the record', function (): void {
        Help::send('sessions/verify', ['code' => Help::code($this->phone)]);

        $row = DB::table('audit_logs')->where('action', 'assist.opened')->sole();
        expect([$row->actor_user_id, $row->actor_role, $row->acting_for_person_id])->toBe([$this->worker->id, 'HW', $this->person->id])
            ->and(json_encode(array_filter((array) $row, is_scalar(...)), JSON_THROW_ON_ERROR))->not->toContain(substr($this->phone, 3))
            ->and(AccessLog::query()->where('user_id', $this->worker->id)->where('person_id', $this->person->id)->where('subject_id', AssistSession::query()->sole()->id)->count())->toBe(1);
    });
});

describe('the news of it', function (): void {
    it('goes to the patient with a way to end it, and by SMS only when nobody is signed in there', function (bool $isSignedIn): void {
        if ($isSignedIn) {
            DeviceSession::factory()->create(['user_id' => $this->user->id, 'revoked_at' => null, 'ended_at' => null]);
        }

        Help::send('sessions/verify', ['code' => Help::code($this->phone)]);

        $session = AssistSession::query()->sole();
        $notice = Notification::query()->where('template_key', 'assist.started')->sole();
        expect([$notice->user_id, $notice->person_id, $notice->data])->toMatchArray([$this->user->id, $this->person->id, ['type' => 'assist_session', 'id' => $session->id]])
            ->and($notice->body_enc)->toContain('Rina Helper')
            ->and(MessageLog::query()->where('template_key', 'assist.started')->count())->toBe($isSignedIn ? 0 : 1);
    })->with(['signed in' => true, 'not signed in' => false]);

    it('of a child goes to who looks after it', function (): void {
        $group = PeopleFixtures::group($this->person);
        $child = PeopleFixtures::dependant($group, 'Tuni');
        [$manager, $adult] = PeopleFixtures::patient('Karim Uddin');
        PeopleFixtures::adult($group, $adult);
        Help::send('sessions/verify', ['code' => Help::code($this->phone)]);
        Help::send('sessions/person', ['person' => $child->id]);

        $told = Notification::query()->where('template_key', 'assist.started')->pluck('user_id')->sort()->values()->all();
        expect($told)->toBe(collect([$this->user->id, $manager->id])->sort()->values()->all());
    });
});

it('shows the menu of a health worker the way in, and asks for the right at every door', function (): void {
    AccessFixtures::actor(['OPS'], stepUp: false);

    foreach (['lookup', 'sessions', 'sessions/verify', 'sessions/person', 'sessions/01942a2f-7f00-7000-8000-00000000000a/end'] as $path) {
        Help::send($path)->assertForbidden();
    }
});
