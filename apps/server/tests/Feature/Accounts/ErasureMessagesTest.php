<?php

declare(strict_types=1);

use App\Core\Crypto\BlindIndex;
use App\Core\Database\Casts\Bytea;
use App\Core\DataRights\PersonDataMap;
use App\Core\Notify\LateRows;
use App\Core\Notify\MessageDelivery;
use App\Core\Notify\Models\MessageLog;
use App\Core\Notify\Models\ScheduledNotification;
use App\Core\Notify\Sms\SmsAnswer;
use App\Core\People\Contracts\HeldPeople;
use App\Models\User;
use App\Modules\Accounts\Models\LegalHold;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AccessFixtures;
use Tests\Support\ErasureFixtures;
use Tests\Support\FakeSmsGateway;
use Tests\Support\MessageFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\RightsFixtures;

/*
 * An erasure and the messages (plan-WP-15 decisions 9 and 18). On the REAL person-data map: the other deletion tests use one in
 * which every part is built, so they cannot see a table that refuses every deletion.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    app()->instance(PersonDataMap::class, new PersonDataMap);
});

/**
 * One SMS row as the Outbox leaves it in this state.
 *
 * @param  array<string, mixed>  $values
 */
function erasedMessage(string $state, array $values = [], ?string $number = null): string
{
    $to = $number === null ? ['to_hash' => null, 'to_masked' => null] : ['to_hash' => BlindIndex::of(BlindIndex::PHONE, $number), 'to_masked' => '01XXXXXX'.substr($number, -3)];
    $row = MessageLog::factory()->create($values + $to + [
        'status' => 'queued', 'provider' => null, 'template_key' => 'booking.confirmed', 'body_enc' => 'The text', 'due_at' => now(),
        'about_type' => 'booking', 'about_id' => (string) Str::uuid7(), 'notification_id' => (string) Str::uuid7(), 'notification_at' => now(),
    ]);
    $path = ['queued' => [], 'waiting' => ['waiting'], 'sending' => ['sending'], 'unknown' => ['sending', 'unknown'], 'sent' => ['sending', 'sent'], 'skipped' => ['skipped']][$state];
    foreach ($path as $step) {
        $row->fill(['status' => $step] + match ($step) {
            'sending' => ['provider' => 'test_company', 'claimed_at' => now(), 'to_hash' => BlindIndex::of(BlindIndex::PHONE, (string) $number), 'to_masked' => '01XXXXXX'.substr((string) $number, -3)],
            'sent' => ['sent_at' => now()],
            'skipped' => ['reason' => 'no_number'],
            default => [],
        });
        $row->save();
    }

    return $row->id;
}

/** @return array<string, mixed> what of the row can lead to a person, and its state */
function erasedState(string $id): array
{
    $row = MessageLog::query()->whereKey($id)->first();

    return $row === null ? ['gone' => true] : array_filter([
        'status' => $row->status, 'reason' => $row->reason, 'user' => $row->user_id, 'person' => $row->person_id, 'about' => $row->about_type ?? $row->about_id,
        'notice' => $row->notification_id ?? $row->notification_at, 'text' => $row->body_enc, 'number' => $row->to_enc, 'masked' => $row->to_masked,
    ], fn (mixed $value): bool => $value !== null);
}

it('refuses no deletion because of messages, for a person with messages and without', function (): void {
    [$quiet, $quietPerson] = PeopleFixtures::patient('Kamal Hossain');
    [$user, $person] = PeopleFixtures::patient();
    erasedMessage('queued', ['user_id' => $user->id, 'person_id' => $person->id]);
    erasedMessage('sent', ['user_id' => $user->id, 'person_id' => $person->id], (string) $user->phone_enc);
    erasedMessage('queued', ['circle' => 'number', 'to_enc' => '+8801711000099', 'user_id' => $user->id], '+8801711000099');
    ScheduledNotification::factory()->create(['user_id' => $user->id, 'person_id' => $person->id]);
    $map = new PersonDataMap;

    foreach ([[$quietPerson->id, $quiet->id], [$person->id, $user->id], [$quietPerson->id, null]] as [$personId, $userId]) {
        expect(array_intersect($map->unhandledFor($personId, $userId), ['message_logs', 'scheduled_notifications']))->toBe([]);
    }
});

it('runs a whole deletion through on the real map, with messages in every state', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    $phone = (string) $user->phone_enc;
    $mine = ['user_id' => $user->id, 'person_id' => $person->id];
    $request = ErasureFixtures::due($this->clock, $person);
    $rows = [
        'queued' => erasedMessage('queued', $mine),
        'waiting' => erasedMessage('waiting', $mine),
        'waiting for another try' => erasedMessage('waiting', $mine, $phone),
        'no number' => erasedMessage('skipped', $mine),
        'sending' => erasedMessage('sending', $mine, $phone),
        'unknown' => erasedMessage('unknown', $mine + ['pot' => 'urgent', 'must_arrive' => true], $phone),
        'sent' => erasedMessage('sent', $mine, $phone),
        'a code' => erasedMessage('sent', ['about_type' => null, 'about_id' => null, 'notification_id' => null, 'notification_at' => null, 'template_key' => 'otp.sign_in'], $phone),
        'a second step' => erasedMessage('queued', ['template_key' => 'security.new_sign_in'] + $mine),
    ];
    $before = MessageLog::query()->where('to_hash', Bytea::literal(BlindIndex::of(BlindIndex::PHONE, $phone)))->count();

    ErasureFixtures::run($request);

    expect($request->refresh()->status)->toBe('done')->and($person->refresh()->erased_at)->not->toBeNull();
    $masked = '01XXXXXX'.substr($phone, -3);
    expect(array_map(erasedState(...), $rows))->toBe([
        // Without a number nothing of the row is left once the login is gone from it.
        'queued' => ['gone' => true],
        'waiting' => ['gone' => true],
        'waiting for another try' => ['status' => 'skipped', 'reason' => 'erased', 'masked' => $masked],
        'no number' => ['gone' => true],
        'sending' => ['status' => 'sending', 'masked' => $masked],
        'unknown' => ['status' => 'unknown', 'masked' => $masked],
        'sent' => ['status' => 'sent', 'masked' => $masked],
        'a code' => ['status' => 'sent', 'masked' => $masked],
        'a second step' => ['gone' => true],
    ]);
    // Nobody is asked to call them, and the second try has nothing left to send.
    $unknown = MessageLog::query()->whereKey($rows['unknown'])->sole();
    expect($unknown->followed_up_at)->not->toBeNull()->and($unknown->due_at)->toBeNull();

    // The report counts what was done, and the log of deletions has a line for each row.
    $lines = ErasureFixtures::outcome($request)['message_logs'];
    expect($lines[0])->toStartWith('4 deleted')
        ->and($lines[1])->toStartWith('5 anonymised')
        ->and((int) $lines[2])->toBeGreaterThanOrEqual($before)
        ->and($lines[2])->toContain('plan-WP-08 decision 33')
        ->and(ErasureFixtures::log($person))->toMatchArray(['message_logs deleted' => 4])
        // One line for each row, although the section and the login both look for messages (TombstoneLogin).
        ->and(DB::table('deletion_logs')->where('data_type', 'message_logs')->count())->toBe(9)
        ->and(DB::table('deletion_logs')->where('data_type', 'message_logs')->distinct()->count('record_id'))->toBe(9)
        ->and(DB::table('message_logs')->where('user_id', $user->id)->orWhere('person_id', $person->id)->count())->toBe(0);
});

it('lets the answer of a try that was under way still be written, and never tries again', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    $phone = (string) $user->phone_enc;
    $request = ErasureFixtures::due($this->clock, $person);
    $id = erasedMessage('sending', ['user_id' => $user->id], $phone);
    ErasureFixtures::run($request);

    $row = MessageLog::query()->whereKey($id)->sole();
    $row->fill(['status' => 'sent', 'sent_at' => now()])->save();

    expect(erasedState($id))->toBe(['status' => 'sent', 'masked' => '01XXXXXX'.substr($phone, -3)]);
});

it('keeps the number and the text of the last word until it has left', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    $phone = (string) $user->phone_enc;
    $request = ErasureFixtures::due($this->clock, $person);
    $open = ['circle' => 'number', 'to_enc' => $phone, 'pot' => 'urgent', 'template_key' => 'accounts.account_deleted', 'body_enc' => 'Your account is deleted.', 'user_id' => $user->id, 'person_id' => $person->id];
    $waits = erasedMessage('waiting', $open, $phone);
    $leaving = erasedMessage('sending', $open, $phone);
    // The same number, and no word that must arrive.
    $other = erasedMessage('waiting', ['template_key' => 'accounts.invitation_received'] + $open, $phone);

    ErasureFixtures::run($request);

    $kept = ['text' => 'Your account is deleted.', 'number' => $phone, 'masked' => '01XXXXXX'.substr($phone, -3)];
    expect(erasedState($waits))->toBe(['status' => 'waiting'] + $kept)
        ->and(erasedState($leaving))->toBe(['status' => 'sending'] + $kept)
        ->and(erasedState($other))->toBe(['status' => 'skipped', 'reason' => 'erased', 'masked' => $kept['masked']]);
});

it('takes the child out of the messages to a parent and leaves the parent', function (): void {
    [$holder, , , $child] = RightsFixtures::family('Karim Ali', 'Tuni');
    $phone = (string) $holder->phone_enc;
    $request = ErasureFixtures::due($this->clock, $child, $holder);
    $about = ['user_id' => $holder->id, 'person_id' => $child->id];
    $sent = erasedMessage('sent', $about, $phone);
    $open = erasedMessage('queued', $about + ['circle' => 'side']);
    $last = erasedMessage('queued', $about + ['template_key' => 'accounts.dependant_deletion_last_notice', 'pot' => 'urgent']);
    $own = erasedMessage('queued', ['user_id' => $holder->id]);
    $ownBefore = erasedState($own);

    ErasureFixtures::run($request);

    expect(array_diff_key(erasedState($sent), ['notice' => 1]))->toBe(['status' => 'sent', 'user' => $holder->id, 'masked' => '01XXXXXX'.substr($phone, -3)])
        ->and(array_diff_key(erasedState($open), ['notice' => 1]))->toBe(['status' => 'skipped', 'reason' => 'erased', 'user' => $holder->id])
        // What a parent must hear in any case still leaves.
        ->and(array_diff_key(erasedState($last), ['notice' => 1]))->toBe(['status' => 'queued', 'user' => $holder->id, 'text' => 'The text'])
        ->and(erasedState($own))->toEqual($ownBefore)
        // The hash of the number is the parent's, so nothing of the child is kept.
        ->and(ErasureFixtures::outcome($request)['message_logs'])->toHaveCount(2)
        ->and(ErasureFixtures::outcome($request)['message_logs'][0])->toStartWith('3 anonymised')
        ->and(ErasureFixtures::outcome($request)['message_logs'][1])->toStartWith('0 kept');
});

it('leaves the messages of a login that had this number before', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    $before = User::factory()->withPhone()->create();
    $request = ErasureFixtures::due($this->clock, $person);
    $id = erasedMessage('sent', ['user_id' => $before->id], (string) $user->phone_enc);
    $was = erasedState($id);

    ErasureFixtures::run($request);

    expect(erasedState($id))->toEqual($was);
});

it('keeps person, thing and text of a message about somebody else who is under a legal hold, and takes the erased login out', function (bool $isAnswered, bool $isHeld): void {
    [$user, $person] = PeopleFixtures::patient('Nasrin Akter');
    [, $patient] = PeopleFixtures::patient('Kamal Hossain');
    $phone = (string) $user->phone_enc;
    $request = ErasureFixtures::due($this->clock, $person);
    if ($isAnswered && $isHeld) {
        LegalHold::factory()->create(['person_id' => $patient->id]);
    } elseif (! $isAnswered) {
        app()->offsetUnset(HeldPeople::class);
    }
    $about = ['user_id' => $user->id, 'person_id' => $patient->id, 'template_key' => 'accounts.dependant_deletion_last_notice'];
    $rows = [
        'waits, no number yet' => erasedMessage('queued', $about),
        'waits, with a number' => erasedMessage('waiting', $about, $phone),
        'to a number' => erasedMessage('queued', ['circle' => 'number', 'to_enc' => $phone] + $about, $phone),
        'with the service' => erasedMessage('sending', $about, $phone),
        'nobody knows' => erasedMessage('unknown', $about + ['pot' => 'urgent', 'must_arrive' => true], $phone),
        'has left' => erasedMessage('sent', $about, $phone),
        'never left' => erasedMessage('skipped', $about),
    ];
    $times = fn (): array => MessageLog::query()->whereKey(array_values($rows))->orderBy('id')->get()->map(fn (MessageLog $row): array => [$row->created_at->toIso8601String(), $row->sent_at?->toIso8601String()])->all();
    $before = $times();
    $own = erasedMessage('queued', ['user_id' => $user->id, 'person_id' => $person->id]);

    ErasureFixtures::run($request);

    $masked = ['masked' => '01XXXXXX'.substr($phone, -3)];
    $kept = ['person' => $patient->id, 'about' => 'booking', 'text' => 'The text'];
    $isKept = $isHeld || ! $isAnswered;
    expect($request->refresh()->status)->toBe('done')
        ->and(erasedState($own))->toBe(['gone' => true])
        ->and(array_map(erasedState(...), $rows))->toEqual($isKept ? [
            'waits, no number yet' => ['status' => 'skipped', 'reason' => 'erased'] + $kept,
            'waits, with a number' => ['status' => 'skipped', 'reason' => 'erased'] + $kept + $masked,
            'to a number' => ['status' => 'skipped', 'reason' => 'erased'] + $kept + $masked,
            'with the service' => ['status' => 'sending'] + $kept + $masked,
            'nobody knows' => ['status' => 'unknown'] + $kept + $masked,
            'has left' => ['status' => 'sent'] + $kept + $masked,
            'never left' => ['status' => 'skipped', 'reason' => 'no_number'] + $kept,
        ] : [
            'waits, no number yet' => ['gone' => true],
            'waits, with a number' => ['status' => 'skipped', 'reason' => 'erased'] + $masked,
            // Its own number and words that go in any case: as before, it still leaves.
            'to a number' => ['status' => 'queued', 'text' => 'The text', 'number' => $phone] + $masked,
            'with the service' => ['status' => 'sending'] + $masked,
            'nobody knows' => ['status' => 'unknown'] + $masked,
            'has left' => ['status' => 'sent'] + $masked,
            'never left' => ['gone' => true],
        ]);
    $lines = implode("\n", ErasureFixtures::outcome($request)['message_logs']);
    if ($isKept) {
        expect($times())->toBe($before)
            ->and($lines)->toContain('7 kept')->toContain('legal hold')
            // The login went out of each: one line in the log of deletions.
            ->and(DB::table('deletion_logs')->whereIn('record_id', array_values($rows))->pluck('method')->all())->toBe(array_fill(0, 7, 'anonymised'));
    } else {
        expect($lines)->not->toContain('legal hold');
    }
})->with(['held' => [true, true], 'not held' => [true, false], 'nobody says who is held' => [false, false]]);

it('sends a held message to nobody after the erasure, whatever the service answers', function (string $answer): void {
    [$user, $person] = PeopleFixtures::patient('Nasrin Akter');
    [, $patient] = PeopleFixtures::patient('Kamal Hossain');
    LegalHold::factory()->create(['person_id' => $patient->id]);
    $request = ErasureFixtures::due($this->clock, $person);
    $service = FakeSmsGateway::bind();
    $id = erasedMessage('queued', ['user_id' => $user->id, 'person_id' => $patient->id, 'template_key' => 'security.new_sign_in', 'pot' => 'urgent', 'about_type' => null, 'about_id' => null]);
    $taken = app(MessageDelivery::class)->take($id) ?? throw new LogicException('not taken');
    ErasureFixtures::run($request);

    app(MessageDelivery::class)->write($taken, ['later' => SmsAnswer::later(5), 'no' => SmsAnswer::refused('no_credit'), 'silence' => SmsAnswer::unknown()][$answer]);
    $this->clock->advance('PT10M');
    MessageFixtures::lookAfter($id);
    MessageFixtures::minute();

    $row = MessageLog::query()->whereKey($id)->sole();
    // The one text that goes is that of the erasure itself, to the number it kept for it.
    expect(array_filter($service->handed, fn ($message): bool => $message->reference === $id))->toBe([])
        ->and($row->status)->toBe($answer === 'silence' ? 'unknown' : 'failed')
        ->and($row->due_at)->toBeNull()
        ->and($row->body_enc)->not->toBeNull()
        ->and([$row->user_id, $row->person_id])->toBe([null, $patient->id]);
})->with(['later', 'no', 'silence']);

// The other way round, a hold on somebody who is erased already, is refused: DataRequestStepsTest and AccountsEraseRaceTest.
it('erases no login under a legal hold, so the look for late rows never takes a message that is held', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    $request = ErasureFixtures::due($this->clock, $person);
    LegalHold::factory()->create(['person_id' => $person->id]);
    $held = erasedMessage('skipped', ['user_id' => $user->id, 'person_id' => $person->id]);
    $planned = ScheduledNotification::factory()->create(['user_id' => $user->id]);

    ErasureFixtures::run($request);

    expect($request->refresh()->status)->not->toBe('done')
        ->and(DB::table('users')->where('id', $user->id)->value('status'))->not->toBe('erased')
        ->and(app(LateRows::class)->end())->toBe(['message_logs' => 0, 'notifications' => 0, 'scheduled_notifications' => 0])
        ->and(erasedState($held))->toMatchArray(['user' => $user->id, 'text' => 'The text'])
        ->and($planned->fresh())->not->toBeNull();
});

it('leaves an invitation to the number alone while a doctor login has the same number', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    $doctor = User::factory()->create(['account_kind' => 'doctor']);
    DB::update('UPDATE users SET phone_enc = p.phone_enc, phone_hash = p.phone_hash FROM users p WHERE p.id = ? AND users.id = ?', [$user->id, $doctor->id]);
    $invitation = erasedMessage('queued', ['circle' => 'number', 'to_enc' => (string) $user->phone_enc, 'user_id' => null], (string) $user->phone_enc);
    $mine = erasedMessage('waiting', ['user_id' => $user->id, 'person_id' => $person->id], (string) $user->phone_enc);

    ErasureFixtures::run(ErasureFixtures::due($this->clock, $person));

    expect(erasedState($invitation))->toMatchArray(['status' => 'queued', 'text' => 'The text', 'number' => (string) $user->phone_enc])
        ->and(erasedState($mine))->toMatchArray(['status' => 'skipped', 'reason' => 'erased'])->not->toHaveKeys(['user', 'person', 'text']);
});

it('deletes the reminders that were planned for them or about them', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    [$nurse] = PeopleFixtures::patient('Nasrin Akter');
    $request = ErasureFixtures::due($this->clock, $person);
    $first = ScheduledNotification::factory()->create(['user_id' => $user->id, 'person_id' => $person->id]);
    ScheduledNotification::factory()->snoozeOf($first)->create(['person_id' => $person->id]);
    ScheduledNotification::factory()->create(['user_id' => $nurse->id, 'person_id' => $person->id]);
    $hers = ScheduledNotification::factory()->create(['user_id' => $nurse->id]);

    ErasureFixtures::run($request);

    expect(ScheduledNotification::query()->pluck('id')->all())->toBe([$hers->id])
        ->and(ErasureFixtures::outcome($request)['scheduled_notifications'][0])->toStartWith('3 deleted');
});

it('runs through whatever is open, in every circle: their own messages and those to a parent about a child', function (string $state, string $circle, string $key): void {
    [$holder, $holderPerson, , $child] = RightsFixtures::family('Karim Ali', 'Tuni');
    [$user, $person] = PeopleFixtures::patient();
    $values = ['circle' => $circle, 'template_key' => $key, 'pot' => 'urgent'];
    $own = erasedMessage($state, $values + ['user_id' => $user->id, 'person_id' => $person->id], (string) $user->phone_enc);
    $parents = erasedMessage($state, $values + ['user_id' => $holder->id, 'person_id' => $child->id], (string) $holder->phone_enc);
    $requests = [ErasureFixtures::due($this->clock, $person), ErasureFixtures::due($this->clock, $child, $holder)];

    foreach ($requests as $request) {
        expect(ErasureFixtures::run($request)->status)->toBe('done');
    }

    // To a parent leaves only what asks for no circle about the child: that question has no answer any more.
    $leaves = $circle === 'login' && $key !== 'booking.confirmed' && $state !== 'unknown';
    $end = in_array($state, ['queued', 'waiting'], true) ? ['status' => 'skipped', 'reason' => 'erased'] : ['status' => $state];
    expect(array_diff_key(erasedState($own), ['masked' => 1]))->toBe($end)
        ->and(array_diff_key(erasedState($parents), ['masked' => 1, 'notice' => 1]))
        ->toBe($leaves ? ['status' => $state, 'user' => $holder->id, 'text' => 'The text'] : $end + ['user' => $holder->id]);
})->with(['queued', 'waiting', 'sending', 'unknown'])->with(['login', 'side', 'side_payments', 'payer', 'critical'])->with(['booking.confirmed', 'accounts.dependant_deletion_last_notice']);
