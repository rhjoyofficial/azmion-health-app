<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Accounts\Actions\Caregivers\EndCaregiverLink;
use App\Modules\Accounts\Actions\Family\LeaveFamily;
use App\Modules\Accounts\Actions\Family\RemoveDependant;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Models\PrivacyRule;
use App\Modules\Booking\Models\Booking;
use App\Modules\Calls\Models\Consult;
use App\Modules\Payments\Models\Checkout;
use App\Modules\Payments\Models\PatientDue;
use App\Modules\Payments\Models\WalletAdjustment;
use App\Modules\Payments\Models\WalletPayout;
use App\Modules\Services\Models\ServiceOrder;
use App\Modules\Support\Models\Complaint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Tests\Support\AccessFixtures;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\ComplaintFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\MyBookingFixtures;
use Tests\Support\NoticeFixtures;
use Tests\Support\OfficeFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\ServiceFixtures;
use Tests\Support\VaultFixtures;

uses(RefreshDatabase::class);

/*
 * A right can end after the notice came. From then on the notice shows its title and its time, without text and link (plan-WP-15
 * decision 16). Asked by what the notice is about, on the website and through the API twin alike.
 */

beforeEach(function (): void {
    $this->clock = FlowsFixtures::boot();
    BookingFixtures::shop();
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->doctor = CalendarFixtures::doctor();
    $this->doctorLogin = FlowsFixtures::login(['DOC']);
    DB::table('doctors')->where('id', $this->doctor)->update(['user_id' => $this->doctorLogin->id]);
    $this->booking = OfficeFixtures::confirmed($this->user, $this->person->id, $this->doctor, '2027-01-17 09:00');
    app()->forgetScopedInstances();
});

/** Whole, in both doors: the text, and where it leads. */
function wp15b_whole(User $reader, string $key, ?string $href): void
{
    expect(NoticeFixtures::shown($reader, $key))->toMatchArray(['body' => "Text of {$key}", 'href' => $href]);
    if ($reader->account_kind !== 'staff') {
        expect(NoticeFixtures::inApp($reader, $key)['body'])->toBe("Text of {$key}");
    }
}

/** The title and the time, in both doors. */
function wp15b_titleOnly(User $reader, string $key): void
{
    $shown = NoticeFixtures::shown($reader, $key);
    expect($shown)->toMatchArray(['title' => "Title of {$key}", 'body' => null, 'href' => null])->and($shown['at'])->toBeString();
    if ($reader->account_kind !== 'staff') {
        expect(NoticeFixtures::inApp($reader, $key))->toMatchArray(['title' => "Title of {$key}", 'body' => null, 'link' => null]);
    }
}

function wp15b_booking(User $to, Booking $booking, string $key = 'booking.confirmed', bool $names = true): void
{
    NoticeFixtures::row($to, $key, ['type' => 'booking', 'id' => $booking->id, 'person' => $names ? $booking->person_id : null]);
}

it('leads the person to their own booking', function (): void {
    wp15b_booking($this->user, $this->booking);

    wp15b_whole($this->user, 'booking.confirmed', "/app/people/{$this->person->id}/bookings/{$this->booking->id}");
    expect(NoticeFixtures::inApp($this->user, 'booking.confirmed')['link'])->toBe(['type' => 'booking', 'id' => $this->booking->id]);
});

it('takes the text from a son whose care ended, though both stay in one family', function (): void {
    $son = BookingFixtures::caregiver($this->person, ['bookings', 'payments']);
    $group = PeopleFixtures::group($this->person);
    PeopleFixtures::adult($group, Person::query()->where('user_id', $son->id)->sole());
    wp15b_booking($son, $this->booking);
    wp15b_whole($son, 'booking.confirmed', "/app/people/{$this->person->id}/bookings/{$this->booking->id}");

    app(EndCaregiverLink::class)->handle($this->user, (string) DB::table('caregiver_links')->where('caregiver_user_id', $son->id)->value('id'));

    wp15b_titleOnly($son, 'booking.confirmed');
});

it('shows no booking to a caregiver who has only the prescriptions', function (): void {
    $caregiver = BookingFixtures::caregiver($this->person, ['prescriptions']);
    wp15b_booking($caregiver, $this->booking);

    wp15b_titleOnly($caregiver, 'booking.confirmed');
});

it('shows no notice of a booking to somebody it is only shared with', function (): void {
    [$reader] = PeopleFixtures::patient('Salma Khatun');
    PeopleFixtures::adult(PeopleFixtures::group($this->person), Person::query()->where('user_id', $reader->id)->sole());
    PeopleFixtures::share($this->person, $reader, ['bookings']);
    wp15b_booking($reader, $this->booking);

    wp15b_titleOnly($reader, 'booking.confirmed');
});

it('hides the text of a consult that was hidden from the reader, and of no other', function (): void {
    $caregiver = BookingFixtures::caregiver($this->person, ['bookings']);
    $other = OfficeFixtures::confirmed($this->user, $this->person->id, $this->doctor, '2027-01-18 09:00');
    wp15b_booking($caregiver, $this->booking);
    wp15b_booking($caregiver, $other, 'booking.moved');
    PrivacyRule::factory()->create([
        'person_id' => $this->person->id, 'item_type' => 'consult', 'item_id' => DB::table('consults')->where('booking_id', $this->booking->id)->value('id'),
        'hidden_from_user_id' => $caregiver->id,
    ]);

    wp15b_titleOnly($caregiver, 'booking.confirmed');
    wp15b_whole($caregiver, 'booking.moved', "/app/people/{$this->person->id}/bookings/{$other->id}");
});

it('shows an adult of the same family who has no other right only the news of the family itself', function (): void {
    [$adult, $adultPerson] = PeopleFixtures::patient('Salma Khatun');
    PeopleFixtures::adult(PeopleFixtures::group($this->person), $adultPerson);
    NoticeFixtures::row($this->user, 'accounts.invitation_accepted', ['type' => 'family_member', 'person' => $adultPerson->id]);
    NoticeFixtures::row($this->user, 'accounts.caregiver_link_changed', ['person' => $adultPerson->id]);
    NoticeFixtures::row($this->user, 'accounts.data_request_updated', ['person' => $adultPerson->id]);
    wp15b_booking($adult, $this->booking);

    // "X joined your family. If this is the wrong person, remove them": the holder has no right to the records of X.
    wp15b_whole($this->user, 'accounts.invitation_accepted', '/app/family');
    wp15b_titleOnly($this->user, 'accounts.caregiver_link_changed');
    wp15b_titleOnly($this->user, 'accounts.data_request_updated');
    wp15b_titleOnly($adult, 'booking.confirmed');
});

it('takes the news of a child from a manager who left the family, and leaves it with the one who stayed', function (): void {
    $group = PeopleFixtures::group($this->person);
    [$manager, $managerPerson] = PeopleFixtures::patient('Karim Uddin');
    PeopleFixtures::adult($group, $managerPerson);
    $child = PeopleFixtures::dependant($group);
    foreach ([$this->user, $manager] as $each) {
        NoticeFixtures::row($each, 'accounts.export_ready', ['person' => $child->id]);
        NoticeFixtures::row($each, 'accounts.own_account_offer', ['person' => $child->id]);
    }
    wp15b_whole($manager, 'accounts.export_ready', null);

    app()->forgetScopedInstances();
    AccessFixtures::signIn($manager);
    app(LeaveFamily::class)->handle($manager, $group->id);

    wp15b_titleOnly($manager, 'accounts.export_ready');
    wp15b_titleOnly($manager, 'accounts.own_account_offer');
    wp15b_whole($this->user, 'accounts.export_ready', null);
});

it('goes on telling a manager about a child who was removed, for as long as it can be brought back', function (): void {
    $group = PeopleFixtures::group($this->person);
    $child = PeopleFixtures::dependant($group);
    NoticeFixtures::row($this->user, 'accounts.dependant_removed', ['person' => $child->id]);
    app()->forgetScopedInstances();
    AccessFixtures::signIn($this->user);
    app(RemoveDependant::class)->handle($this->user, $group->id, $child->id);
    wp15b_whole($this->user, 'accounts.dependant_removed', null);

    $this->clock->advance('+1 year');

    wp15b_titleOnly($this->user, 'accounts.dependant_removed');
});

it('says nothing more about a person who was erased', function (): void {
    $group = PeopleFixtures::group($this->person);
    $child = PeopleFixtures::dependant($group);
    NoticeFixtures::row($this->user, 'accounts.invitation_accepted', ['type' => 'family_member', 'person' => $child->id]);
    wp15b_whole($this->user, 'accounts.invitation_accepted', '/app/family');

    DB::table('persons')->where('id', $child->id)->update(['erased_at' => now()]);

    wp15b_titleOnly($this->user, 'accounts.invitation_accepted');
});

it('leads the doctor to the own booking, and tells nothing of one that went to a colleague', function (): void {
    $colleague = OfficeFixtures::confirmed($this->user, $this->person->id, CalendarFixtures::doctor(), '2027-01-18 09:00');
    wp15b_booking($this->doctorLogin, $this->booking, 'booking.doctor_new', names: false);
    wp15b_booking($this->doctorLogin, $colleague, 'booking.doctor_moved', names: false);

    wp15b_whole($this->doctorLogin, 'booking.doctor_new', "/console/bookings/{$this->booking->id}");
    wp15b_titleOnly($this->doctorLogin, 'booking.doctor_moved');
});

it('tells a doctor which hour is free again, without a link to the closed page', function (): void {
    wp15b_booking($this->doctorLogin, $this->booking, 'booking.doctor_cancelled', names: false);
    DB::table('bookings')->where('id', $this->booking->id)->update(['status' => 'cancelled']);

    wp15b_whole($this->doctorLogin, 'booking.doctor_cancelled', null);
    expect(NoticeFixtures::inApp($this->doctorLogin, 'booking.doctor_cancelled')['link'])->toBeNull();
});

it('shows a suspended doctor no booking', function (): void {
    wp15b_booking($this->doctorLogin, $this->booking, 'booking.doctor_new', names: false);
    DB::table('doctors')->where('id', $this->doctor)->update(['status' => 'suspended', 'is_bookable' => false]);

    wp15b_titleOnly($this->doctorLogin, 'booking.doctor_new');
});

it('shows the office a booking only while the role reads the list', function (array $roles, bool $reads): void {
    $staff = AccessFixtures::staff($roles);
    wp15b_booking($staff, $this->booking, 'booking.office_doctor_out', names: false);

    $reads ? wp15b_whole($staff, 'booking.office_doctor_out', "/admin/bookings/{$this->booking->id}") : wp15b_titleOnly($staff, 'booking.office_doctor_out');
})->with(['operations' => [['OPS'], true], 'a role without the list' => [['CE'], false]]);

it('shows money only to the login that paid, whoever else may see the person', function (string $area, string $type, string $page, Closure $make): void {
    $thing = $make($this->person->id, $this->user->id)->id;
    $caregiver = BookingFixtures::caregiver($this->person, ['bookings', 'payments']);
    foreach ([$this->user, $caregiver] as $each) {
        NoticeFixtures::row($each, "{$area}.news", ['type' => $type, 'id' => $thing, 'person' => $this->person->id]);
    }
    NoticeFixtures::row($this->user, "{$area}.of_nothing", ['type' => $type, 'person' => $this->person->id]);

    wp15b_whole($this->user, "{$area}.news", str_replace('ID', $thing, $page));
    wp15b_titleOnly($caregiver, "{$area}.news");
    wp15b_titleOnly($this->user, "{$area}.of_nothing");
})->with([
    'a payment' => ['money', 'checkout', '/app/payments/ID', fn (string $person, string $payer) => Checkout::factory()->create(['person_id' => $person, 'payer_user_id' => $payer])],
    'a payment, by the shared words' => ['payment', 'checkout', '/app/payments/ID', fn (string $person, string $payer) => Checkout::factory()->create(['person_id' => $person, 'payer_user_id' => $payer])],
    // The wallet shows the dues of its owner, all on one page (WP-13b).
    'a sum still to pay' => ['payment', 'patient_due', '/app/wallet', fn (string $person, string $payer) => PatientDue::factory()->create(['person_id' => $person, 'payer_user_id' => $payer])],
    'a change of the wallet' => ['money', 'wallet_adjustment', '/app/wallet', fn (string $person, string $payer) => WalletAdjustment::factory()->create(['user_id' => $payer])],
    'wallet money that goes out' => ['money', 'wallet_payout', '/app/wallet', fn (string $person, string $payer) => WalletPayout::factory()->create(['user_id' => $payer])],
]);

it('shows finance a notice about money only while the role may open the page', function (string $type, string $page, string $right): void {
    $thing = (string) Str::uuid7();
    [$finance, $before, $office] = [AccessFixtures::staff(['FIN']), AccessFixtures::staff(['FIN', 'CE']), AccessFixtures::staff(['CE'])];
    foreach ([$finance, $before, $office] as $each) {
        NoticeFixtures::row($each, 'money.finance_request', ['type' => $type, 'id' => $thing]);
    }
    DB::table('user_roles')->where('user_id', $before->id)->where('role_id', DB::table('roles')->where('code', 'FIN')->value('id'))->update(['revoked_at' => now()]);
    expect(Gate::forUser($finance)->allows($right))->toBeTrue();

    wp15b_whole($finance, 'money.finance_request', str_replace('ID', $thing, $page));
    wp15b_titleOnly($before, 'money.finance_request');
    wp15b_titleOnly($office, 'money.finance_request');
})->with([
    'a payment' => ['payment', '/admin/money/payments/ID', 'payments.ledger.read'],
    'a request' => ['refund_request', '/admin/money/refunds?request=ID', 'payments.refunds.issue'],
    'what the night found' => ['money_difference', '/admin/money/differences', 'payments.reconciliation.run'],
    'a doctor who wants to withdraw' => ['withdrawal_request', '/admin/money/withdrawals', 'payments.withdrawals.decide'],
    'a patient who wants wallet money on an account' => ['wallet_payout', '/admin/money/wallet-payouts', 'payments.balances.adjust'],
]);

it('leads the patient to the booking, and the doctor to the writing page, after a consult', function (): void {
    $consult = Consult::query()->where('booking_id', $this->booking->id)->sole();
    wp15b_booking($this->user, $this->booking, 'consult.closed_for_doctor');
    NoticeFixtures::row($this->doctorLogin, 'consult.not_signed', ['type' => 'consult_prescription', 'id' => $consult->id]);
    [$other] = VaultFixtures::doctor();
    NoticeFixtures::row($other, 'consult.not_signed', ['type' => 'consult_prescription', 'id' => $consult->id]);
    NoticeFixtures::row($this->user, 'consult.not_signed', ['type' => 'consult_prescription', 'id' => $consult->id]);

    wp15b_whole($this->user, 'consult.closed_for_doctor', "/app/people/{$this->person->id}/bookings/{$this->booking->id}");
    wp15b_whole($this->doctorLogin, 'consult.not_signed', "/console/consults/{$consult->id}/prescription");
    wp15b_titleOnly($other, 'consult.not_signed');
    wp15b_titleOnly($this->user, 'consult.not_signed');
});

it('tells whoever sent a file that it was stopped and what to do now, and shows no words when the row names a person', function (string $key): void {
    NoticeFixtures::row($this->user, $key);
    wp15b_whole($this->user, $key, null);

    // Ours name nobody (TellOfRefusedFileJob). One that does is none of ours.
    NoticeFixtures::row($this->doctorLogin, $key, ['person' => $this->person->id]);
    wp15b_titleOnly($this->doctorLogin, $key);
})->with(['files.refused', 'files.unchecked']);

it('has a branch for the first word of every notice that the app shows', function (): void {
    $areas = DB::table('notification_templates')->where('channel', 'in_app')->distinct()->pluck('key')->map(fn (string $key): string => Str::before($key, '.'))->unique()->values()->all();

    // A new word here needs its answer in ReadableNotices and a test like those below, or its notices have a title and nothing else.
    expect($areas)->toEqualCanonicalizing([
        'accounts', 'assist', 'booking', 'call', 'chat', 'complaint', 'consult', 'doctor', 'files', 'money', 'order', 'perks', 'prescription', 'record', 'recording', 'referral',
        'review', 'security', 'staff', 'support', 'system', 'vault',
    ])->and(DB::table('notification_templates')->where('channel', 'in_app')->where('key', 'like', 'vault.%')->distinct()->pluck('key')->all())->toEqualCanonicalizing([
        'vault.share.received', 'vault.share.started', 'vault.report_withdrawn', 'vault.report_withdrawn.doctor',
        // AlertNoticesSeenTest.
        'vault.critical_alert.raised', 'vault.critical_alert.escalated', 'vault.critical_alert.doctor_acted',
    ]);
});

it('leads to the room of the call whoever may come in today, and nobody from whom the consult is hidden', function (string $key): void {
    $consult = Consult::query()->where('booking_id', $this->booking->id)->sole();
    $helper = BookingFixtures::caregiver($this->person, ['consults', 'consult_on_behalf']);
    $papers = BookingFixtures::caregiver($this->person, ['prescriptions']);
    foreach ([$this->user, $helper, $papers] as $each) {
        NoticeFixtures::row($each, $key, ['type' => 'consult', 'id' => $consult->id, 'person' => $this->person->id]);
    }
    $room = "/app/people/{$this->person->id}/consults/{$consult->id}/call";

    wp15b_whole($this->user, $key, $room);
    wp15b_whole($helper, $key, $room);
    wp15b_titleOnly($papers, $key);

    MyBookingFixtures::hide($this->booking, $helper);
    wp15b_titleOnly($helper, $key);
    wp15b_whole($this->user, $key, $room);
})->with(['the ring' => ['call.ringing'], 'the doctor is gone for a moment' => ['call.doctor_gone']]);

it('leads whoever was invited into a call to the page for the code', function (): void {
    NoticeFixtures::row($this->user, 'call.invited', ['type' => 'call_invite', 'id' => (string) Str::uuid7()]);

    wp15b_whole($this->user, 'call.invited', '/app/calls/code');
});

it('leads to "who saw my data" after a record was opened in an emergency, but no caregiver', function (): void {
    $helper = BookingFixtures::caregiver($this->person, ['bookings', 'vault_all']);
    foreach ([$this->user, $helper] as $each) {
        NoticeFixtures::row($each, 'record.emergency_opened', ['type' => 'record_access', 'id' => (string) Str::uuid7(), 'person' => $this->person->id]);
    }

    wp15b_whole($this->user, 'record.emergency_opened', "/app/account/access-log?filter[person]={$this->person->id}");
    wp15b_titleOnly($helper, 'record.emergency_opened');
});

it('tells that tokens have arrived', function (): void {
    NoticeFixtures::row($this->user, 'perks.tokens_arrived');

    wp15b_whole($this->user, 'perks.tokens_arrived', null);
});

it('leads to the answer of a complaint, while the login may read the answers', function (): void {
    $mine = ComplaintFixtures::filed($this->user);
    $son = BookingFixtures::caregiver($this->person, ['bookings', 'consults']);
    $theirs = Complaint::factory()->create(['person_id' => $this->person->id, 'raised_by' => $son->id]);
    [$stranger] = PeopleFixtures::patient('Salma Khatun');
    foreach ([[$this->user, $mine], [$son, $theirs], [$stranger, $mine]] as [$reader, $complaint]) {
        NoticeFixtures::row($reader, 'complaint.answered', ['type' => 'complaint', 'id' => $complaint->id]);
    }

    wp15b_whole($this->user, 'complaint.answered', "/app/complaints/{$mine->id}");
    wp15b_whole($son, 'complaint.answered', "/app/complaints/{$theirs->id}");
    wp15b_titleOnly($stranger, 'complaint.answered');

    app(EndCaregiverLink::class)->handle($this->user, (string) DB::table('caregiver_links')->where('caregiver_user_id', $son->id)->value('id'));
    wp15b_titleOnly($son, 'complaint.answered');
});

it('opens no notice for finance to a patient, though the money is theirs', function (): void {
    $basket = Checkout::factory()->create(['person_id' => $this->person->id, 'payer_user_id' => $this->user->id]);
    NoticeFixtures::row($this->user, 'money.finance_held', ['type' => 'payment', 'id' => $basket->id]);

    wp15b_titleOnly($this->user, 'money.finance_held');
});

/** A notice that papers were shared: to the doctor, or to those who answer for the person. */
function wp15b_share(User $to, Person $person, string $key): void
{
    NoticeFixtures::row($to, $key, ['type' => 'vault_shares', 'id' => $person->id, 'person' => $person->id]);
}

it('leads a doctor to shared papers while the share lives', function (Closure $end): void {
    $item = VaultFixtures::item($this->person, ['uploaded_by' => $this->user->id]);
    $grant = VaultFixtures::shareWithDoctor($item, $this->doctor);
    wp15b_share($this->doctorLogin, $this->person, 'vault.share.received');
    wp15b_whole($this->doctorLogin, 'vault.share.received', "/console/shared-records/{$this->person->id}");

    $end($item, $grant, $this->doctorLogin);

    wp15b_titleOnly($this->doctorLogin, 'vault.share.received');
})->with([
    'it ended' => [fn () => test()->clock->advance('+2 days')],
    'it was stopped' => [fn ($item, string $grant) => DB::table('access_grants')->where('id', $grant)->update(['revoked_at' => now()])],
    'the paper was hidden from the doctor' => [fn ($item, string $grant, User $doctor) => VaultFixtures::hide($item, $doctor)],
    'the paper was hidden from everyone' => [fn ($item) => VaultFixtures::hide($item)],
    'the doctor was suspended' => [fn () => DB::table('doctors')->where('id', test()->doctor)->update(['status' => 'suspended', 'is_bookable' => false])],
]);

it('tells another doctor nothing of shared papers', function (): void {
    VaultFixtures::shareWithDoctor(VaultFixtures::item($this->person, ['uploaded_by' => $this->user->id]), $this->doctor);
    [$other] = VaultFixtures::doctor();
    wp15b_share($other, $this->person, 'vault.share.received');

    wp15b_titleOnly($other, 'vault.share.received');
});

it('tells only the person and a manager that papers were shared, not somebody who is only a caregiver now', function (): void {
    $caregiver = BookingFixtures::caregiver($this->person, ['vault_all', 'bookings']);
    wp15b_share($this->user, $this->person, 'vault.share.started');
    wp15b_share($caregiver, $this->person, 'vault.share.started');

    wp15b_whole($this->user, 'vault.share.started', "/app/people/{$this->person->id}/vault/shares");
    wp15b_titleOnly($caregiver, 'vault.share.started');

    $group = PeopleFixtures::group($this->person);
    $child = PeopleFixtures::dependant($group);
    wp15b_share($this->user, $child, 'vault.share.received');
    // The words to a doctor are not for the family, though it may see everything of the child.
    wp15b_titleOnly($this->user, 'vault.share.received');
});

it('is closed for everything nobody has thought of', function (string $key, array $over): void {
    NoticeFixtures::row($this->user, $key, $over + ['person' => $this->person->id]);

    // The own person, whom this login may see in every way there is.
    wp15b_titleOnly($this->user, $key);
})->with([
    'a new key' => ['laboratory.result_is_there', []],
    'a new key without a person' => ['laboratory.result_is_there', ['person' => null]],
    'a key without an area' => ['news', []],
    'a thing of an unknown type' => ['accounts.export_ready', ['type' => 'laboratory_result']],
    'a thing without a real id' => ['accounts.invitation_accepted', ['type' => 'family_member', 'id' => 'x']],
    'a booking that names no booking' => ['booking.confirmed', []],
    'a booking that is gone' => ['booking.confirmed', ['type' => 'booking']],
    'another word about papers' => ['vault.item_is_ready', ['type' => 'vault_shares']],
    'a word of the account about a booking' => ['accounts.export_ready', ['type' => 'booking']],
]);

it('tells of a report that was taken back who answers for the person, and the doctor while they may read records', function (): void {
    $caregiver = BookingFixtures::caregiver($this->person, ['vault_all', 'bookings']);
    $row = fn (User $to, string $key) => NoticeFixtures::row($to, $key, ['type' => 'withdrawn_report', 'id' => (string) Str::uuid7(), 'person' => $this->person->id]);
    $row($this->user, 'vault.report_withdrawn');
    $row($caregiver, 'vault.report_withdrawn');
    $row($this->doctorLogin, 'vault.report_withdrawn.doctor');

    wp15b_whole($this->user, 'vault.report_withdrawn', "/app/people/{$this->person->id}/vault/values");
    wp15b_titleOnly($caregiver, 'vault.report_withdrawn');
    wp15b_whole($this->doctorLogin, 'vault.report_withdrawn.doctor', '/console/shared-records');

    DB::table('doctors')->where('id', $this->doctor)->update(['status' => 'suspended', 'is_bookable' => false]);
    app()->forgetScopedInstances();
    wp15b_titleOnly($this->doctorLogin, 'vault.report_withdrawn.doctor');
});

it('tells of an order whoever may open it: the side of the patient, and the partner while the login works there', function (): void {
    $lab = ServiceFixtures::lab();
    $order = ServiceFixtures::unpaid($this->user, $this->person->id, 500, $lab);
    ServiceOrder::query()->whereKey($order->id)->update(['status' => 'cancelled']);
    $desk = ServiceFixtures::partnerLogin($lab);
    $caregiver = BookingFixtures::caregiver($this->person, ['bookings']);
    $payer = BookingFixtures::caregiver($this->person, ['payments']);
    foreach ([$this->user, $caregiver, $payer] as $one) {
        NoticeFixtures::row($one, 'order.ended', ['type' => 'service_order', 'id' => $order->id, 'person' => $this->person->id]);
    }
    NoticeFixtures::row($desk, 'order.stopped', ['type' => 'partner_order', 'id' => $order->id]);

    wp15b_whole($this->user, 'order.ended', "/app/people/{$this->person->id}/orders/{$order->id}");
    wp15b_whole($caregiver, 'order.ended', "/app/people/{$this->person->id}/orders/{$order->id}");
    wp15b_titleOnly($payer, 'order.ended');
    // It was never sent to the lab, so the lab knows nothing of it.
    wp15b_titleOnly($desk, 'order.stopped');
});

it('shows the receiver what names no person', function (): void {
    $staff = AccessFixtures::staff(['OPS']);
    NoticeFixtures::row($this->user, 'security.new_sign_in');
    NoticeFixtures::row($this->user, 'accounts.holder_transferred');
    NoticeFixtures::row($staff, 'staff.sms_pot_full');
    NoticeFixtures::row($this->doctorLogin, 'doctor.shift_published');

    wp15b_whole($this->user, 'security.new_sign_in', null);
    wp15b_whole($this->user, 'accounts.holder_transferred', null);
    wp15b_whole($staff, 'staff.sms_pot_full', null);
    wp15b_whole($this->doctorLogin, 'doctor.shift_published', null);
});
