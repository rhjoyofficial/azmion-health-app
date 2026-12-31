<?php

declare(strict_types=1);

use App\Core\Audit\AuditContext;
use App\Core\Notify\MessageState;
use App\Core\Notify\Models\Notification;
use App\Core\Notify\Models\NotificationTemplate;
use App\Core\Notify\Sms\NoSmsGateway;
use App\Core\Notify\Sms\SmsAnswer;
use App\Core\Notify\Sms\SmsGateway;
use App\Core\Notify\Sms\SmsMessage;
use App\Models\User;
use App\Modules\Accounts\Actions\DataRights\MakeDataRequest;
use App\Modules\Accounts\Models\DataRightsRequest;
use App\Modules\Accounts\Models\FamilyGroup;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\AcceptTakenBack;
use App\Modules\Accounts\Support\DeletionNotices;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Tests\Support\AccessFixtures;
use Tests\Support\DeletionFixtures;
use Tests\Support\FakeSmsGateway;
use Tests\Support\MessageFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\RightsFixtures;

/*
 * plan-WP-08 decisions 29, 33, 42 and 51 (CR-28): what a person, a family and the staff are told of a deletion, from the
 * request to the end. Every text names the day and the button, never a person or a health word; the date in the text is
 * the date that is stored. Who is told: the own login, else the managers now, else (a removed child) the managers of that
 * family, else operations.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    $this->ops = AccessFixtures::staff(['OPS'], 'Ops One');
    $this->notices = app(DeletionNotices::class);
});

const DNOT_BRAND = 'দরদী';

/** key => [text bn, text en] as decision 42 writes them; the brand and the date still open. */
function dnotTexts(): array
{
    return [
        'accounts.deletion_in_progress' => ['{{brand}}: মোছার অনুরোধটি দেখছি। চাইলে এখনও বাতিল করতে পারেন।', '{{brand}}: We are looking at your deletion request. You can still cancel it.'],
        'accounts.deletion_accepted' => ['{{brand}}: আপনার অ্যাকাউন্ট বন্ধ। রাখতে {{date}}-এর মধ্যে সাইন ইন করে "রাখুন" চাপুন। এরপর তথ্য স্থায়ীভাবে মুছে যাবে।', '{{brand}}: Your account is switched off. To keep it, sign in by {{date}} and press Keep. After that day your data is deleted for good.'],
        'accounts.deletion_last_notice' => ['{{brand}}: {{date}}-এর পর তথ্য মুছবে। রাখতে সাইন ইন করে "রাখুন" চাপুন।', '{{brand}}: After {{date}} your data is deleted for good. To keep your account, sign in by then and press Keep.'],
        'accounts.deletion_kept' => ['{{brand}}: অ্যাকাউন্ট আবার চালু। আপনি না করে থাকলে আমাদের জানান।', '{{brand}}: Your account is open again. Nothing was deleted. If this was not you, contact us.'],
        'accounts.deletion_accept_undone' => ['{{brand}}: অ্যাকাউন্ট আবার চালু। মোছার অনুরোধটি আমরা এখনও দেখছি।', '{{brand}}: The account is open again. We are still looking at the deletion request.'],
        'accounts.dependant_deletion_requested' => ['{{brand}}: পরিবারের একজনের তথ্য মোছার অনুরোধ এসেছে। অ্যাপে দেখুন।', '{{brand}}: Someone in your family asked us to delete the record of a member you manage. You can cancel this in My data rights.'],
        'accounts.dependant_deletion_accepted' => ['{{brand}}: পরিবারের একজনের তথ্য বন্ধ। {{date}}-এর মধ্যে রাখতে পারেন।', '{{brand}}: The record of a member you manage is switched off. To keep it, open My data rights by {{date}} and press Keep.'],
        'accounts.dependant_deletion_last_notice' => ['{{brand}}: পরিবারের একজনের তথ্য {{date}}-এর পর মুছবে। অ্যাপে দেখুন।', '{{brand}}: After {{date}} the record of a family member you manage is deleted for good. To keep it, sign in and press Keep.'],
        'accounts.removed_deletion_accepted' => ['{{brand}}: পরিবারের একজনের তথ্য {{date}}-এর পর মুছবে। রাখতে জানান।', '{{brand}}: The record of a removed family member is deleted for good after {{date}}. To keep it, contact us.'],
        'accounts.removed_deletion_last_notice' => ['{{brand}}: পরিবারের একজনের তথ্য {{date}}-এর পর মুছবে। রাখতে জানান।', '{{brand}}: The record of a removed family member is deleted for good after {{date}}. To keep it, contact us.'],
        'accounts.restored_deletion_accepted' => ['{{brand}}: মোছা তথ্য ফিরে এসেছে, বন্ধ আছে। {{date}}-এর পর মুছবে।', '{{brand}}: Deleted data came back in a repair. It is switched off and is deleted for good after {{date}}. You need not do anything.'],
        'accounts.restored_deletion_last_notice' => ['{{brand}}: ফিরে আসা মোছা তথ্য {{date}}-এর পর স্থায়ীভাবে মুছবে।', '{{brand}}: The deleted data that came back in a repair is deleted for good after {{date}}. You need not do anything.'],
    ];
}

/** The people of these tests read English, so the words can be compared. @return array{0: User, 1: User, 2: Person} father, aunt, child */
function dnotFamily(): array
{
    [$father, , $group, $child] = RightsFixtures::family();
    [$aunt, $own] = PeopleFixtures::patient('Salma Khatun');
    PeopleFixtures::adult($group, $own);
    DB::table('users')->whereIn('id', [$father->id, $aunt->id])->update(['locale' => 'en']);
    // A text about a sample person never reaches a service.
    DB::table('persons')->where('id', $child->id)->update(['is_sample' => false]);

    return [$father->refresh(), $aunt->refresh(), $child];
}

/** @return list<string> the texts of this key to this login */
function dnotSent(User $user, string $key): array
{
    return AccessFixtures::texts((string) $user->phone_enc, $key);
}

/** The last notice as SendDeletionNoticeJob gives it. @return list<string> the user ids whose text was handed over */
function dnotLast(DataRightsRequest $request, ?CarbonImmutable $date = null): array
{
    $notices = app(DeletionNotices::class);
    $receivers = $notices->receivers($request);
    $date ??= $request->erase_after;
    $given = [];
    foreach ($receivers as $user) {
        $row = $notices->textLastNotice($request, $user, $date);
        if ($row !== null && MessageState::from($row->status)->handedOver()) {
            $given[] = $user->id;
        }
    }
    $notices->lastNoticeGiven($request, $receivers, $date);

    return $given;
}

/** The job of every minute for a quarter of an hour: the last try of a text is over then. */
function dnotWait(): void
{
    foreach (range(1, 15) as $_) {
        test()->clock->advance('1 minute');
        MessageFixtures::minute();
    }
}

function dnotRemoved(User $father, Person $child): void
{
    $group = FamilyGroup::query()->sole();
    RightsFixtures::remove($father, $group, $child);
    test()->clock->advance('31 days');
}

it('publishes the exact words of the plan in both languages, each in one text but the first notice in Bangla', function (): void {
    $wrong = [];
    foreach (dnotTexts() as $key => [$bn, $en]) {
        foreach (['bn' => $bn, 'en' => $en] as $locale => $body) {
            $stored = NotificationTemplate::query()->where('key', $key)->where('channel', 'sms')->where('locale', $locale)->where('status', 'published')->sole();
            if ($stored->body !== $body) {
                $wrong[] = "{$key} {$locale}: {$stored->body}";
            }
            $sent = strtr($body, ['{{brand}}' => $locale === 'bn' ? DNOT_BRAND : 'Dorodi', '{{date}}' => '20/02/2027']);
            // A Bangla text holds 70 characters (67 a part when it needs more), an English one 160.
            $room = $locale === 'en' ? 160 : ($key === 'accounts.deletion_accepted' ? 134 : 70);
            if (mb_strlen($sent) > $room) {
                $wrong[] = "{$key} {$locale}: ".mb_strlen($sent).' characters';
            }
        }
    }

    expect($wrong)->toBe([]);
});

it('has no in-app row for the two notices a signed-out person cannot read, and one for every other', function (): void {
    $inApp = NotificationTemplate::query()->where('channel', 'in_app')->where('status', 'published')->where('key', 'like', 'accounts.%deletion%')
        ->where('locale', 'bn')->pluck('key')->sort()->values()->all();

    expect($inApp)->toBe([
        'accounts.deletion_accept_undone', 'accounts.deletion_accept_untexted', 'accounts.deletion_in_progress', 'accounts.deletion_kept', 'accounts.deletion_stopped',
        'accounts.dependant_deletion_accepted', 'accounts.dependant_deletion_kept', 'accounts.dependant_deletion_last_notice', 'accounts.dependant_deletion_requested',
        'accounts.removed_deletion_accepted', 'accounts.removed_deletion_in_progress', 'accounts.removed_deletion_last_notice', 'accounts.removed_deletion_untold',
        'accounts.restored_deletion_accepted', 'accounts.restored_deletion_last_notice',
    ]);
});

it('tells the person of the accept and before the end by text alone, with the stored date', function (): void {
    [$user, $person] = PeopleFixtures::patient('Rahima Begum');
    $user->forceFill(['locale' => 'en'])->save();
    $request = DeletionFixtures::off($person);

    $this->notices->accepted($request);
    $given = dnotLast($request, CarbonImmutable::parse('2027-03-20 23:59:59', 'Asia/Dhaka'));

    // The clock stands on 15 Jan 2027, 12:00 in Dhaka: 60 days later is 16 March.
    expect(dnotSent($user, 'accounts.deletion_accepted'))->toBe(['Dorodi: Your account is switched off. To keep it, sign in by 16/03/2027 and press Keep. After that day your data is deleted for good.'])
        ->and(dnotSent($user, 'accounts.deletion_last_notice'))->toBe(['Dorodi: After 20/03/2027 your data is deleted for good. To keep your account, sign in by then and press Keep.'])
        ->and($given)->toBe([$user->id])
        ->and(Notification::query()->where('user_id', $user->id)->count())->toBe(0);
});

it('tells every manager of a dependant of the accept and before the end, in the app and by text, without a name', function (): void {
    [$father, $aunt, $child] = dnotFamily();
    $request = DeletionFixtures::off($child, $father);

    $this->notices->accepted($request);
    $given = dnotLast($request);

    foreach ([$father, $aunt] as $manager) {
        foreach (['accounts.dependant_deletion_accepted' => 'To keep it, open My data rights by 16/03/2027 and press Keep.', 'accounts.dependant_deletion_last_notice' => 'After 16/03/2027'] as $key => $words) {
            $notice = Notification::query()->where('user_id', $manager->id)->where('template_key', $key)->sole();
            expect($notice->body_enc)->toContain($words)->not->toContain('Tuni')
                ->and($notice->person_id)->toBe($child->id)
                ->and(dnotSent($manager, $key))->toHaveCount(1)
                ->and(dnotSent($manager, $key)[0])->toContain('16/03/2027')->not->toContain('Tuni')->not->toContain('{{');
        }
    }
    expect($given)->toEqualCanonicalizing([$father->id, $aunt->id]);
});

// Review RW8F1, L5: the person is signed out and has no notice in the app, so nobody knew.
it('tells operations when the text of an accept did not arrive, without a name', function (string $case, int $told): void {
    [$user, $person] = PeopleFixtures::patient('Rahima Begum');
    $request = DeletionFixtures::off($person, $user);
    if ($case === 'no number') {
        DB::table('users')->where('id', $user->id)->update(['phone_enc' => null, 'phone_hash' => null, 'email' => 'rahima@example.test']);
    }
    $case === 'no service' ? app()->instance(SmsGateway::class, new NoSmsGateway) : FakeSmsGateway::bind()->says(match ($case) {
        'refused' => SmsAnswer::refused('no_credit'),
        'silence' => SmsAnswer::unknown(),
        'refused at first' => fn (SmsMessage $message): SmsAnswer => now()->equalTo(CarbonImmutable::parse('2027-01-15 06:00:00', 'UTC')) ? SmsAnswer::refused('no_credit') : SmsAnswer::accepted('T-1'),
        default => SmsAnswer::accepted('T-1'),
    });

    app(DeletionNotices::class)->accepted($request);
    dnotWait();

    expect(AccessFixtures::notices($this->ops, 'accounts.deletion_accept_untexted'))->toBe($told);
    if ($told === 1) {
        $notice = Notification::query()->where('user_id', $this->ops->id)->where('template_key', 'accounts.deletion_accept_untexted')->sole();
        expect($notice->body_enc)->not->toContain('Rahima')->and($notice->person_id)->toBeNull();
    }
})->with(['no service' => ['no service', 1], 'no number' => ['no number', 1], 'refused' => ['refused', 1], 'silence' => ['silence', 1],
    'refused at first' => ['refused at first', 0], 'handed over' => ['handed over', 0]]);

it('tells operations once when no manager got the text, and the managers still find it in the app', function (): void {
    [$father, $aunt, $child] = dnotFamily();
    $sms = FakeSmsGateway::bind()->says(SmsAnswer::refused('no_credit'));

    app(DeletionNotices::class)->accepted(DeletionFixtures::off($child, $father));
    dnotWait();

    expect(array_unique($sms->numbers()))->toEqualCanonicalizing([(string) $father->phone_enc, (string) $aunt->phone_enc])
        ->and(AccessFixtures::notices($this->ops, 'accounts.deletion_accept_untexted'))->toBe(1)
        ->and(AccessFixtures::notices($father, 'accounts.dependant_deletion_accepted'))->toBe(1);
});

it('sends no text of an accept that was taken back before it left, and calls nobody for it', function (): void {
    [$user, $person] = PeopleFixtures::patient('Rahima Begum');
    $request = DeletionFixtures::off($person, $user);
    $sms = FakeSmsGateway::bind();
    Queue::fakeFor(fn () => app(DeletionNotices::class)->accepted($request));
    app(AcceptTakenBack::class)->handle($request, 'asked by the person');
    dnotWait();

    expect($sms->handed)->toBe([])->and(AccessFixtures::notices($this->ops, 'accounts.deletion_accept_untexted'))->toBe(0);
});

it('tells the managers a removed child was taken from, and operations when nobody of them is left', function (): void {
    [$father, $aunt, $child] = dnotFamily();
    dnotRemoved($father, $child);
    $request = DeletionFixtures::off($child, $this->ops, ['origin' => 'operations']);

    $this->notices->accepted($request);
    expect(AccessFixtures::notices($father, 'accounts.removed_deletion_accepted'))->toBe(1)
        ->and(dnotSent($aunt, 'accounts.removed_deletion_accepted'))->toHaveCount(1)
        ->and(AccessFixtures::notices($this->ops, 'accounts.removed_deletion_accepted'))->toBe(0);

    DB::table('users')->whereIn('id', [$father->id, $aunt->id])->update(['status' => 'locked']);
    $this->notices->accepted($request);
    $given = dnotLast($request);

    expect(AccessFixtures::notices($this->ops, 'accounts.removed_deletion_accepted'))->toBe(1)
        ->and(AccessFixtures::notices($this->ops, 'accounts.removed_deletion_last_notice'))->toBe(1)
        ->and($given)->toBe([])
        ->and(AccessFixtures::notices($father, 'accounts.removed_deletion_accepted'))->toBe(1);
});

it('says of a last notice only that it was handed over when it was', function (?SmsAnswer $answer, bool $given): void {
    [$father, $aunt, $child] = dnotFamily();
    $request = DeletionFixtures::off($child, $father);
    $answer === null ? app()->instance(SmsGateway::class, new NoSmsGateway) : FakeSmsGateway::bind()->says($answer);

    expect(MessageState::from((string) app(DeletionNotices::class)->textLastNotice($request, $father, $request->erase_after)?->status)->handedOver())->toBe($given)
        // The notice in the app comes with the record, never with a text that may not count.
        ->and(Notification::query()->where('template_key', 'accounts.dependant_deletion_last_notice')->count())->toBe(0);
})->with(['no service' => [null, false], 'a clear no' => [SmsAnswer::refused('no_credit'), false], 'silence' => [SmsAnswer::unknown(), false], 'taken' => [SmsAnswer::accepted('T-1'), true]]);

it('tells everybody else when the service breaks at one text (review RW8F0, L5)', function (): void {
    [$father, $aunt, $child] = dnotFamily();
    $request = DeletionFixtures::off($child, $father);
    $sms = FakeSmsGateway::bind()->says(fn (SmsMessage $message): SmsAnswer => throw new RuntimeException('the gateway answered nonsense'), SmsAnswer::accepted('T-2'));

    app(DeletionNotices::class)->accepted($request);

    expect($sms->numbers())->toEqualCanonicalizing([(string) $father->phone_enc, (string) $aunt->phone_enc])
        ->and(AccessFixtures::notices($father, 'accounts.dependant_deletion_accepted'))->toBe(1)
        ->and(AccessFixtures::notices($aunt, 'accounts.dependant_deletion_accepted'))->toBe(1);
});

it('reports a text that has no words, and what it tells of stands', function (): void {
    [$father, $aunt, $child] = dnotFamily();
    NotificationTemplate::query()->where('key', 'accounts.dependant_deletion_accepted')->where('channel', 'sms')->update(['status' => 'retired']);
    Exceptions::fake();

    app(DeletionNotices::class)->accepted(DeletionFixtures::off($child, $father));

    expect(AccessFixtures::notices($father, 'accounts.dependant_deletion_accepted'))->toBe(1)
        ->and(AccessFixtures::notices($this->ops, 'accounts.deletion_accept_untexted'))->toBe(1);
    Exceptions::assertReportedCount(2);
});

it('says that a record was kept: to the person, or to every manager with the name', function (): void {
    [$user, $person] = PeopleFixtures::patient('Rahima Begum');
    $user->forceFill(['locale' => 'en'])->save();
    [$father, $aunt, $child] = dnotFamily();

    $this->notices->kept(DeletionFixtures::asked($person, $user));
    $this->notices->kept(DeletionFixtures::asked($child, $father));

    expect(AccessFixtures::notices($user, 'accounts.deletion_kept'))->toBe(1)
        ->and(dnotSent($user, 'accounts.deletion_kept'))->toHaveCount(1);
    foreach ([$father, $aunt] as $manager) {
        $notice = Notification::query()->where('user_id', $manager->id)->where('template_key', 'accounts.dependant_deletion_kept')->sole();
        expect($notice->body_enc)->toBe('The record of Tuni is open again. Nothing was deleted.')
            ->and($notice->person_id)->toBe($child->id)
            ->and(dnotSent($manager, 'accounts.dependant_deletion_kept'))->toBe([]);
    }
});

it('says that an accept was undone to whoever heard of the accept', function (): void {
    [$user, $person] = PeopleFixtures::patient('Rahima Begum');
    [$father, $aunt, $child] = dnotFamily();
    $this->notices->acceptUndone(DeletionFixtures::asked($person, $user));
    dnotRemoved($father, $child);
    $this->notices->acceptUndone(DeletionFixtures::asked($child, $this->ops, ['origin' => 'operations']));

    foreach ([$user, $father, $aunt] as $told) {
        expect(AccessFixtures::notices($told, 'accounts.deletion_accept_undone'))->toBe(1)
            ->and(dnotSent($told, 'accounts.deletion_accept_undone'))->toHaveCount(1);
    }
});

it('tells operations and the admins, once each, that a deletion stopped, without a name or a reason', function (): void {
    $admin = AccessFixtures::staff(['ADM'], 'Admin One');
    $both = AccessFixtures::staff(['OPS', 'ADM'], 'Both');
    [$user, $person] = PeopleFixtures::patient('Rahima Begum');

    $this->notices->stopped(DeletionFixtures::off($person));

    foreach ([$this->ops, $admin, $both] as $staff) {
        $notice = Notification::query()->where('user_id', $staff->id)->where('template_key', 'accounts.deletion_stopped')->sole();
        expect($notice->body_enc)->not->toContain('Rahima')->and($notice->person_id)->toBeNull();
    }
    expect(Notification::query()->where('user_id', $user->id)->count())->toBe(0);
});

it('tells the other managers when one of them asks for the deletion of a dependant, once, and not the one who asked', function (): void {
    [$father, $aunt, $child] = dnotFamily();
    PeopleFixtures::web($father, stepUp: true);
    DeletionFixtures::steppedUp();

    app(MakeDataRequest::class)->handle($father, $child->id, 'deletion');
    app(MakeDataRequest::class)->handle($father, $child->id, 'deletion');
    app(MakeDataRequest::class)->handle($father, $child->id, 'correction', 'The name is wrong');

    expect(AccessFixtures::notices($aunt, 'accounts.dependant_deletion_requested'))->toBe(1)
        ->and(dnotSent($aunt, 'accounts.dependant_deletion_requested'))->toHaveCount(1)
        ->and(AccessFixtures::notices($father, 'accounts.dependant_deletion_requested'))->toBe(0)
        ->and(dnotSent($father, 'accounts.dependant_deletion_requested'))->toBe([]);
});

it('tells nobody else when a person asks for the own deletion', function (): void {
    [$father] = dnotFamily();
    $own = Person::query()->where('user_id', $father->id)->sole();
    PeopleFixtures::web($father, stepUp: true);
    DeletionFixtures::steppedUp();

    app(MakeDataRequest::class)->handle($father, $own->id, 'deletion');

    expect(Notification::query()->where('template_key', 'accounts.dependant_deletion_requested')->count())->toBe(0);
});

/*
 * A manager who left the family between the writing and the sending hears nothing about the child any more; the one who stays does.
 */
it('asks again who may hear of the deletion of a child when a text leaves', function (string $key, Closure $write): void {
    [$father, $aunt, $child] = dnotFamily();
    $sms = FakeSmsGateway::bind();
    $request = str_ends_with($key, 'requested') ? DataRightsRequest::factory()->create(['person_id' => $child->id, 'requested_by' => $father->id, 'type' => 'deletion']) : DeletionFixtures::off($child, $father);
    [$third, $own] = PeopleFixtures::patient('Nasrin Akter');
    PeopleFixtures::adult(FamilyGroup::query()->sole(), $own);
    Queue::fakeFor(fn () => $write($request, $father));
    DB::table('family_members')->where('person_id', Person::query()->where('user_id', $aunt->id)->sole()->id)->update(['left_at' => now()]);
    app()->forgetScopedInstances();
    dnotWait();

    $end = fn (User $user): string => trim(implode(' ', (array) DB::table('message_logs')->where('user_id', $user->id)->where('template_key', $key)->sole(['status', 'reason'])));
    expect($end($aunt))->toBe('skipped not_in_circle')->and($end($third))->toBe('sent')->and($sms->numbers())->not->toContain((string) $aunt->phone_enc)
        ->and(AccessFixtures::notices(test()->ops, DeletionNotices::UNTEXTED))->toBe(0);
})->with([
    'asked for' => ['accounts.dependant_deletion_requested', fn (DataRightsRequest $request, User $by) => app(DeletionNotices::class)->requested($request, $by)],
    'switched off' => ['accounts.dependant_deletion_accepted', fn (DataRightsRequest $request) => app(DeletionNotices::class)->accepted($request)],
    'accept undone' => ['accounts.deletion_accept_undone', fn (DataRightsRequest $request) => app(DeletionNotices::class)->acceptUndone($request)],
]);

it('gives the waiting deletion back when operations ask for the same person again, and closes nothing', function (): void {
    [$father, , $child] = dnotFamily();
    dnotRemoved($father, $child);
    $request = DeletionFixtures::off($child, $this->ops, ['origin' => 'operations']);
    // Whoever asked has lost the right since: a deletion that waits for its date is still never closed by a new ask.
    DB::table('user_roles')->where('user_id', $this->ops->id)->update(['revoked_at' => now()]);
    $second = AccessFixtures::staff(['OPS'], 'Ops Two');
    $this->actingAs($second);
    app(AuditContext::class)->setActorRole('OPS');

    [$again, $made] = app(MakeDataRequest::class)->forRemoved($second, $child->id, 'deletion', 'The father wrote to us on paper');

    expect($made)->toBeFalse()
        ->and($again->id)->toBe($request->id)
        ->and($request->refresh()->status)->toBe('switched_off')
        ->and(DataRightsRequest::query()->where('person_id', $child->id)->where('type', 'deletion')->count())->toBe(1);
});
