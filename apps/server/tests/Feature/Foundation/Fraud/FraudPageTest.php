<?php

declare(strict_types=1);

use App\Core\Crypto\BlindIndex;
use App\Models\User;
use App\Modules\Accounts\Models\Person;
use App\Modules\Foundation\Actions\Fraud\DecideFraudSignal;
use App\Modules\Foundation\Fraud\FraudSubject;
use App\Modules\Foundation\Models\DeviceSession;
use App\Modules\Foundation\Models\FraudSignal;
use App\Modules\Perks\Models\InviteCode;
use App\Modules\Perks\Models\InviteRedemption;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\AccessFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\RightsFixtures;
use Tests\Support\TextFixtures;

/*
 * AD-24, the list of misuse (plan-WP-25 decision 23, spec/05 and spec/06): a person looks and decides, and nothing happens by itself. Names
 * stand on the page of one line only, and each look and each decision is written down.
 */

const W25D_PAGE = '/admin/fraud';

const W25D_NOTE = 'Four neighbours share this phone';

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    $this->ann = AccessFixtures::staff(['OPS'], 'Ann Office');
    RightsFixtures::panel($this->ann);
});

/** @return array<string, mixed> */
function w25d_list(string $query = ''): array
{
    return TextFixtures::page(W25D_PAGE.$query, 'admin/fraud/index', 'FraudPage', 'pages/admin/fraud/types.ts');
}

/** @return array<string, mixed> */
function w25d_show(FraudSignal $line): array
{
    return TextFixtures::page(W25D_PAGE."/{$line->id}", 'admin/fraud/show', 'FraudSignalPage', 'pages/admin/fraud/types.ts');
}

function w25d_decide(FraudSignal $line, string $as = 'dismissed', string $note = W25D_NOTE): TestResponse
{
    return PeopleFixtures::form('post', W25D_PAGE."/{$line->id}/decide", ['as' => $as, 'note' => $note], W25D_PAGE."/{$line->id}");
}

/** A line about one login. */
function w25d_about(User $user, string $signal = 'repeated_refunds', array $more = []): FraudSignal
{
    return FraudSignal::factory()->create(['signal' => $signal, 'subject_type' => 'user', 'subject_id' => $user->id, 'details' => ['days' => 30, 'late_cancels' => 1, 'by_hand' => 2], 'amount' => 3, ...$more]);
}

/** A line about a device with these logins on it. @param list<User> $users */
function w25d_device(array $users): FraudSignal
{
    $mark = hash('sha256', 'one phone', true);
    foreach ($users as $user) {
        DeviceSession::factory()->create(['user_id' => $user->id, 'device_fingerprint_hash' => $mark]);
    }

    return FraudSignal::factory()->create(['subject_type' => 'device', 'subject_id' => FraudSubject::id($mark), 'device_fingerprint_hash' => $mark, 'details' => ['accounts' => count($users)], 'amount' => count($users)]);
}

it('lists what is open, newest first, without a name and without a word of the note', function (): void {
    [$user] = PeopleFixtures::patient('Rahima Begum');
    $old = w25d_about($user, more: ['created_at' => '2027-01-10 06:00+00', 'last_at' => '2027-01-14 06:00+00', 'times' => 4]);
    $new = w25d_device([$user]);
    $done = w25d_about(User::factory()->create(), more: ['status' => 'confirmed', 'reviewed_at' => '2027-01-14 06:00+00', 'decided_note' => W25D_NOTE, 'quiet_until' => '2027-04-14 06:00+00']);

    $page = w25d_list();
    expect(array_column($page['rows']['data'], 'id'))->toBe([$new->id, $old->id])
        ->and($page['rows']['data'][1])->toMatchArray(['signal' => 'repeated_refunds', 'kind' => null, 'status' => 'open', 'amount' => 3, 'times' => 4, 'firstAt' => '2027-01-10T12:00:00+06:00', 'lastAt' => '2027-01-14T12:00:00+06:00', 'url' => W25D_PAGE."/{$old->id}"])
        ->and((string) json_encode($page))->not->toContain('Rahima')->not->toContain($user->id)->not->toContain(W25D_NOTE)
        ->and(array_column(w25d_list('?filter[status]=confirmed')['rows']['data'], 'id'))->toBe([$done->id])
        ->and(array_column(w25d_list('?filter[signal]=repeated_refunds')['rows']['data'], 'id'))->toBe([$old->id])
        ->and($page['signals'])->toBe(['many_accounts_one_device', 'repeated_refunds', 'coupon_abuse', 'otp_flood', 'other'])
        ->and(AccessFixtures::audits('fraud_signal.opened'))->toBe([]);
    $this->getJson(W25D_PAGE.'?filter[status]=gone')->assertStatus(422);
});

it('shows who is on the device, family by family, without a number, and writes the look down', function (): void {
    [$rahima, $one] = PeopleFixtures::patient('Rahima Begum');
    [$karim, $two] = PeopleFixtures::patient('Karim Ali');
    [$stranger] = PeopleFixtures::patient('Jamal Mia');
    PeopleFixtures::adult(PeopleFixtures::group($one), $two);
    $line = w25d_device([$rahima, $karim, $stranger]);

    $page = w25d_show($line);
    $house = collect($page['people'])->pluck('household', 'name');
    expect($house)->toHaveCount(3)->and($house['Rahima Begum'])->toBe($house['Karim Ali'])->and($house['Jamal Mia'])->not->toBe($house['Karim Ali'])
        ->and($page['line'])->toMatchArray(['signal' => 'many_accounts_one_device', 'amount' => 3, 'isAboutDevice' => true, 'facts' => [['key' => 'accounts', 'value' => 3]]])
        ->and($page['decideUrl'])->toBe(W25D_PAGE."/{$line->id}/decide")->and($page['decision'])->toBeNull();
    $text = (string) json_encode($page);
    foreach ([$rahima, $karim, $stranger] as $user) {
        expect($text)->not->toContain(substr((string) $user->phone_enc, -7))->not->toContain($user->id);
    }
    $looks = AccessFixtures::audits('fraud_signal.opened');
    expect($looks)->toHaveCount(1)->and($looks[0]->actor_user_id)->toBe($this->ann->id)->and($looks[0]->subject_id)->toBe($line->id);
});

it('says of a flood of codes that somebody asked, and names no login, also when the number has one', function (): void {
    [$user] = PeopleFixtures::patient('Rahima Begum');
    $line = FraudSignal::factory()->create(['signal' => 'otp_flood', 'subject_type' => 'number', 'subject_id' => FraudSubject::id(BlindIndex::of(BlindIndex::PHONE, (string) $user->phone_enc)), 'details' => ['of' => 'number'], 'amount' => 21]);
    $page = w25d_show($line);

    expect($page['people'])->toBe([])->and($page['isNobodyFound'])->toBeFalse()->and($page['decideUrl'])->not->toBeNull()->and($page['line']['kind'])->toBe('number')->and((string) json_encode($page))->not->toContain('Rahima');
});

it('decides once, with a note, for some days, and does nothing else', function (string $as): void {
    [$user] = PeopleFixtures::patient('Rahima Begum');
    $line = w25d_about($user);
    w25d_decide($line, $as, 'short')->assertSessionHasErrors('note');
    w25d_decide($line, 'open')->assertSessionHasErrors('as');
    w25d_decide($line, $as)->assertSessionHasNoErrors()->assertRedirect(W25D_PAGE);

    $line->refresh();
    expect($line->only(['status', 'reviewed_by', 'decided_note']))->toBe(['status' => $as, 'reviewed_by' => $this->ann->id, 'decided_note' => W25D_NOTE])
        ->and($line->quiet_until?->toIso8601String())->toBe('2027-04-15T06:00:00+00:00')
        ->and(User::query()->findOrFail($user->id)->status)->toBe('active')->and(DB::table('notifications')->where('user_id', $user->id)->count())->toBe(0);
    $audits = AccessFixtures::audits('fraud_signal.decided');
    expect($audits)->toHaveCount(1)->and($audits[0]->subject_id)->toBe($line->id);

    w25d_decide($line, 'confirmed')->assertSessionHasErrors('form');
    expect($line->refresh()->status)->toBe($as)->and(AccessFixtures::audits('fraud_signal.decided'))->toHaveCount(1);
    $page = w25d_show($line);
    expect($page['decideUrl'])->toBeNull()->and($page['decision'])->toMatchArray(['byName' => 'Ann Office', 'note' => W25D_NOTE, 'quietUntil' => '2027-04-15T12:00:00+06:00']);
})->with(['dismissed', 'confirmed']);

it('lets finance read refunds and coupons, and decide nothing; the rest is not there for them', function (): void {
    $refund = w25d_about(User::factory()->create());
    $coupon = w25d_device([User::factory()->create()]);
    $coupon->forceFill(['signal' => 'coupon_abuse'])->save();
    $flood = FraudSignal::factory()->create(['signal' => 'otp_flood', 'subject_type' => 'network', 'details' => ['of' => 'network', 'network' => '103.4.145.0/24']]);
    RightsFixtures::panel(AccessFixtures::staff(['FIN'], 'Fay Money'));

    $page = w25d_list();
    expect(array_column($page['rows']['data'], 'id'))->toEqualCanonicalizing([$refund->id, $coupon->id])->and($page['signals'])->toBe(['repeated_refunds', 'coupon_abuse'])
        ->and(w25d_show($refund)['decideUrl'])->toBeNull();
    $this->get(W25D_PAGE."/{$flood->id}")->assertNotFound();
    $this->getJson(W25D_PAGE.'?filter[signal]=otp_flood')->assertStatus(422);
    w25d_decide($refund)->assertForbidden();
    w25d_decide($flood)->assertNotFound();
    expect(FraudSignal::query()->where('status', 'open')->count())->toBe(3);
});

it('opens for operations, admins and finance only', function (string $role, bool $may): void {
    $line = w25d_about(User::factory()->create());
    RightsFixtures::panel(AccessFixtures::staff([$role], 'Some Body'));
    $this->get(W25D_PAGE)->assertStatus($may ? 200 : 403);
    $this->get(W25D_PAGE."/{$line->id}")->assertStatus($may ? 200 : 403);
    $may || w25d_decide($line)->assertForbidden();
    expect($line->refresh()->status)->toBe('open');
})->with([['OPS', true], ['ADM', true], ['FIN', true], ['CE', false], ['ML', false], ['APR', false], ['HW', false]]);

it('lets nobody decide about themselves or their own family, and shows them no name', function (string $how): void {
    // Ann has a second login as a patient, with the same number.
    [$own, $me] = PeopleFixtures::patient('Ann Private');
    DB::table('users')->where('id', $own->id)->update(['phone_hash' => DB::raw("(SELECT phone_hash FROM users WHERE id = '{$this->ann->id}')")]);
    [$brother, $him] = PeopleFixtures::patient('Her Brother');
    PeopleFixtures::adult(PeopleFixtures::group($me), $him);
    $line = match ($how) {
        'herself' => w25d_about($own),
        'her brother' => w25d_about($brother),
        'on one phone with others' => w25d_device([User::factory()->create(), $brother]),
        'her own number' => FraudSignal::factory()->create(['signal' => 'otp_flood', 'subject_type' => 'number', 'subject_id' => FraudSubject::id($this->ann->phone_hash), 'details' => ['of' => 'number']]),
    };

    $page = w25d_show($line);
    expect($page['isOwnSide'])->toBeTrue()->and($page['people'])->toBe([])->and($page['decideUrl'])->toBeNull();
    w25d_decide($line)->assertSessionHasErrors('form');
    expect($line->refresh()->status)->toBe('open')->and(AccessFixtures::problem(fn () => app(DecideFraudSignal::class)->handle($this->ann, $line->id, 'dismissed', W25D_NOTE)))->toBe('fraud_own_side');

    RightsFixtures::panel(AccessFixtures::staff(['OPS'], 'Ben Office'));
    w25d_decide($line)->assertSessionHasNoErrors();
    expect($line->refresh()->status)->toBe('dismissed');
})->with(['herself', 'her brother', 'on one phone with others', 'her own number']);

it('knows who took an invite on a device and who invited them, also when nobody is signed in there', function (): void {
    [$friend] = PeopleFixtures::patient('Rahima Begum');
    [$inviter, $person] = PeopleFixtures::patient('Karim Ali');
    $mark = hash('sha256', 'a phone nobody is signed in on', true);
    $code = InviteCode::factory()->create(['user_id' => $inviter->id]);
    InviteRedemption::factory()->create(['invite_code_id' => $code->id, 'invitee_user_id' => $friend->id, 'device_fingerprint_hash' => $mark]);
    $line = FraudSignal::factory()->create(['signal' => 'coupon_abuse', 'subject_type' => 'device', 'subject_id' => FraudSubject::id($mark), 'device_fingerprint_hash' => $mark, 'details' => ['days' => 90, 'coupons' => 0, 'invites' => 2], 'amount' => 2]);
    $page = w25d_show($line);
    expect(array_column($page['people'], 'name'))->toEqualCanonicalizing(['Rahima Begum', 'Karim Ali'])->and($page['isNobodyFound'])->toBeFalse()->and($page['decideUrl'])->not->toBeNull();

    // The one who invited is in the family of Ann.
    [$own, $me] = PeopleFixtures::patient('Ann Private');
    DB::table('users')->where('id', $own->id)->update(['phone_hash' => DB::raw("(SELECT phone_hash FROM users WHERE id = '{$this->ann->id}')")]);
    PeopleFixtures::adult(PeopleFixtures::group($me), $person);
    expect(w25d_show($line)['isOwnSide'])->toBeTrue();
    w25d_decide($line)->assertSessionHasErrors('form');
    expect($line->refresh()->status)->toBe('open');
});

it('leaves a device on which no login can be found to an admin, and says so', function (string $type): void {
    $mark = hash('sha256', 'a phone nobody knows', true);
    $line = FraudSignal::factory()->create(['subject_type' => $type, 'subject_id' => FraudSubject::id($mark), 'device_fingerprint_hash' => $mark, 'details' => []]);
    $page = w25d_show($line);
    expect($page['isNobodyFound'])->toBeTrue()->and($page['isOwnSide'])->toBeFalse()->and($page['people'])->toBe([])->and($page['decideUrl'])->toBeNull();
    w25d_decide($line)->assertSessionHasErrors('form');
    expect($line->refresh()->status)->toBe('open')->and(AccessFixtures::problem(fn () => app(DecideFraudSignal::class)->handle($this->ann, $line->id, 'dismissed', W25D_NOTE)))->toBe('fraud_admin_only');

    RightsFixtures::panel(AccessFixtures::staff(['ADM'], 'Ada Admin'));
    expect(w25d_show($line)['decideUrl'])->not->toBeNull();
    w25d_decide($line, note: 'short')->assertSessionHasErrors('note');
    w25d_decide($line)->assertSessionHasNoErrors();
    $audit = AccessFixtures::audits('fraud_signal.decided')[0];
    expect($line->refresh()->status)->toBe('dismissed')->and((string) $audit->after)->toContain('no_login_found');
})->with(['device', 'a kind nobody taught the page']);

it('asks the database the same number of questions for one login on a device as for twenty', function (): void {
    $few = w25d_device([User::factory()->create()]);
    $count = function (FraudSignal $line): int {
        app()->forgetScopedInstances();
        DB::flushQueryLog();
        DB::enableQueryLog();
        w25d_show($line);
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    $count($few);
    $one = $count($few);
    $mark = hash('sha256', 'one phone', true);
    foreach (Person::factory()->count(19)->create() as $person) {
        DeviceSession::factory()->create(['user_id' => $person->user_id, 'device_fingerprint_hash' => $mark]);
    }

    expect($count($few))->toBe($one)->and(w25d_show($few)['people'])->toHaveCount(20);
});
