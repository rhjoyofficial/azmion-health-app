<?php

declare(strict_types=1);

use App\Core\DataRights\ErasureRun;
use App\Modules\Accounts\Actions\ConsentStatus;
use App\Modules\Accounts\Models\DataRightsRequest;
use App\Modules\Accounts\Support\SwitchedOff;
use App\Modules\Foundation\Actions\IssueTicket;
use App\Modules\Foundation\Actions\TombstoneLogin;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Foundation\Support\TicketKind;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\AccessFixtures;
use Tests\Support\AccountsPagesContract;
use Tests\Support\DeletionFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\RightsFixtures;

/*
 * plan-WP-08 decisions 24 and 51 (CR-28), part F1: "Keep my account" at the sign-in gate of a switched-off account, on the
 * website and in the app. Only after the phone code AND the PIN; signing in alone changes nothing; "delete" moves no date;
 * and whoever comes back finds everything as it was.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    $this->withoutVite(); // the page file comes with part F4: here its props are what counts
    [$this->user, $this->person] = PeopleFixtures::patient('Salma Khatun');
});

const KA_PAGE = '/app/sign-in/gates/keep-account';

function kaOff(array $row = []): DataRightsRequest
{
    $request = DeletionFixtures::off(test()->person, test()->user, $row);
    test()->user->refresh();

    return $request;
}

/** The rows that must be the same after coming back as before the accept. */
function kaRows(): string
{
    return implode('|', array_map(fn (string $table): string => (string) DB::table($table)
        ->selectRaw("coalesce(string_agg(to_jsonb({$table}.*)::text, '|' ORDER BY to_jsonb({$table}.*)::text), '') AS line")->value('line'),
        ['persons', 'family_groups', 'family_members', 'caregiver_links', 'access_grants', 'user_roles', 'privacy_rules', 'account_invitations', 'files', 'deletion_logs']));
}

/** The login and the request, as text. */
function kaState(): string
{
    return (string) DB::table('users')->selectRaw("string_agg(concat_ws(' ', id, status, closed_at), '|' ORDER BY id) AS line")->value('line')
        .'#'.DB::table('data_rights_requests')->selectRaw("string_agg(concat_ws(' ', id, status, erase_after, closed_at), '|' ORDER BY id) AS line")->value('line');
}

/** Stands at the gate of $side with the code and the PIN given; the ticket for the app, null for the website. */
function kaGate(string $side): ?string
{
    if ($side === 'web') {
        FlowsFixtures::webSignIn(test()->user, 'app')->assertRedirect(KA_PAGE);

        return null;
    }

    return (string) FlowsFixtures::apiSignIn(test()->user)->assertJsonPath('gate', 'switched_off')->json('ticket');
}

/**
 * The props of the gate page, checked against its page type by name: the component joins the list of page types with part F4.
 *
 * @return array<string, mixed>
 */
function kaPage(): array
{
    $page = json_decode((string) json_encode(PeopleFixtures::visit(KA_PAGE)->assertOk()->viewData('page')), true);
    $props = array_diff_key($page['props'], array_flip(['errors', 'notices', 'brand', 'prefs', 'auth', 'sampleMode', 'sessionTimeout', 'sidebar', 'stepUp', 'pickedPerson']));
    expect($page['component'])->toBe('patient/auth/keep-account')
        ->and(AccountsPagesContract::typeMismatches('KeepAccountPageProps', $props))->toBe([]);

    return $props;
}

/** @param array<string, mixed> $more */
function kaChoose(string $side, ?string $ticket, string $choice, array $more = []): TestResponse
{
    return $side === 'web'
        ? PeopleFixtures::form('post', KA_PAGE, ['choice' => $choice, ...$more], KA_PAGE)
        : test()->postJson('/api/v1/auth/gates/keep-account', ['ticket' => $ticket, 'choice' => $choice, ...$more]);
}

/** @return array<string, mixed> the required tick as the page sends it */
function kaTick(bool $agreed = true): array
{
    $doc = app(ConsentStatus::class)->shown('bn')['signup_required'];

    return ['ticks' => ['signup_required' => $agreed], 'versions' => ['signup_required' => $doc->version], 'shownLocale' => 'bn'];
}

function kaWithdrawn(): void
{
    test()->clock->advance('1 minute');
    FlowsFixtures::consent(test()->user, test()->person->id, 'withdrawn');
    test()->clock->advance('2 minutes');
}

function kaChecked(): void
{
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
    DB::statement('SET CONSTRAINTS ALL DEFERRED');
}

it('opens the account again, signs the person in, and everything is as it was before the accept', function (string $side): void {
    [$holder, $holderPerson, $group] = RightsFixtures::family();
    PeopleFixtures::adult($group, $this->person);
    RightsFixtures::caregiver($this->person);
    PeopleFixtures::share($this->person, $holder, ['prescriptions']);
    PeopleFixtures::share($holderPerson, $this->user, ['prescriptions']);
    $before = kaRows();
    $request = kaOff();
    $ticket = kaGate($side);

    $answer = kaChoose($side, $ticket, 'keep');
    kaChecked();

    $request->refresh();
    $this->user->refresh();
    expect($request->status)->toBe('cancelled')
        ->and($request->closed_at)->not->toBeNull()
        ->and($this->user->status)->toBe('active')
        ->and($this->user->closed_at)->toBeNull()
        ->and(kaRows())->toBe($before)
        ->and(app(SwitchedOff::class)->isOff($this->person->id))->toBeFalse();
    if ($side === 'web') {
        $answer->assertRedirect('/app');
        $this->assertAuthenticatedAs($this->user);
    } else {
        $answer->assertOk()->assertJsonPath('next_step', 'signed_in')->assertJson(fn ($json) => $json->whereType('token', 'string')->etc());
    }
    $audits = AccessFixtures::audits('deletion.kept');
    expect($audits)->toHaveCount(1)
        ->and($audits[0]->subject_id)->toBe($request->id)
        ->and($audits[0]->actor_role)->toBe('PAT')
        ->and($audits[0]->reason)->toBeNull()
        ->and(AccessFixtures::texts((string) $this->user->phone_enc, 'accounts.deletion_kept'))->toHaveCount(1)
        ->and(AccessFixtures::notices($this->user, 'accounts.deletion_kept'))->toBe(1);
})->with(['web', 'app']);

it('shows the last day to come back and nothing to tick, and signing in alone changes nothing', function (): void {
    kaOff();
    $before = kaState();
    kaGate('web');

    $props = kaPage();
    kaPage();

    ksort($props);
    expect($props)->toBe([
        'actions' => ['submit' => KA_PAGE], 'consent' => null, 'datePassed' => false, 'eraseAfter' => '2027-03-16T17:59:59Z', 'problem' => null,
    ])
        ->and(kaState())->toBe($before);
    $this->assertGuest();
});

it('counts the last day itself, says when it has passed, and keeps the account also then', function (): void {
    $request = kaOff();
    $this->clock->advance('60 days'); // 16 Mar 2027, noon in Dhaka: the last day
    kaGate('web');
    expect(kaPage())->toMatchArray(['eraseAfter' => '2027-03-16T17:59:59Z', 'datePassed' => false]);

    $this->clock->advance('12 hours'); // midnight: the day after
    kaGate('web');
    expect(kaPage())->toMatchArray(['eraseAfter' => '2027-03-16T17:59:59Z', 'datePassed' => true]);
    kaChoose('web', null, 'keep')->assertRedirect('/app');
    kaChecked();

    expect($request->refresh()->status)->toBe('cancelled');
});

it('moves no date when the person chooses the deletion, and spends the ticket', function (string $side): void {
    $request = kaOff();
    $before = kaState().kaRows();
    $ticket = kaGate($side);

    $answer = kaChoose($side, $ticket, 'delete');
    kaChecked();

    $side === 'web' ? $answer->assertRedirect('/app/sign-in')->assertSessionMissing('auth_problem') : $answer->assertNoContent();
    expect(kaState().kaRows())->toBe($before)
        ->and(DB::table('auth_tickets')->where('user_id', $this->user->id)->whereNull('consumed_at')->count())->toBe(0);
    $this->assertGuest();
    $audits = AccessFixtures::audits('deletion.confirmed_by_person');
    expect($audits)->toHaveCount(1)->and($audits[0]->subject_id)->toBe($request->id);

    // The same ticket opens nothing any more.
    $again = kaChoose($side, $ticket, 'keep');
    $side === 'web' ? $again->assertRedirect('/app/sign-in') : $again->assertStatus(409)->assertJsonPath('code', 'ticket_used');
    expect(kaState().kaRows())->toBe($before);
})->with(['web', 'app']);

it('still lets the person keep the account with a new sign-in after they chose the deletion', function (string $side): void {
    $request = kaOff();
    kaChoose($side, kaGate($side), 'delete');
    $this->clock->advance('2 minutes');

    $answer = kaChoose($side, kaGate($side), 'keep');

    $side === 'web' ? $answer->assertRedirect()->assertSessionMissing('auth_problem') : $answer->assertOk()->assertJsonPath('next_step', 'signed_in');
    expect($request->refresh()->status)->toBe('cancelled')->and($this->user->refresh()->status)->toBe('active');
})->with(['web', 'app']);

/* The tick (decision 24). */

it('asks for the required tick when it was withdrawn, and keeps nothing without it', function (string $side): void {
    kaWithdrawn();
    $request = kaOff(['origin' => 'consent_withdrawal']);
    $before = kaState().kaRows();
    $rows = DB::table('consent_records')->count();
    $ticket = kaGate($side);
    if ($side === 'web') {
        $consent = kaPage()['consent'];
        expect($consent['key'])->toBe('signup_required')->and($consent['required'])->toBeTrue();
    }

    $old = kaTick();
    $old['versions']['signup_required']++;
    foreach ([[], kaTick(agreed: false), $old] as $more) {
        $answer = kaChoose($side, $ticket, 'keep', $more);
        if ($side === 'web') {
            $answer->assertRedirect(KA_PAGE);
            expect(kaPage()['problem']['code'])->toBe('keep_needs_consent');
        } else {
            $answer->assertStatus(422)->assertJsonPath('code', 'keep_needs_consent');
        }
        expect(kaState().kaRows())->toBe($before)->and(DB::table('consent_records')->count())->toBe($rows);
    }

    $answer = kaChoose($side, $ticket, 'keep', kaTick());
    kaChecked();

    $side === 'web' ? $answer->assertRedirect('/app') : $answer->assertOk()->assertJsonPath('next_step', 'signed_in');
    expect($request->refresh()->status)->toBe('cancelled')
        ->and($this->user->refresh()->status)->toBe('active')
        ->and(app(ConsentStatus::class)->stateOf($this->person->id, 'signup_required'))->toBe('given')
        ->and(AccessFixtures::audits('deletion.kept'))->toHaveCount(1)
        ->and(AccessFixtures::audits('data_request.cancelled'))->toBe([]);
})->with(['web', 'app']);

it('needs no tick to leave the account to its date', function (): void {
    kaWithdrawn();
    $request = kaOff();
    $ticket = kaGate('app');

    kaChoose('app', $ticket, 'delete')->assertNoContent();

    expect($request->refresh()->status)->toBe('switched_off');
});

/* Who gets here, and what is refused. */

it('opens to nobody who did not give the PIN', function (): void {
    kaOff();
    $before = kaState();
    // The code alone, and a sign-in that skipped the PIN on a known device while the accept came.
    $code = (string) FlowsFixtures::apiSignIn($this->user, pin: null)->json('ticket');
    $known = app(IssueTicket::class)->handle(TicketKind::SecondStep, Surface::PatientApp, (string) $this->user->phone_hash, 'patient', $this->user->id,
        state: ['stage' => 'gates', 'second_step' => false, 'known_device' => true])->ticket;

    foreach ([$code, $known, str_repeat('a', 43), ''] as $ticket) {
        foreach (['keep', 'delete'] as $choice) {
            kaChoose('app', $ticket, $choice)->assertStatus(422);
        }
    }
    kaChoose('web', null, 'keep')->assertRedirect('/app/sign-in');
    PeopleFixtures::visit(KA_PAGE)->assertRedirect('/app/sign-in');

    expect(kaState())->toBe($before)
        ->and(AccessFixtures::audits('deletion.kept'))->toBe([])
        ->and(AccessFixtures::audits('deletion.confirmed_by_person'))->toBe([])
        ->and(DB::table('auth_tickets')->where('user_id', $this->user->id)->whereNull('consumed_at')->count())->toBe(2);
});

it('refuses a ticket won with a number the account no longer holds', function (): void {
    kaOff();
    $ticket = kaGate('app');
    $other = PeopleFixtures::patient('Other')[0];
    DB::table('users')->where('id', $this->user->id)->update(['phone_hash' => DB::raw("decode('".bin2hex(random_bytes(32))."', 'hex')")]);
    $before = kaState();

    kaChoose('app', $ticket, 'keep')->assertStatus(422)->assertJsonPath('code', 'ticket_invalid');

    expect(kaState())->toBe($before)->and($other->refresh()->status)->toBe('active');
});

it('does not open an account that was locked in the meantime, nor one that is gone', function (): void {
    $request = kaOff();
    $ticket = kaGate('app');
    DB::table('users')->where('id', $this->user->id)->update(['status' => 'locked']);

    kaChoose('app', $ticket, 'keep')->assertStatus(423)->assertJsonPath('code', 'account_locked');
    kaChoose('app', $ticket, 'delete')->assertStatus(423);
    expect($request->refresh()->status)->toBe('switched_off')
        ->and($this->user->refresh()->status)->toBe('locked')
        ->and($this->user->closed_at)->not->toBeNull();

    DB::table('users')->where('id', $this->user->id)->update(['status' => 'closed']);
    kaGate('web');
    DB::table('users')->where('id', $this->user->id)->update(['status' => 'locked']);
    kaChoose('web', null, 'keep')->assertRedirect('/app/sign-in')->assertSessionHas('auth_problem', fn (array $problem): bool => $problem['code'] === 'account_locked');
});

// Changed after review RW8F1 (L4): the row was written by hand and left the ticket, which the real erasure deletes.
it('opens nothing for somebody whose record was erased in between: the step has ended', function (string $choice): void {
    $request = kaOff();
    $this->clock->advance('75 days');
    $ticket = kaGate('app');
    $now = CarbonImmutable::now();
    $request->forceFill(['last_notice_at' => $now->subDays(10), 'last_notice_to' => [$this->user->id]])->save();
    $request->forceFill(['status' => 'done', 'closed_at' => $now])->save();
    app(TombstoneLogin::class)->handle($this->user, new ErasureRun('data_rights', 'data_rights.deletion_request', $request->id, (string) Str::uuid7(), $this->person->id));

    kaChoose('app', $ticket, $choice)->assertStatus(422)->assertJsonPath('code', 'ticket_invalid');

    expect($request->refresh()->status)->toBe('done')->and($this->user->refresh()->status)->toBe('erased');
})->with(['keep', 'delete']);

it('works once: the second press of the same page changes nothing', function (): void {
    kaOff();
    $ticket = kaGate('app');
    kaChoose('app', $ticket, 'keep')->assertOk();
    $before = kaState();

    kaChoose('app', $ticket, 'keep')->assertStatus(409)->assertJsonPath('code', 'ticket_used');

    expect(kaState())->toBe($before)->and(AccessFixtures::audits('deletion.kept'))->toHaveCount(1);
});

it('takes one of two choices, and the language of the text it showed', function (array $data, string $field): void {
    kaOff();
    $before = kaState();
    $ticket = kaGate('app');

    test()->postJson('/api/v1/auth/gates/keep-account', ['ticket' => $ticket, ...$data])->assertStatus(422)->assertJsonPath("errors.{$field}.0", fn (?string $words): bool => $words !== null);

    expect(kaState())->toBe($before);
})->with([
    'none' => [[], 'choice'],
    'another word' => [['choice' => 'erase'], 'choice'],
    'a list' => [['choice' => ['keep']], 'choice'],
    'a strange text' => [['choice' => 'keep', 'ticks' => ['marketing' => true]], 'ticks'],
    'a strange language' => [['choice' => 'keep', 'shownLocale' => 'fr'], 'shownLocale'],
]);

it('keeps the account in the days after a new PIN: coming back protects, so the wait of a new PIN does not stop it', function (): void {
    $request = kaOff();
    $phone = (string) $this->user->phone_enc;
    $this->postJson('/api/v1/auth/otp/request', ['phone' => $phone, 'purpose' => 'pin_reset'])->assertStatus(202);
    $reset = $this->postJson('/api/v1/auth/otp/verify', ['phone' => $phone, 'code' => (string) FlowsFixtures::code($phone), 'purpose' => 'pin_reset'])->assertOk()->json('ticket');
    $this->postJson('/api/v1/auth/pin/reset', ['ticket' => $reset, 'pin' => '739164', 'pin_confirmation' => '739164'])->assertSuccessful();
    expect($request->refresh()->status)->toBe('switched_off');
    $this->clock->advance('2 minutes');

    $ticket = (string) FlowsFixtures::apiSignIn($this->user->refresh(), pin: '739164')->assertJsonPath('gate', 'switched_off')->json('ticket');
    kaChoose('app', $ticket, 'keep')->assertOk();

    expect($request->refresh()->status)->toBe('cancelled');
});
