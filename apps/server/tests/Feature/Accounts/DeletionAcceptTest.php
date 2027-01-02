<?php

declare(strict_types=1);

use App\Core\DataRights\ErasureBlocker;
use App\Core\DataRights\PersonDataRegistry;
use App\Core\Notify\Sms\NoSmsGateway;
use App\Core\Notify\Sms\SmsGateway;
use App\Models\User;
use App\Modules\Accounts\Actions\DataRights\AcceptDeletion;
use App\Modules\Accounts\Actions\DataRights\UndoDeletionAccept;
use App\Modules\Accounts\Actions\FreezeFromLink;
use App\Modules\Accounts\Models\AccountInvitation;
use App\Modules\Accounts\Models\DataRightsRequest;
use App\Modules\Accounts\Models\LegalHold;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Models\PhoneChangeRequest;
use App\Modules\Accounts\Support\ExportJobs;
use App\Modules\Accounts\Support\SwitchedOff;
use App\Modules\Booking\Models\Booking;
use App\Modules\Foundation\Actions\IssueTicket;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Foundation\Support\TicketKind;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\AccessFixtures;
use Tests\Support\AdminPagesContract;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\DeletionFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\RightsFixtures;

/*
 * plan-WP-08 decisions 33 and 51 (CR-28), part F1: the accept of a deletion on AD-23 and its undo. The accept switches the
 * person off until a date and ends every session; it takes nothing apart, so the undo and the way back find everything as it
 * was. A refusal writes nothing at all and is a sentence on the page, never the word behind it.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    $this->admin = AccessFixtures::staff(['ADM'], 'Admin One');
    DeletionFixtures::everythingIsBuilt();
});

/** The last day to come back of an accept on 15 Jan 2027: 60 days on, the last second of that Dhaka day. */
const DAC_UNTIL = '2027-03-16T17:59:59Z';

function dacPath(DataRightsRequest $request): string
{
    return "/admin/data-requests/{$request->id}";
}

/** What an admin types: the last 3 digits of the phone on the page, or the last 4 characters of the request id. */
function dacTyped(DataRightsRequest $request): string
{
    return $request->refresh()->getAttribute('origin') === 'operations'
        ? substr($request->id, -4)
        : substr((string) User::query()->findOrFail($request->requested_by)->phone_enc, -3);
}

/** @return TestResponse the accept as the page of AD-23 sends it */
function dacAccept(DataRightsRequest $request, ?string $typed = null, ?User $admin = null): TestResponse
{
    RightsFixtures::panel($admin ?? test()->admin, stepUp: true);

    return PeopleFixtures::form('post', dacPath($request).'/accept-deletion', ['typed' => $typed ?? dacTyped($request)], dacPath($request));
}

function dacUndo(DataRightsRequest $request, string $reason = 'Accepted for the wrong person', ?User $admin = null): TestResponse
{
    RightsFixtures::panel($admin ?? test()->admin, stepUp: true);

    return PeopleFixtures::form('post', dacPath($request).'/undo-accept', ['reason' => $reason], dacPath($request));
}

/** The rows of these tables as text, so nothing is compared by a value that cannot be read. @return array<string, string> */
function dacRows(string ...$tables): array
{
    $rows = [];
    foreach ($tables as $table) {
        $rows[$table] = (string) DB::table($table)->selectRaw("coalesce(string_agg(to_jsonb({$table}.*)::text, '|' ORDER BY to_jsonb({$table}.*)::text), '') AS line")->value('line');
    }

    return $rows;
}

/** Everything an accept must leave as it was. @return array<string, string> */
function dacKept(): array
{
    return dacRows('persons', 'family_groups', 'family_members', 'caregiver_links', 'access_grants', 'user_roles', 'privacy_rules', 'account_invitations', 'files', 'consent_records', 'deletion_logs');
}

/** Everything a refusal must leave as it was. @return array<string, string> */
function dacAll(): array
{
    return [...dacKept(), ...dacRows('data_rights_requests', 'users', 'device_sessions', 'personal_access_tokens', 'auth_tickets', 'notifications', 'message_logs')];
}

function dacBlocker(string ...$words): void
{
    foreach ($words as $index => $word) {
        app()->bind("dac.blocker.{$index}", fn (): ErasureBlocker => new class($word) implements ErasureBlocker
        {
            public function __construct(private readonly string $word) {}

            public function blocks(string $personId): string
            {
                return $this->word;
            }
        });
        app()->tag(["dac.blocker.{$index}"], PersonDataRegistry::BLOCKERS);
    }
}

/** The dependant was removed from the family 40 days ago, past the restore window. */
function dacRemoved(Person $child, int $daysAgo = 40): void
{
    $at = CarbonImmutable::now()->subDays($daysAgo);
    // Whoever manages the child now was there before it was taken out.
    DB::table('family_members')->update(['joined_at' => $at->subDays(10)]);
    DB::table('family_members')->where('person_id', $child->id)->update(['left_at' => $at]);
    DB::table('persons')->where('id', $child->id)->update(['deleted_at' => $at]);
}

function dacChecked(): void
{
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
    DB::statement('SET CONSTRAINTS ALL DEFERRED');
}

/* The accept. */

it('switches an account off until the named day: every way in ends, and nothing of the record is touched', function (string $from): void {
    [$holder, $holderPerson, $group] = RightsFixtures::family();
    [$user, $person] = PeopleFixtures::patient('Salma Khatun');
    PeopleFixtures::adult($group, $person);
    RightsFixtures::caregiver($person);
    PeopleFixtures::share($person, $holder, ['prescriptions']);
    PeopleFixtures::share($holderPerson, $user, ['prescriptions']);
    AccountInvitation::factory()->caregiver()->create(['person_id' => $person->id, 'invited_by' => $user->id]);
    $app = PeopleFixtures::app($user);
    FlowsFixtures::trustedDevice($user);
    FlowsFixtures::apiSignIn($user, pin: null)->assertJsonPath('next_step', 'second_step');
    $request = DeletionFixtures::asked($person, $user, ['status' => $from]);
    PeopleFixtures::api('get', '/api/v1/me/data-requests', [], $app)->assertOk();
    $before = dacKept();

    dacAccept($request)->assertRedirect(dacPath($request))->assertSessionHasNoErrors();
    dacChecked();

    $request->refresh();
    $user->refresh();
    $now = CarbonImmutable::now();
    expect($request->status)->toBe('switched_off')
        ->and($request->accepted_by)->toBe($this->admin->id)
        ->and($request->switched_off_at?->equalTo($now))->toBeTrue()
        ->and($request->erase_after?->utc()->format('Y-m-d\TH:i:s\Z'))->toBe(DAC_UNTIL)
        ->and($request->closed_at)->toBeNull()
        ->and($request->last_notice_at)->toBeNull()
        ->and($user->status)->toBe('closed')
        ->and(CarbonImmutable::parse($user->closed_at)->equalTo($now))->toBeTrue()
        ->and(dacKept())->toBe($before)
        ->and(DB::table('device_sessions')->where('user_id', $user->id)->whereNull('revoked_at')->count())->toBe(0)
        ->and(DB::table('device_sessions')->where('user_id', $user->id)->whereNotNull('trust_token_hash')->count())->toBe(0)
        ->and(DB::table('personal_access_tokens')->where('tokenable_id', $user->id)->count())->toBe(0)
        ->and(DB::table('auth_tickets')->where('user_id', $user->id)->whereNull('consumed_at')->count())->toBe(0)
        ->and(app(SwitchedOff::class)->isOff($person->id))->toBeTrue();
    PeopleFixtures::api('get', '/api/v1/me/data-requests', [], $app)->assertUnauthorized();

    $audits = AccessFixtures::audits('deletion.accepted');
    expect($audits)->toHaveCount(1)
        ->and($audits[0]->subject_id)->toBe($request->id)
        ->and($audits[0]->actor_user_id)->toBe($this->admin->id)
        ->and($audits[0]->reason)->toBeNull();
    // Signed out, so a text and no notice; the text names the day that is stored.
    $texts = AccessFixtures::texts((string) $user->phone_enc, 'accounts.deletion_accepted');
    expect($texts)->toHaveCount(1)
        ->and($texts[0])->toContain('16/03/2027')
        ->and(AccessFixtures::notices($user, 'accounts.deletion_accepted'))->toBe(0);
})->with(['received', 'in_progress']);

it('leaves the link of the owner that locks a stolen account in force', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    DB::table('auth_tickets')->where('user_id', $user->id)->delete();
    $freeze = (string) app(IssueTicket::class)->handle(TicketKind::Freeze, Surface::PatientWeb,
        (string) $user->phone_hash, 'patient', $user->id)->ticket;
    $request = DeletionFixtures::asked($person, $user);

    dacAccept($request)->assertSessionHasNoErrors();

    app(FreezeFromLink::class)->handle($freeze);
    dacChecked();
    expect($user->refresh()->status)->toBe('locked')->and($user->closed_at)->not->toBeNull();
});

it('switches a dependant off: no login changes, and every manager hears the day', function (): void {
    [$holder, , $group, $child] = RightsFixtures::family();
    [$aunt, $own] = PeopleFixtures::patient('Salma Khatun');
    PeopleFixtures::adult($group, $own);
    $request = DeletionFixtures::asked($child, $holder);
    $before = [...dacKept(), ...dacRows('users', 'personal_access_tokens')];

    dacAccept($request)->assertSessionHasNoErrors();
    dacChecked();

    expect($request->refresh()->status)->toBe('switched_off')
        ->and([...dacKept(), ...dacRows('users', 'personal_access_tokens')])->toBe($before)
        ->and(app(SwitchedOff::class)->isOff($child->id))->toBeTrue();
    foreach ([$holder, $aunt] as $manager) {
        $texts = AccessFixtures::texts((string) $manager->phone_enc, 'accounts.dependant_deletion_accepted');
        expect($texts)->toHaveCount(1)
            ->and($texts[0])->toContain('16/03/2027')
            ->and($texts[0])->not->toContain('Tuni')
            ->and(AccessFixtures::notices($manager, 'accounts.dependant_deletion_accepted'))->toBe(1);
    }
});

it('accepts what operations opened for a removed child on the last characters of the request, by another admin', function (): void {
    [$holder, , , $child] = RightsFixtures::family();
    dacRemoved($child);
    $ops = AccessFixtures::staff(['OPS'], 'Ops One');
    $request = DeletionFixtures::asked($child, $ops, ['origin' => 'operations']);

    // The phone of the staff account that opened it is not the word to type.
    dacAccept($request, substr((string) $ops->phone_enc, -3))->assertSessionHasErrors('typed');
    dacAccept($request, ' '.strtoupper(substr($request->id, -4)).' ')->assertSessionHasNoErrors();
    dacChecked();

    expect($request->refresh()->status)->toBe('switched_off')
        ->and(AccessFixtures::texts((string) $holder->phone_enc, 'accounts.removed_deletion_accepted'))->toHaveCount(1);
});

it('asks for the last three digits, and writes nothing without them', function (?string $typed): void {
    [$user, $person] = PeopleFixtures::patient();
    $request = DeletionFixtures::asked($person, $user);
    $right = dacTyped($request);
    RightsFixtures::panel($this->admin, stepUp: true);
    $before = dacAll();

    $answer = PeopleFixtures::form('post', dacPath($request).'/accept-deletion', ['typed' => match ($typed) {
        'wrong' => $right === '000' ? '111' : '000',
        'the id' => substr($request->id, -4),
        'more digits' => substr((string) $user->phone_enc, -4),
        default => $typed,
    }], dacPath($request));

    $answer->assertRedirect(dacPath($request));
    $errors = PeopleFixtures::errors($answer);
    expect(array_keys($errors))->toBe(['typed'])
        ->and($errors['typed'])->not->toContain('accounts_deletion.')
        ->and(dacAll())->toBe($before)
        ->and(AccessFixtures::audits('deletion.accepted'))->toBe([]);
})->with(['wrong', 'the id', 'more digits', 'empty' => [''], 'nothing' => [null]]);

/* The refusals. */

/** Makes the case, and gives its request. */
function dacCase(string $case): DataRightsRequest
{
    [$user, $person, $group, $child] = in_array($case, ['last_adult', 'last adult, who may not manage', 'no_manager', 'requester_not_entitled', 'requester_switched_off', 'dependant_restorable', 'same_person'], true)
        ? RightsFixtures::family() : [...PeopleFixtures::patient(), null, null];
    switch ($case) {
        case 'last_adult':
            return DeletionFixtures::asked($person, $user);
        case 'last adult, who may not manage':
            // The holder is switched off already. The database counts this adult too, and must not be the one to say no.
            [$aunt, $own] = PeopleFixtures::patient('Salma Khatun');
            PeopleFixtures::adult($group, $own, manages: false);
            DeletionFixtures::off($person, $user);

            return DeletionFixtures::asked($own, $aunt);
        case 'no_manager':
            $request = DeletionFixtures::asked($child, $user);
            PhoneChangeRequest::factory()->support()->create(['user_id' => $user->id]);

            return $request;
        case 'requester_not_entitled':
            return DeletionFixtures::asked($child, PeopleFixtures::patient('A Stranger')[0]);
        case 'requester_switched_off':
            [$aunt, $own] = PeopleFixtures::patient('Salma Khatun');
            PeopleFixtures::adult($group, $own);
            DeletionFixtures::off($own, $aunt);

            return DeletionFixtures::asked($child, $aunt);
        case 'own_deletion_request':
            test()->admin->forceFill(['phone_enc' => $user->phone_enc, 'phone_hash' => $user->phone_hash])->save();
            break;
        case 'dependant_restorable':
            dacRemoved($child, 5);

            return DeletionFixtures::asked($child, AccessFixtures::staff(['OPS'], 'Ops One'), ['origin' => 'operations']);
        case 'same_person':
            dacRemoved($child);

            return DeletionFixtures::asked($child, test()->admin, ['origin' => 'operations']);
        case 'legal_hold':
            LegalHold::factory()->create(['person_id' => $person->id]);
            break;
        case 'export_open':
            app(ExportJobs::class)->queue($person->id, $user->id);
            break;
        case 'account_locked':
            DB::table('users')->where('id', $user->id)->update(['status' => 'locked']);
            break;
        case 'number_move_open':
            PhoneChangeRequest::factory()->support()->create(['user_id' => $user->id]);
            break;
        case 'family_without_holder':
            // The one other adult holds a family of their own already, and nobody holds two.
            [, $karim] = PeopleFixtures::patient('Karim Ali');
            PeopleFixtures::group($karim);
            PeopleFixtures::adult(PeopleFixtures::group($person), $karim);
            break;
        case 'open_critical_alert':
            dacBlocker('open_critical_alert');
            break;
        case 'two words nobody knows':
            dacBlocker('open_wallet_balance', 'open_something', 'open_critical_alert');
            break;
        case 'the map of today':
            DeletionFixtures::everythingIsBuilt('persons.id');
            break;
        case 'sms_unavailable':
            app()->instance(SmsGateway::class, new NoSmsGateway);
            break;
        case 'waiting':
            return DeletionFixtures::asked($person, $user, ['status' => 'waiting_patient']);
        case 'cancelled':
            return DeletionFixtures::asked($person, $user, ['status' => 'cancelled']);
        case 'accepted already':
            return DeletionFixtures::off($person, $user);
        case 'a correction':
            return DeletionFixtures::asked($person, $user, ['type' => 'correction']);
        default:
            throw new LogicException("no such case: {$case}");
    }

    return DeletionFixtures::asked($person, $user);
}

const DAC_OTHER = 'Another part of the system still needs this data.';

const DAC_CRITICAL = 'An open matter with a doctor must be finished first.';

const DAC_BLOCKED = 'This account cannot be deleted yet. Some of its data still has to be kept.';

it('refuses with a sentence under the button and writes nothing', function (string $case, string $sentence, string $code): void {
    $request = dacCase($case);
    $typed = dacTyped($request);
    RightsFixtures::panel($this->admin, stepUp: true);
    $before = dacAll();

    $answer = PeopleFixtures::form('post', dacPath($request).'/accept-deletion', ['typed' => $typed], dacPath($request));

    $answer->assertRedirect(dacPath($request));
    expect(PeopleFixtures::errors($answer))->toBe(['acceptDeletion' => $sentence])
        ->and(dacAll())->toBe($before)
        ->and(AccessFixtures::audits('deletion.accepted'))->toBe([]);

    // The same as JSON: the code, never the word of the part that said no.
    $json = test()->postJson(dacPath($request).'/accept-deletion', ['typed' => $typed])->assertStatus(409)->assertJsonPath('code', $code);
    foreach (['open_critical_alert', 'open_wallet_balance', 'open_something', 'unhandled_'] as $word) {
        expect((string) $json->getContent())->not->toContain($word);
    }
    expect(dacAll())->toBe($before);
})->with([
    ['legal_hold', 'A legal hold is on this person. Nothing can be deleted until it is released.', 'legal_hold'],
    ['last_adult', 'This person is the only adult who can look after the dependants of a family. Another adult must be added first, or the dependants removed.', 'last_adult_with_dependants'],
    ['last adult, who may not manage', 'This person is the only adult who can look after the dependants of a family. Another adult must be added first, or the dependants removed.', 'last_adult_with_dependants'],
    ['family_without_holder', 'This person holds a family, and no other adult in it can take it over now. The person must first make another adult the holder, or the other adults must leave the family.', 'family_without_holder'],
    ['open_critical_alert', DAC_BLOCKED.' '.DAC_CRITICAL, 'erasure_blocked'],
    ['two words nobody knows', DAC_BLOCKED.' '.DAC_OTHER.' '.DAC_CRITICAL, 'erasure_blocked'],
    ['the map of today', DAC_BLOCKED.' '.DAC_OTHER, 'erasure_blocked'],
    ['dependant_restorable', 'The family can still restore this person until 09/02/2027. Accept it after that day.', 'dependant_restorable'],
    ['export_open', 'A copy of the data is still being made or can still be downloaded. Accept it after that.', 'export_open'],
    ['account_locked', 'This account is locked. Unlock it first, or refuse the request.', 'account_locked'],
    ['number_move_open', 'A number change is still open for this person. Finish or refuse it first.', 'number_move_open'],
    ['no_manager', 'No parent or manager can sign in now to keep this record. Accept it when one can.', 'no_manager'],
    ['requester_not_entitled', 'The person who asked no longer manages this record. Refuse the request.', 'requester_not_entitled'],
    ['requester_switched_off', 'The person who asked is switched off now. Wait, or undo that deletion first.', 'requester_switched_off'],
    ['own_deletion_request', 'This is your own account, or you asked for it yourself. Another admin must accept it.', 'own_deletion_request'],
    ['sms_unavailable', 'Text messages cannot be sent now, so the person would not learn the date. Accept it when they can.', 'sms_unavailable'],
    ['same_person', 'You opened this request. Another admin must accept it.', 'same_person'],
    ['waiting', 'This step is not open for this request now. Open the page again to see its status.', 'request_step_not_open'],
    ['cancelled', 'This request was cancelled. Nothing was done.', 'request_cancelled'],
    ['accepted already', 'This account is switched off. Nothing was changed.', 'request_switched_off'],
    ['a correction', 'This step is not open for this request now. Open the page again to see its status.', 'request_step_not_open'],
]);

it('shows the refusal on the page as sentences and never the word', function (): void {
    $request = dacCase('open_critical_alert');
    dacAccept($request)->assertRedirect(dacPath($request));

    $page = PeopleFixtures::visit(dacPath($request))->assertOk()->viewData('page');

    $text = (string) json_encode($page, JSON_UNESCAPED_SLASHES);
    expect($text)->toContain(DAC_CRITICAL)->not->toContain('open_critical_alert')
        ->and($page['props']['request']['status'])->toBe('in_progress');
});

it('names the last adult without the manage right on the page as a sentence, the same after a refused accept and on a stopped row', function (): void {
    $sentence = 'This person is the only adult who can look after the dependants of a family. Another adult must be added first, or the dependants removed.';
    $request = dacCase('last adult, who may not manage');
    [$user, $person] = PeopleFixtures::patient();
    $stopped = DeletionFixtures::off($person, $user, ['stopped_at' => CarbonImmutable::now(), 'stopped_by' => 'last_adult']);

    dacAccept($request)->assertRedirect(dacPath($request));
    $page = PeopleFixtures::visit(dacPath($request))->assertOk()->viewData('page');
    expect((string) json_encode($page, JSON_UNESCAPED_SLASHES))->toContain($sentence)->not->toContain('last_adult')
        ->and($page['props']['request']['status'])->toBe('in_progress');

    $page = PeopleFixtures::visit(dacPath($stopped))->assertOk()->viewData('page');
    expect($page['props']['request']['switchedOff']['stopped']['reason'])->toBe($sentence);
});

it('cancels a deletion that a withdrawal opened when the terms were accepted again, and switches nobody off', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    $this->clock->advance('1 minute');
    FlowsFixtures::consent($user, $person->id, 'withdrawn');
    $request = DeletionFixtures::asked($person, $user, ['origin' => 'consent_withdrawal']);
    $this->clock->advance('1 minute');
    FlowsFixtures::consent($user, $person->id);
    $before = [...dacKept(), ...dacRows('users')];

    $answer = dacAccept($request);
    dacChecked();

    expect(PeopleFixtures::errors($answer))->toBe(['acceptDeletion' => 'This request was cancelled. Nothing was done.'])
        ->and($request->refresh()->status)->toBe('cancelled')
        ->and($request->closed_at)->not->toBeNull()
        ->and($user->refresh()->status)->toBe('active')
        ->and([...dacKept(), ...dacRows('users')])->toBe($before)
        ->and(AccessFixtures::audits('data_request.cancelled'))->toHaveCount(1)
        ->and(AccessFixtures::audits('deletion.accepted'))->toBe([])
        ->and(AccessFixtures::notices($user, 'accounts.data_request_updated'))->toBe(1);
});

/* Who. */

it('lets nobody but an admin with a fresh step-up accept or undo', function (string $step, string $who): void {
    [$user, $person] = PeopleFixtures::patient();
    $caller = match ($who) {
        'operations' => AccessFixtures::staff(['OPS'], 'Ops One'),
        'a doctor who has it assigned' => AccessFixtures::staff(['DOC'], null, kind: 'doctor'),
        'a medical lead who has it assigned' => AccessFixtures::staff(['ML'], 'Lead One'),
        'an admin without a step-up' => $this->admin,
        'a patient' => PeopleFixtures::patient('A Stranger')[0],
        'a guest' => null,
    };
    $row = str_ends_with($who, 'assigned') ? ['assigned_to' => $caller->id] : [];
    $request = $step === 'accept-deletion' ? DeletionFixtures::asked($person, $user, $row) : DeletionFixtures::off($person, $user, $row);
    $data = ['typed' => dacTyped($request), 'reason' => 'Accepted for the wrong person'];
    match ($who) {
        'a patient' => PeopleFixtures::web($caller, stepUp: true),
        'a guest' => app('auth')->forgetGuards(),
        default => RightsFixtures::panel($caller, stepUp: $who !== 'an admin without a step-up'),
    };
    $before = dacRows('data_rights_requests', 'users');

    $answer = test()->postJson(dacPath($request)."/{$step}", $data);

    expect($answer->status())->toBe($who === 'a guest' ? 401 : 403)
        ->and($answer->json('code'))->toBe(match ($who) {
            'an admin without a step-up' => 'step_up_required',
            'a patient' => 'wrong_surface',
            default => $answer->json('code'),
        })
        ->and(dacRows('data_rights_requests', 'users'))->toBe($before);
})->with(['accept-deletion', 'undo-accept'])->with([
    'operations', 'a doctor who has it assigned', 'a medical lead who has it assigned', 'an admin without a step-up', 'a patient', 'a guest',
]);

it('asks the role and the step-up again inside the Action, whoever calls it', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    $request = DeletionFixtures::asked($person, $user);
    $ops = AccessFixtures::staff(['OPS'], 'Ops One');
    $calls = fn (User $who): array => [
        fn () => app(AcceptDeletion::class)->handle($who, $request->id, dacTyped($request)),
        fn () => app(UndoDeletionAccept::class)->handle($who, $request->id, 'Accepted for the wrong person'),
    ];

    foreach ($calls($this->admin) as $call) {
        expect(AccessFixtures::problem($call))->toBe('step_up_required');
    }
    DeletionFixtures::steppedUp();
    foreach ($calls($ops) as $call) {
        expect($call)->toThrow(AuthorizationException::class);
    }
    expect($request->refresh()->status)->toBe('in_progress');
});

it('answers 404 for a request that is not there', function (string $step): void {
    RightsFixtures::panel($this->admin, stepUp: true);

    test()->postJson("/admin/data-requests/01900000-0000-7000-8000-000000000001/{$step}", ['typed' => '678', 'reason' => 'Accepted for the wrong person'])->assertNotFound();
})->with(['accept-deletion', 'undo-accept']);

/* The undo. */

it('takes a wrong accept back: the login is open, the request stands, and everything is as it was', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    RightsFixtures::caregiver($person);
    $request = DeletionFixtures::asked($person, $user);
    $second = AccessFixtures::staff(['ADM'], 'Admin Two');
    $before = dacKept();
    dacAccept($request)->assertSessionHasNoErrors();
    $request->refresh()->forceFill(['last_notice_at' => CarbonImmutable::now(), 'last_notice_to' => [$user->id], 'stopped_at' => CarbonImmutable::now(), 'stopped_by' => 'legal_hold'])->save();

    dacUndo($request, admin: $second)->assertRedirect(dacPath($request))->assertSessionHasNoErrors();
    dacChecked();

    $request->refresh();
    expect($request->status)->toBe('in_progress')
        ->and([$request->accepted_by, $request->switched_off_at, $request->erase_after, $request->last_notice_at, $request->last_notice_to, $request->stopped_at, $request->stopped_by])
        ->toBe(array_fill(0, 7, null))
        ->and($user->refresh()->status)->toBe('active')
        ->and($user->closed_at)->toBeNull()
        ->and(dacKept())->toBe($before);
    $audits = AccessFixtures::audits('deletion.accept_undone');
    expect($audits)->toHaveCount(1)
        ->and($audits[0]->subject_id)->toBe($request->id)
        ->and($audits[0]->actor_user_id)->toBe($second->id)
        ->and($audits[0]->reason)->toBe('Accepted for the wrong person')
        ->and(AccessFixtures::texts((string) $user->phone_enc, 'accounts.deletion_accept_undone'))->toHaveCount(1);
    FlowsFixtures::apiSignIn($user)->assertJsonPath('next_step', 'signed_in');

    // Accepted again another day: a full wait from that day. (The sign-in of the app left its guard as the default one.)
    app('auth')->shouldUse('web');
    $this->clock->advance('3 days');
    dacAccept($request)->assertRedirect(dacPath($request))->assertSessionHasNoErrors();
    dacChecked();
    expect($request->refresh()->erase_after?->utc()->format('Y-m-d\TH:i:s\Z'))->toBe('2027-03-19T17:59:59Z');
});

it('leaves a login locked when the accept is taken back, and the unlock then opens it', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    $request = DeletionFixtures::off($person, $user);
    DB::table('users')->where('id', $user->id)->update(['status' => 'locked']);

    dacUndo($request)->assertSessionHasNoErrors();
    dacChecked();
    expect($request->refresh()->status)->toBe('in_progress')
        ->and($user->refresh()->status)->toBe('locked')
        ->and($user->closed_at)->toBeNull();

    test()->postJson("/admin/accounts/{$user->id}/unlock", ['reason' => 'The owner called us']);
    expect($user->refresh()->status)->toBe('active');
});

it('takes the accept for a dependant back, and tells every manager', function (): void {
    [$holder, , , $child] = RightsFixtures::family();
    $request = DeletionFixtures::off($child, $holder);

    dacUndo($request)->assertSessionHasNoErrors();
    dacChecked();

    expect($request->refresh()->status)->toBe('in_progress')
        ->and(app(SwitchedOff::class)->isOff($child->id))->toBeFalse()
        ->and(AccessFixtures::notices($holder, 'accounts.deletion_accept_undone'))->toBe(1);
});

it('lets an admin undo the accept of their own account: an undo erases nothing', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    $this->admin->forceFill(['phone_enc' => $user->phone_enc, 'phone_hash' => $user->phone_hash])->save();
    $request = DeletionFixtures::off($person, $user);

    dacUndo($request)->assertSessionHasNoErrors();
    dacChecked();

    expect($request->refresh()->status)->toBe('in_progress')->and($user->refresh()->status)->toBe('active');
});

it('undoes nothing but an accept', function (string $status, string $code): void {
    [$user, $person] = PeopleFixtures::patient();
    $request = DeletionFixtures::asked($person, $user, ['status' => $status]);
    $before = dacRows('data_rights_requests', 'users');

    expect(array_keys(PeopleFixtures::errors(dacUndo($request))))->toBe(['undoAccept']);
    test()->postJson(dacPath($request).'/undo-accept', ['reason' => 'Accepted for the wrong person'])->assertStatus(409)->assertJsonPath('code', $code);

    expect(dacRows('data_rights_requests', 'users'))->toBe($before)
        ->and(AccessFixtures::audits('deletion.accept_undone'))->toBe([]);
})->with([['in_progress', 'request_step_not_open'], ['cancelled', 'request_cancelled'], ['refused', 'data_request_closed']]);

it('needs a reason of 10 to 300 characters for the undo', function (string $reason): void {
    [$user, $person] = PeopleFixtures::patient();
    $request = DeletionFixtures::off($person, $user);

    dacUndo($request, $reason)->assertSessionHasErrors('reason');

    expect($request->refresh()->status)->toBe('switched_off');
})->with(['too short' => ['  short    '], 'too long' => [str_repeat('a', 301)]]);

/* The page. */

it('offers the accept to an admin while it is open, and the undo with the dates while it is accepted', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    $request = DeletionFixtures::asked($person, $user);
    $props = function (User $who) use ($request): array {
        RightsFixtures::panel($who);
        [$component, $props] = PeopleFixtures::page(dacPath($request));
        expect(AdminPagesContract::mismatches($component, $props))->toBe([]);

        return $props;
    };
    $open = $props($this->admin);
    expect($open['actions']['acceptDeletion'])->toEndWith(dacPath($request).'/accept-deletion')
        ->and($open['actions']['undoAccept'])->toBeNull()
        ->and($open['request']['switchedOff'])->toBeNull()
        ->and($props(AccessFixtures::staff(['OPS'], 'Ops One'))['actions']['acceptDeletion'])->toBeNull();

    dacAccept($request)->assertSessionHasNoErrors();
    $off = $props($this->admin);
    expect($off['actions']['acceptDeletion'])->toBeNull()
        ->and($off['actions']['undoAccept'])->toEndWith(dacPath($request).'/undo-accept')
        ->and($off['actions']['update'])->toBeNull()
        ->and($off['actions']['assignToMe'])->toBeNull()
        ->and($off['nextStatuses'])->toBe([])
        ->and($off['request']['status'])->toBe('switched_off')
        ->and($off['request']['overdue'])->toBeFalse()
        ->and($off['request']['switchedOff'])->toBe([
            'acceptedAt' => '2027-01-15T06:00:00Z', 'eraseAfter' => DAC_UNTIL, 'lastNoticeAt' => null, 'stopped' => null,
        ])
        ->and($props(AccessFixtures::staff(['OPS'], 'Ops Two'))['actions']['undoAccept'])->toBeNull();
});

it('says why the end is held up as a sentence', function (string $word, string $sentence): void {
    [$user, $person] = PeopleFixtures::patient();
    $request = DeletionFixtures::off($person, $user, ['stopped_at' => CarbonImmutable::now(), 'stopped_by' => $word]);
    RightsFixtures::panel($this->admin);

    $page = PeopleFixtures::visit(dacPath($request))->assertOk()->viewData('page');

    expect($page['props']['request']['switchedOff']['stopped'])->toBe(['at' => '2027-01-15T06:00:00Z', 'reason' => $sentence]);
    if ($word !== 'legal_hold') {
        expect((string) json_encode($page))->not->toContain($word);
    }
})->with([
    ['legal_hold', 'A legal hold is on this person.'],
    ['open_critical_alert', DAC_CRITICAL],
    ['live_booking', 'A consult is still booked. It must take place or be cancelled first.'],
    ['live_order', 'An order is still open. It must end or be cancelled first.'],
    ['unhandled_wallets', DAC_OTHER],
]);

it('names the day of the consult that stands in the way, and nothing else about it, when accepting and when the end is held up', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    $doctor = CalendarFixtures::doctor();
    // The next one is named, whichever was booked first.
    foreach (['2027-01-25 09:00', '2027-01-18 09:00'] as $start) {
        Booking::factory()->create(['person_id' => $person->id, 'slot_id' => BookingFixtures::slot($doctor, $start), 'status' => 'confirmed']);
    }
    $sentence = 'A consult on 18/01/2027 is still booked. It must take place or be cancelled first.';
    $request = DeletionFixtures::asked($person, $user);
    RightsFixtures::panel($this->admin, stepUp: true);

    $answer = PeopleFixtures::form('post', dacPath($request).'/accept-deletion', ['typed' => dacTyped($request)], dacPath($request));

    expect(PeopleFixtures::errors($answer))->toBe(['acceptDeletion' => DAC_BLOCKED.' '.$sentence]);

    $request->forceFill(['status' => 'cancelled'])->save();
    $off = DeletionFixtures::off($person, $user, ['stopped_at' => CarbonImmutable::now(), 'stopped_by' => 'live_booking']);
    $page = PeopleFixtures::visit(dacPath($off))->assertOk()->viewData('page');
    expect($page['props']['request']['switchedOff']['stopped']['reason'])->toBe($sentence);
});

it('says it in the language of whoever reads the page', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    $request = DeletionFixtures::off($person, $user, ['stopped_at' => CarbonImmutable::now(), 'stopped_by' => 'legal_hold']);
    RightsFixtures::panel($this->admin);

    $page = $this->withUnencryptedCookie('locale', 'bn')->get(dacPath($request))->assertOk()->viewData('page');

    expect($page['props']['request']['switchedOff']['stopped']['reason'])->toBe('এই ব্যক্তির উপর আইনি সংরক্ষণ আছে।');
});

it('asks for what the request says, not for what the form chose: a request of a patient never takes the characters of its id', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    $request = DeletionFixtures::asked($person, $user);
    RightsFixtures::panel($this->admin, stepUp: true);

    PeopleFixtures::form('post', dacPath($request).'/accept-deletion', ['typed' => substr($request->id, -4), 'origin' => 'operations'], dacPath($request))->assertSessionHasErrors('typed');

    expect($request->refresh()->status)->toBe('in_progress');
});

it('has words in both languages for every reason of the list', function (): void {
    foreach (['legal_hold', 'last_adult', 'consent_given', 'dependant_restorable', 'export_open', 'account_locked', 'number_move_open', 'no_manager',
        'requester_not_entitled', 'sms_unavailable', 'failed', 'open_critical_alert', 'family_without_holder', 'notice_failed', 'live_booking', 'live_booking_on', 'live_order', 'live_order_on', 'other'] as $word) {
        foreach (['en', 'bn'] as $locale) {
            expect(__("accounts_deletion.stop.{$word}", [], $locale))->not->toStartWith('accounts_deletion.');
        }
    }
});
