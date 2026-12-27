<?php

declare(strict_types=1);

use App\Core\DataRights\PersonDataMap;
use App\Core\Notify\AskAgain;
use App\Core\Notify\Circle;
use App\Core\Notify\Contracts\MayStillHear;
use App\Core\Notify\Jobs\SendMessage;
use App\Core\Notify\MessageAbout;
use App\Core\Notify\MessageDelivery;
use App\Core\Notify\Models\MessageLog;
use App\Core\Notify\Outbox;
use App\Core\Notify\OutgoingSms;
use App\Core\Notify\Pot;
use App\Core\Notify\Sms\SmsAnswer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\AccessFixtures;
use Tests\Support\ErasureFixtures;
use Tests\Support\FakeSmsGateway;
use Tests\Support\MessageFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\RightsFixtures;

/*
 * An erasure while messages are on their way (plan-WP-15 decisions 2, 3 and 9), with a service that takes them: nothing goes to an
 * erased person or about one, except the last word, and what was told stays told.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    app()->instance(PersonDataMap::class, new PersonDataMap);
    [$this->user, $this->person] = PeopleFixtures::patient();
    $this->phone = (string) $this->user->phone_enc;
    $this->request = ErasureFixtures::due($this->clock, $this->person);
    $this->sms = FakeSmsGateway::bind();
    $this->delivery = app(MessageDelivery::class);
});

it('sends the last word after the erasure, and empties it when it has left', function (SmsAnswer $first): void {
    $this->sms->says($first, SmsAnswer::accepted('T-1'));
    $id = MessageFixtures::rowOnly(OutgoingSms::toNumber($this->phone, 'accounts.account_deleted', 'Your account is deleted.', Pot::Urgent));

    ErasureFixtures::run($this->request);
    SendMessage::dispatchSync($id);
    $this->clock->advance('PT1M');
    MessageFixtures::lookAfter($id);
    MessageFixtures::minute();

    $mine = array_filter($this->sms->handed, fn ($message): bool => $message->reference === $id);
    expect(array_unique(array_map(fn ($message): string => $message->to.' '.$message->body, $mine)))->toBe([$this->phone.' Your account is deleted.'])
        ->and(MessageFixtures::row($id))->status->toBe('sent')->body_enc->toBeNull()->to_enc->toBeNull()->to_masked->not->toBeNull();
})->with(['at once' => [SmsAnswer::accepted('T-0')], 'after a no' => [SmsAnswer::refused('no_credit')], 'after silence' => [SmsAnswer::unknown()], 'after "later"' => [SmsAnswer::later(5)]]);

it('empties the last word also when it could not be sent', function (SmsAnswer $answer, string $status): void {
    $this->sms->says($answer);
    $id = MessageFixtures::rowOnly(OutgoingSms::toNumber($this->phone, 'accounts.account_deleted', 'Your account is deleted.', Pot::Urgent));
    ErasureFixtures::run($this->request);
    SendMessage::dispatchSync($id);
    foreach (range(1, 6) as $_) {
        $this->clock->advance('PT10M');
        MessageFixtures::minute();
    }

    expect(MessageFixtures::row($id))->status->toBe($status)->body_enc->toBeNull()->to_enc->toBeNull();
})->with(['no' => [SmsAnswer::refused('wrong_number'), 'failed'], 'silence' => [SmsAnswer::unknown(), 'unknown']]);

it('ends a message that was with the service at the erasure, whatever the service says', function (SmsAnswer $answer, string $status, ?string $reason, Circle $circle): void {
    // Taken while the account was open: a switched-off person gets no word about a booking.
    [$user, $person] = PeopleFixtures::patient('Selim Mia');
    $sms = OutgoingSms::toLogin($user->id, 'booking.confirmed', 'Your consult is confirmed.', Pot::Urgent, $circle, $person->id, MessageFixtures::thing(), validUntil: $this->clock->now()->addDays(90));
    app(AskAgain::class)->circle(Circle::Critical, fn (): MayStillHear => new class implements MayStillHear
    {
        public function mayStillHear(string $userId, ?string $personId, ?MessageAbout $about): bool
        {
            return true;
        }
    });
    $id = MessageFixtures::rowOnly($sms);
    $taken = $this->delivery->take($id);
    ErasureFixtures::run(ErasureFixtures::due($this->clock, $person));

    $this->delivery->write($taken, $answer);
    foreach (range(1, 4) as $_) {
        $this->clock->advance('PT10M');
        MessageFixtures::lookAfter($id);
        MessageFixtures::minute();
    }

    expect(MessageFixtures::row($id))->status->toBe($status)->reason->toBe($reason)->body_enc->toBeNull()->user_id->toBeNull()->person_id->toBeNull()
        ->and(array_filter($this->sms->handed, fn ($message): bool => $message->reference === $id))->toBe([]);
})->with([
    'yes' => [SmsAnswer::accepted('T-1'), 'sent', null], 'later' => [SmsAnswer::later(5), 'failed', 'erased'],
    'no' => [SmsAnswer::refused('no_credit'), 'failed', 'erased'], 'silence' => [SmsAnswer::unknown(), 'unknown', 'no_text'],
])->with([[Circle::Login], [Circle::Side], [Circle::Critical]]);

it('lets a parent hear the last notice about the child, and then empties it', function (): void {
    [$holder, , , $child] = RightsFixtures::family('Karim Ali', 'Tuni');
    $request = ErasureFixtures::due($this->clock, $child, $holder);
    $id = MessageFixtures::rowOnly(OutgoingSms::toLogin($holder->id, 'accounts.dependant_deletion_last_notice', 'The last notice.', Pot::Urgent, personId: $child->id, about: new MessageAbout('deletion', $request->id)));

    ErasureFixtures::run($request);
    SendMessage::dispatchSync($id);

    expect(MessageFixtures::row($id))->status->toBe('sent')->user_id->toBe($holder->id)->person_id->toBeNull()->body_enc->toBeNull()
        ->and($this->sms->numbers())->toContain((string) $holder->phone_enc);
});

it('does not tell the same thing a second time after the erasure', function (): void {
    [$user, $person] = PeopleFixtures::patient('Selim Mia');
    $once = 'booking.confirmed:'.Str::uuid7().':'.$user->id.':sms';
    $sms = fn (): ?string => app(Outbox::class)->sms(OutgoingSms::toLogin($user->id, 'booking.confirmed', 'Your consult is confirmed.', about: MessageFixtures::thing(), once: $once));
    $id = $sms();
    ErasureFixtures::run(ErasureFixtures::due($this->clock, $person));

    expect($id)->toBeString()->and($sms())->toBeNull()->and(MessageFixtures::row((string) $id)->once_key)->toBeNull();
});

it('leaves no id and no number in the two tables that remember what was told', function (): void {
    $booking = (string) Str::uuid7();
    Queue::fakeFor(fn () => app(Outbox::class)->sms(OutgoingSms::toLogin($this->user->id, 'booking.confirmed', 'Your consult is confirmed.', personId: $this->person->id,
        about: new MessageAbout('booking', $booking), once: "booking.confirmed:{$booking}:2027-01-16T10:00:{$this->user->id}:{$this->phone}")));

    $keys = [...DB::table('notice_keys')->pluck('key'), ...MessageLog::query()->whereNotNull('once_key')->pluck('once_key')];
    expect($keys)->toHaveCount(2);
    foreach ($keys as $key) {
        expect($key)->not->toMatch('/[0-9a-f]{8}-[0-9a-f]{4}-/i')->not->toMatch('/\+?880?1\d/')->not->toContain($booking)->not->toContain('2027')
            ->and($key)->toStartWith('booking.confirmed:');
    }
});

it('empties a warning to a number that is no login, when it ends after the erasure', function (SmsAnswer $answer, string $status): void {
    $this->sms->says($answer);
    // The old number after a change: the row names no login, and nothing but the number leads to the person.
    $id = MessageFixtures::rowOnly(OutgoingSms::toNumber($this->phone, 'security.phone_change_not_me', 'Was it you? /freeze/abc', Pot::Urgent));
    ErasureFixtures::run($this->request);
    foreach (range(1, 6) as $_) {
        SendMessage::dispatchSync($id);
        $this->clock->advance('PT10M');
        MessageFixtures::minute();
    }

    expect(MessageFixtures::row($id))->status->toBe($status)->body_enc->toBeNull()->to_enc->toBeNull();
})->with(['it left' => [SmsAnswer::accepted('T-1'), 'sent'], 'no' => [SmsAnswer::refused('wrong_number'), 'failed'], 'silence' => [SmsAnswer::unknown(), 'unknown']]);
