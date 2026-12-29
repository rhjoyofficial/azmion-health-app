<?php

declare(strict_types=1);

use App\Core\Notify\MessageAbout;
use App\Models\User;
use App\Modules\Accounts\Models\CaregiverLink;
use App\Modules\Calls\Actions\Room\AnswerRing;
use App\Modules\Calls\Actions\Room\EndCall;
use App\Modules\Calls\Actions\Room\RingAgain;
use App\Modules\Calls\Events\ConsultRing;
use App\Modules\Calls\Events\ConsultRingDeclined;
use App\Modules\Calls\Models\CallRing;
use App\Modules\Calls\Support\CallProblem;
use App\Modules\Calls\Support\RingStillShown;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\CallScene;
use Tests\Support\FakeSmsGateway;
use Tests\Support\MessageFixtures;
use Tests\Support\MyBookingFixtures;

uses(RefreshDatabase::class);

/*
 * plan-WP-16 decision 8: the bell. In the app at once, by SMS after 30 seconds and only while the doctor still waits in the open room.
 */

beforeEach(function (): void {
    $this->scene = CallScene::booked();
    $this->sms = FakeSmsGateway::bind();
    $this->scene->clock->set(CalendarFixtures::at(CallScene::AT));
    $this->scene->enter($this->scene->doctorLogin);
    $this->scene->run(15);
    $this->notices = fn (): array => DB::table('notifications')->where('template_key', 'call.ringing')->orderBy('created_at')->pluck('user_id')->all();
    /** Time goes by, the doctor stays, and the messages that are due go out. */
    $this->wait = function (int $seconds): int {
        $this->scene->run($seconds);
        // On a real queue the job of an SMS that may leave later waits for its moment; the queue `sync` knows no waiting.
        DB::table('message_logs')->where('status', 'queued')->where('due_at', '<=', $this->scene->clock->now()->format('Y-m-d H:i:s.uP'))
            ->pluck('id')->each(fn (string $id) => MessageFixtures::send($id));
        MessageFixtures::minute();

        return count($this->sms->handed);
    };
});

it('rings in the app at once, and by SMS after thirty seconds', function (): void {
    Event::fake([ConsultRing::class]);
    $this->scene->start();
    Event::assertDispatched(ConsultRing::class, fn (ConsultRing $event): bool => $event->consultId === $this->scene->consultId);

    expect(($this->notices)())->toBe([$this->scene->patient->id])->and(($this->wait)(15))->toBe(0)->and(($this->wait)(20))->toBe(1)
        // It lies on a locked screen: no name of the doctor (plan-WP-15 decision 10).
        ->and($this->sms->handed[0]->body)->not->toContain('Farhana')->not->toContain('Haque');
    ($this->wait)(120);
    expect(count($this->sms->handed))->toBe(1);
});

it('does not ring for somebody who is in the room', function (): void {
    $this->scene->enter($this->scene->patient);
    $this->scene->run(15);
    $this->scene->clock->advance('1 second');
    $this->scene->start();

    expect(CallRing::query()->count())->toBe(0)->and(($this->wait)(60))->toBe(0);
});

it('sends no SMS to whoever came in second 29', function (): void {
    $this->scene->start();
    ($this->wait)(29);
    $this->scene->enter($this->scene->patient);

    expect(($this->wait)(30))->toBe(0)->and(CallRing::query()->sole()->answered_at)->not->toBeNull();
});

it('sends no SMS after "not now", and tells the doctor', function (): void {
    Event::fake([ConsultRingDeclined::class]);
    $this->scene->start();
    ($this->wait)(20);
    app(AnswerRing::class)->handle($this->scene->patient, $this->scene->consultId, false);
    app(AnswerRing::class)->handle($this->scene->patient, $this->scene->consultId, true);

    expect(($this->wait)(30))->toBe(0)->and(CallRing::query()->sole()->only(['answered_at']))->toBe(['answered_at' => null])
        ->and(CallRing::query()->sole()->declined_at)->not->toBeNull();
    Event::assertDispatchedTimes(ConsultRingDeclined::class, 1);
});

it('sends no SMS when the doctor has ended or has gone', function (string $how): void {
    $this->scene->start();
    ($this->wait)(15);
    $how === 'end' ? app(EndCall::class)->byDoctor($this->scene->consultId, $this->scene->doctorLogin) : $this->scene->drop($this->scene->doctorLogin);

    expect(($this->wait)(45))->toBe(0);
})->with(['the doctor ended' => ['end'], 'the doctor is not in the room any more' => ['drop']]);

it('asks again before the SMS leaves whether this person may still see the consult', function (): void {
    $helper = BookingFixtures::caregiver($this->scene->person, ['consults', 'consult_on_behalf']);
    app()->forgetScopedInstances();
    $this->scene->start();
    $ring = new MessageAbout('ring', CallRing::query()->sole()->id);
    $may = fn (User $user): bool => app(RingStillShown::class)->mayStillHear($user->id, $this->scene->person->id, $ring);
    expect($may($helper))->toBeTrue()->and($may($this->scene->patient))->toBeTrue();

    MyBookingFixtures::hide($this->scene->bookingRow(), $helper);
    expect($may($helper))->toBeFalse()->and($may($this->scene->patient))->toBeTrue();
});

it('stops the bell after 45 seconds, rings again when asked, and once at a time', function (): void {
    $this->scene->start();
    app(RingAgain::class)->handle($this->scene->doctorLogin, $this->scene->consultId);
    expect(CallRing::query()->count())->toBe(1);
    $this->scene->run(60);
    expect(CallRing::query()->sole()->ended_at)->not->toBeNull();
    app(RingAgain::class)->handle($this->scene->doctorLogin, $this->scene->consultId);

    expect(CallRing::query()->count())->toBe(2)->and(($this->notices)())->toHaveCount(2);
});

it('rings nobody before "Start"', function (): void {
    expect(fn () => app(RingAgain::class)->handle($this->scene->doctorLogin, $this->scene->consultId))->toThrow(CallProblem::class, 'not_started');
});

it('rings for the family that may see the consult, and texts one of them', function (): void {
    $helper = BookingFixtures::caregiver($this->scene->person, ['consults', 'consult_on_behalf']);
    $listens = BookingFixtures::caregiver($this->scene->person, ['bookings']);
    app()->forgetScopedInstances();
    $this->scene->start();

    expect(($this->notices)())->toEqualCanonicalizing([$this->scene->patient->id, $helper->id])->not->toContain($listens->id)
        ->and(($this->wait)(45))->toBe(1)->and(CaregiverLink::query()->count())->toBe(2);
});

it('is answered by the side of the patient only', function (): void {
    $this->scene->start();

    expect(fn () => app(AnswerRing::class)->handle($this->scene->doctorLogin, $this->scene->consultId, false))->toThrow(NotFoundHttpException::class);
});
