<?php

declare(strict_types=1);

use App\Core\Auth\Contracts\PermissionLookup;
use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Booking\Support\BookingPermissions;
use App\Modules\DoctorPortal\Actions\Chats\AnswerChat;
use App\Modules\DoctorPortal\Actions\Chats\ClaimChat;
use App\Modules\DoctorPortal\Actions\Chats\GiveBackChat;
use App\Modules\DoctorPortal\Models\DoctorChat;
use App\Modules\DoctorPortal\Models\DoctorChatMessage;
use App\Modules\DoctorPortal\Support\WorkPermissions;
use App\Modules\Doctors\Models\Doctor;
use Illuminate\Support\Facades\Queue;
use Tests\Support\BookingFixtures;
use Tests\Support\DutyFixtures;
use Tests\Support\QueueFixtures;
use Tests\Support\RacePair;
use Tests\Support\RosterFixtures;

/* One chat and two people at once (plan-WP-19, "Two at once"): two connections that commit, at READ COMMITTED and at REPEATABLE READ. */

beforeEach(function (): void {
    TestClock::install('2027-01-15 06:00:00');
    Queue::fake();
    $this->pair = new RacePair;
    // The roles are not what is raced, and this database holds none.
    app()->bind(PermissionLookup::class, fn (): PermissionLookup => new class implements PermissionLookup
    {
        public function permissionsFor(User $user): array
        {
            return [WorkPermissions::CHAT_CLAIM, WorkPermissions::CHAT_ANSWER, BookingPermissions::QUEUE_ASSIGN];
        }
    });
    [$this->one, $this->two, $this->shift, $this->chat] = $this->pair->committed(function (): array {
        BookingFixtures::shop();
        $doctors = [RosterFixtures::doctor(name: 'One'), RosterFixtures::doctor(name: 'Two')];

        return [...$doctors, QueueFixtures::shift(...$doctors), DoctorChat::factory()->create()];
    });
    $this->claim = function (Doctor $doctor): string {
        app(ClaimChat::class)->handle(RosterFixtures::login($doctor), $this->chat->id);

        return 'claimed';
    };
    $this->answer = function (): string {
        app(AnswerChat::class)->handle(RosterFixtures::login($this->one), $this->chat->id, 'All is well.');

        return 'answered';
    };
    $this->takeBack = function (): string {
        app(GiveBackChat::class)->bySupervisor(DutyFixtures::leader($this->shift), $this->chat->id, DutyFixtures::REASON);

        return 'back';
    };
    $this->row = fn (): DoctorChat => $this->pair->on(fn (): DoctorChat => DoctorChat::query()->findOrFail($this->chat->id));
});

afterEach(function (): void {
    $this->pair->down();
});

it('gives a chat to the first of two doctors', function (string $level): void {
    $answer = $this->pair->raceThenAgain($level, fn () => ($this->claim)($this->one), fn () => ($this->claim)($this->two));

    expect($answer)->toBe(['waited' => true, 'value' => null, 'error' => 'chat_taken'])
        ->and(($this->row)()->assigned_doctor_id)->toBe($this->one->id);
})->with(RacePair::LEVELS);

it('takes no answered chat away from its doctor', function (string $level): void {
    $this->pair->committed(fn () => ($this->claim)($this->one));
    $answer = $this->pair->raceThenAgain($level, $this->answer, $this->takeBack);

    expect($answer)->toBe(['waited' => true, 'value' => null, 'error' => 'chat_answered'])
        ->and(($this->row)())->status->toBe('answered')->assigned_doctor_id->toBe($this->one->id);
})->with(RacePair::LEVELS);

it('sends no answer of a doctor who has lost the chat', function (string $level): void {
    $this->pair->committed(fn () => ($this->claim)($this->one));
    $answer = $this->pair->raceThenAgain($level, $this->takeBack, $this->answer);

    expect($answer['waited'])->toBeTrue()->and($answer['value'])->toBeNull()->and($answer['error'])->not->toBeNull()
        ->and(($this->row)()->status)->toBe('waiting')
        ->and($this->pair->on(fn (): int => DoctorChatMessage::query()->where('chat_id', $this->chat->id)->where('sender_side', 'doctor')->count()))->toBe(0);
})->with(RacePair::LEVELS);
