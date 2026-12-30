<?php

declare(strict_types=1);

use App\Core\Notify\AskAgain;
use App\Core\Notify\Circle;
use App\Core\Notify\Contracts\MayStillHear;
use App\Core\Notify\Contracts\ReminderSource;
use App\Core\Notify\Contracts\StillTrue;
use App\Core\Notify\Jobs\SendMessage;
use App\Core\Notify\MessageAbout;
use App\Core\Notify\Models\MessageLog;
use App\Core\Notify\NothingToAsk;
use App\Core\Notify\NoticeRules;
use App\Core\Notify\OutgoingSms;
use App\Core\Notify\Pot;
use App\Core\Notify\ReminderSources;
use App\Core\Notify\Sms\SmsAnswer;
use App\Models\User;
use App\Modules\Accounts\Models\CaregiverLink;
use App\Modules\Payments\Models\Checkout;
use App\Modules\Payments\Models\PatientDue;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\Support\AccessFixtures;
use Tests\Support\BookingFixtures;
use Tests\Support\DeletionFixtures;
use Tests\Support\FakeSmsGateway;
use Tests\Support\MessageFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\RightsFixtures;

/*
 * Asked once more when a message leaves, under the lock of its row and before it costs anything (plan-WP-15 decisions 9 and 13):
 * is the login still open, is the person still there, is this login still in the circle, is it still true? Whoever cannot be
 * asked, because nobody bound an answer, means "do not send", and the log says so.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    $this->sms = FakeSmsGateway::bind();
    [$this->user, $this->person, $this->group, $this->child] = RightsFixtures::family('Karim Ali', 'Tuni');
    // A sample person is written down and never sent; these are to go out.
    DB::table('persons')->where('id', $this->child->id)->update(['is_sample' => false]);
});

function againRow(User $to, Circle $circle, ?string $personId, string $key = 'test.message', ?MessageAbout $about = null, ?string $once = null, ?CarbonImmutable $validUntil = null): string
{
    return MessageFixtures::rowOnly(OutgoingSms::toLogin($to->id, $key, 'A message is waiting.', Pot::Urgent, $circle, $personId, $about ?? MessageFixtures::thing(), once: $once, validUntil: $validUntil));
}

/** The state and the reason after the row was tried now. */
function againTry(string $id): string
{
    SendMessage::dispatchSync($id);
    $row = MessageFixtures::row($id);

    return trim("{$row->status} {$row->reason}");
}

/** An answer that a test gives in the place of a module. */
function againSays(bool $yes): MayStillHear&StillTrue
{
    return new class($yes) implements MayStillHear, StillTrue
    {
        public function __construct(private readonly bool $yes) {}

        public function mayStillHear(string $userId, ?string $personId, ?MessageAbout $about): bool
        {
            return $this->yes;
        }

        public function isStillTrue(string $id, string $templateKey, ?CarbonImmutable $validUntil): bool
        {
            return $this->yes;
        }
    };
}

it('asks a caregiver for the right that this message is about', function (Circle $circle, array $scopes, string $end): void {
    $caregiver = BookingFixtures::caregiver($this->person, $scopes);

    expect(againTry(againRow($caregiver, $circle, $this->person->id)))->toBe($end)
        ->and((int) DB::table('sms_day_pots')->sum('parts'))->toBe($end === 'sent' ? 1 : 0);
})->with([
    'bookings, and may' => [Circle::Side, ['profile', 'bookings'], 'sent'],
    'bookings, and may see the payments only' => [Circle::Side, ['profile', 'payments'], 'skipped not_in_circle'],
    'payments, and may' => [Circle::SidePayments, ['profile', 'payments'], 'sent'],
    'payments, and may see the bookings only' => [Circle::SidePayments, ['profile', 'bookings'], 'skipped not_in_circle'],
]);

it('sends nothing to somebody whose right ended in between', function (string $when, string $who): void {
    [$to, $about] = $who === 'parent' ? [$this->user, $this->child] : [BookingFixtures::caregiver($this->person, ['profile', 'bookings']), $this->person];
    $this->sms->says($when === 'after later' ? SmsAnswer::later(5) : SmsAnswer::unknown(), SmsAnswer::accepted('T-1'));
    $id = againRow($to, Circle::Side, $about->id);
    if ($when !== 'before the first try') {
        againTry($id);
        expect($this->sms->handed)->toHaveCount(1);
    }

    if ($who === 'parent') {
        RightsFixtures::remove($this->user, $this->group, $this->child);
    } else {
        PeopleFixtures::web($to);
        $link = CaregiverLink::query()->where('caregiver_user_id', $to->id)->sole();
        PeopleFixtures::form('delete', "/app/caregiver-links/{$link->id}", [], '/app/caregivers')->assertSessionHasNoErrors();
    }
    app()->forgetScopedInstances();
    $handed = count($this->sms->handed);
    $this->clock->advance('PT1M');
    MessageFixtures::lookAfter($id);

    // After silence the first one may have arrived, and the row keeps saying so.
    expect(againTry($id))->toBe($when === 'after silence' ? 'unknown not_in_circle' : 'skipped not_in_circle')
        ->and(array_filter(array_slice($this->sms->handed, $handed), fn ($message): bool => $message->reference === $id))->toBe([]);
})->with(['before the first try', 'after later', 'after silence'])->with(['caregiver', 'parent']);

it('sends an ordinary text to no login that is switched off, and the words it must hear all the same', function (string $key, string $end): void {
    $id = againRow($this->user, Circle::Login, null, $key);
    User::query()->whereKey($this->user->id)->update(['status' => 'closed', 'closed_at' => now()]);

    expect(againTry($id))->toBe($end);
})->with([
    'ordinary' => ['booking.confirmed', 'skipped switched_off'], 'news of the account' => ['accounts.caregiver_ended', 'skipped switched_off'],
    'the deletion itself' => ['accounts.deletion_accepted', 'sent'], 'a warning' => ['security.new_sign_in', 'sent'],
]);

it('sends nothing about a person who is switched off, except to the parents of a child', function (string $of, string $key, string $end): void {
    // An adult who answers for no child: the last adult of a family cannot be switched off.
    [$user, $person] = $of === 'child' ? [$this->user, $this->child] : PeopleFixtures::patient('Selim Mia');
    DeletionFixtures::off($person, $user);

    expect(againTry(againRow($user, Circle::Login, $person->id, $key)))->toBe($end);
})->with([
    ['child', 'booking.confirmed', 'skipped switched_off'], ['child', 'accounts.dependant_deletion_kept', 'sent'],
    ['adult', 'accounts.caregiver_ended', 'skipped switched_off'], ['adult', 'accounts.deletion_accepted', 'sent'], ['adult', 'security.pin_locked', 'sent'],
]);

it('lets no word pass the circle, also not one that a switched-off login must hear', function (string $key): void {
    [$stranger] = PeopleFixtures::patient('Nobody Known');

    expect(againTry(againRow($stranger, Circle::Side, $this->child->id, $key)))->toBe('skipped not_in_circle');
})->with(['accounts.dependant_deletion_accepted', 'security.new_sign_in']);

it('sends what is about a payment only to the login that paid', function (string $type): void {
    $caregiver = RightsFixtures::caregiver($this->person);
    $thing = $type === 'checkout'
        ? Checkout::factory()->create(['person_id' => $this->person->id, 'payer_user_id' => $caregiver->id])->id
        : PatientDue::factory()->create(['person_id' => $this->person->id, 'payer_user_id' => $caregiver->id])->id;
    app(AskAgain::class)->about($type, fn (): StillTrue => new NothingToAsk);
    $about = new MessageAbout($type, (string) $thing);

    expect(againTry(againRow($caregiver, Circle::Payer, $this->person->id, about: $about)))->toBe('sent')
        ->and(againTry(againRow($this->user, Circle::Payer, $this->person->id, about: $about)))->toBe('skipped not_in_circle')
        ->and(againTry(againRow($caregiver, Circle::Payer, $this->person->id)))->toBe('skipped not_in_circle');
})->with(['checkout', 'patient_due']);

it('sends nothing when nobody bound an answer, and says so in the log', function (Circle $circle, ?string $about): void {
    Log::spy();
    $id = againRow($this->user, $circle, $this->person->id, 'security.new_sign_in', $about === null ? null : new MessageAbout($about, (string) Str::uuid7()));

    expect(againTry($id))->toBe('skipped nobody_to_ask')->and($this->sms->handed)->toBe([])->and((int) DB::table('sms_day_pots')->sum('parts'))->toBe(0);
    Log::shouldHaveReceived('error')->once()->withArgs(fn (string $event, array $what): bool => $event === 'message.nobody_to_ask' && $what['message'] === $id
        && $what['asked'] === ($about ?? $circle->value) && ! str_contains((string) json_encode($what), $this->user->id));
})->with([
    'a dangerous value, until its package binds the circle' => [Circle::Critical, null],
    'a thing that no module answers for' => [Circle::Login, 'something_new'],
]);

it('sends to the circle of a dangerous value as soon as somebody answers for it', function (bool $yes, string $end): void {
    app(AskAgain::class)->circle(Circle::Critical, fn (): MayStillHear => againSays($yes));

    expect(againTry(againRow($this->user, Circle::Critical, $this->person->id)))->toBe($end);
})->with([[true, 'sent'], [false, 'skipped not_in_circle']]);

it('does not send what is no longer true, and lets it be told again when it is', function (): void {
    $booking = (string) Str::uuid7();
    $about = new MessageAbout('test_thing', $booking);
    app(AskAgain::class)->about('test_thing', fn (): StillTrue => againSays(false));
    $first = againRow($this->user, Circle::Login, null, about: $about, once: "test.message:{$booking}");
    expect(againTry($first))->toBe('skipped not_true_any_more');

    app(AskAgain::class)->about('test_thing', fn (): StillTrue => againSays(true));
    $second = againRow($this->user, Circle::Login, null, about: $about, once: "test.message:{$booking}");
    expect($second)->not->toBe('')->and(againTry($second))->toBe('sent')
        ->and(againRow($this->user, Circle::Login, null, about: $about, once: "test.message:{$booking}"))->toBe('');
});

it('keeps the key when the first try may have arrived', function (): void {
    $booking = (string) Str::uuid7();
    $about = new MessageAbout('test_thing', $booking);
    app(AskAgain::class)->about('test_thing', fn (): StillTrue => againSays(true));
    $this->sms->says(SmsAnswer::unknown());
    $id = againRow($this->user, Circle::Login, null, about: $about, once: "test.message:{$booking}");
    againTry($id);
    app(AskAgain::class)->about('test_thing', fn (): StillTrue => againSays(false));
    $this->clock->advance('PT1M');
    MessageFixtures::lookAfter($id);

    expect(MessageFixtures::row($id))->status->toBe('unknown')->reason->toBe('not_true_any_more')
        ->and(againRow($this->user, Circle::Login, null, about: $about, once: "test.message:{$booking}"))->toBe('');
});

it('sends nothing about a sample person to a real login where no log may hold it', function (): void {
    DB::table('persons')->where('id', $this->child->id)->update(['is_sample' => true]);
    MessageFixtures::setting('system.sample_mode', false);

    expect(againTry(againRow($this->user, Circle::Side, $this->child->id)))->toBe('skipped sample')->and($this->sms->handed)->toBe([]);
});

it('sends nothing that names no thing to ask about, unless it tells what has happened', function (string $key, bool $withPerson, string $end): void {
    Log::spy();
    $id = MessageFixtures::rowOnly(OutgoingSms::toLogin($this->user->id, $key, 'A message is waiting.', Pot::Urgent, Circle::Login, $withPerson ? $this->person->id : null));

    expect(againTry($id))->toBe($end);
    $end === 'sent' ? Log::shouldNotHaveReceived('error')
        : Log::shouldHaveReceived('error')->once()->withArgs(fn (string $event, array $what): bool => $event === 'message.nobody_to_ask' && $what['message'] === $id && $what['asked'] === 'about');
})->with([
    'a sender forgot it' => ['booking.confirmed', true, 'skipped nobody_to_ask'],
    'also without a person' => ['booking.confirmed', false, 'skipped nobody_to_ask'],
    'a deletion that may be taken back' => ['accounts.deletion_accepted', true, 'skipped nobody_to_ask'],
    'a warning about a move that may have ended' => ['accounts.phone_move_requested', true, 'skipped nobody_to_ask'],
    'an erasure took it away' => ['accounts.dependant_deletion_last_notice', false, 'sent'],
    'something that has happened' => ['accounts.deletion_kept', true, 'sent'],
    'a warning about the login' => ['security.new_sign_in', true, 'sent'],
    'a word to staff' => ['staff.invite', false, 'sent'],
]);

it('knows the texts that may name no thing, one by one', function (): void {
    $keys = DB::table('notification_templates')->where('channel', 'sms')->distinct()->pluck('key')
        ->filter(fn (string $key): bool => NoticeRules::tellsWhatHappened($key))->sort()->values()->all();

    expect($keys)->toBe([
        'accounts.account_deleted', 'accounts.deletion_accept_undone', 'accounts.deletion_in_progress', 'accounts.deletion_kept', 'accounts.dependant_deletion_requested',
        'accounts.invitation_stopped', 'accounts.phone_move_decided', 'accounts.phone_move_old_number', 'accounts.phone_move_refused', 'accounts.phone_return_old_number',
        'accounts.removed_deletion_in_progress',
        'doctor.last_payout_agreed', 'doctor.last_payout_failed', 'doctor.last_payout_paid',
        'security.new_sign_in', 'security.own_second_step_reset', 'security.payout_account_changed', 'security.phone_change_not_me', 'security.phone_changed', 'security.pin_locked',
        'security.wallet_payout_asked',
        'staff.danger_words', 'staff.invite', 'staff.phone_changed_new', 'staff.phone_changed_old',
    ]);
});

it('has an answer for everything that a sender writes a message about', function (): void {
    $types = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path(), FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }
        // What a task of the office comes from is no message: nothing is sent about it (plan-WP-15 decision 23).
        $code = (string) preg_replace('/TaskKind::\w+, new MessageAbout\(/', '', (string) file_get_contents($file->getPathname()));
        // The word stands in the code, so this test can read it; the places that build one from a row are Core's own.
        preg_match_all('/new MessageAbout\(\s*(?:\'([a-z_]+)\'|([^,]+)),/', $code, $found, PREG_SET_ORDER);
        foreach ($found as $one) {
            if ($one[1] === '') {
                // A planned reminder names its ref_type, which stands in no code here: the next test asks for each of those.
                expect($file->getFilename())->toBeIn(['MessageLog.php', 'PlannedReminders.php']);
            } else {
                $types[$one[1]] = $file->getFilename();
            }
        }
    }

    foreach ($types as $type => $file) {
        expect(app(AskAgain::class)->answersFor($type))->toBeTrue("{$file} writes messages about `{$type}`, and nobody answers whether it is still true");
    }
    expect($types)->toHaveKey('code');
});

/** @return list<string> the words that a package plans reminders with, and nobody says whether they are still true */
function againPlannedWithoutAnswer(): array
{
    return array_values(array_filter(app(ReminderSources::class)->types(), fn (string $type): bool => ! app(AskAgain::class)->answersFor($type)));
}

it('has an answer for every word that a package plans reminders with', function (): void {
    expect(againPlannedWithoutAnswer())->toBe([]);

    // No package plans one yet, so a word made up here shows that the question above finds the one that was forgotten.
    app(ReminderSources::class)->bind('made_up_medicine', fn (): ReminderSource => Mockery::mock(ReminderSource::class));
    expect(againPlannedWithoutAnswer())->toBe(['made_up_medicine']);
    app(AskAgain::class)->about('made_up_medicine', fn (): StillTrue => new NothingToAsk);
    expect(againPlannedWithoutAnswer())->toBe([]);
});

it('has an answer for every circle but the one of a dangerous value', function (): void {
    $without = array_filter(Circle::cases(), fn (Circle $circle): bool => ! app(AskAgain::class)->answersFor($circle));

    expect(array_values($without))->toBe([Circle::Critical]);
});

it('asks again before every try and only about the row it holds', function (): void {
    [$user, $person] = PeopleFixtures::patient('Selim Mia');
    $id = againRow($user, Circle::Side, $person->id);
    expect(againTry($id))->toBe('sent');
    DeletionFixtures::off($person, $user);

    // It has ended: nothing is asked and nothing changes.
    expect(againTry($id))->toBe('sent')->and(MessageLog::query()->count())->toBe(1);
});
