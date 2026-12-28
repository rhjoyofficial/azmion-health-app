<?php

declare(strict_types=1);

use App\Core\Database\Casts\Bytea;
use App\Core\DataRights\ErasureRun;
use App\Core\Notify\Models\MessageLog;
use App\Models\User;
use App\Modules\Accounts\Models\Person;
use App\Modules\Foundation\Actions\IssueTicket;
use App\Modules\Foundation\Actions\RequestCode;
use App\Modules\Foundation\Actions\TombstoneLogin;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Foundation\Support\SecurityNotices;
use App\Modules\Foundation\Support\TicketKind;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\FactorsFixtures;
use Tests\Support\FlowsFixtures;

/*
 * plan-WP-08 decision 33 (hand-over 8.2 of plan-WP-11): the login half of every erasure is ONE Foundation Action, so the
 * `users` row has one shape whoever erases. In the caller's transaction: two-step forced on, every role revoked, every
 * device session, token and web session gone, auth tickets and the phone's codes deleted, two-step secrets cleared,
 * the row emptied (`status = 'erased'`), and one `deletion_logs` row per row it deleted or tombstoned. It refuses a
 * login that still holds a person unless the run names that person (only EraseAccount makes such a run).
 */

beforeEach(function (): void {
    $this->clock = FlowsFixtures::boot();
});

function tlRun(?string $personId = null): ErasureRun
{
    return new ErasureRun('data_rights', 'data_rights.deletion_request', 'request-1', (string) Str::uuid7(), $personId);
}

/** A login with a device, a token, a web session, a ticket and a live code of its phone. */
function tlLoginWithEverything(array $roles = ['DOC']): User
{
    $user = FactorsFixtures::user($roles, method: 'totp');
    $device = FactorsFixtures::device($user);
    $user->createToken('app', ['app:doctor'])->accessToken->forceFill(['device_session_id' => $device->id])->save();
    DB::table('sessions')->insert(['id' => Str::random(40), 'user_id' => $user->id, 'ip_address' => '10.0.0.1', 'user_agent' => 'test', 'payload' => 'x', 'last_activity' => time()]);
    app(IssueTicket::class)->handle(TicketKind::SecondStep, Surface::Console, (string) $user->phone_hash, $user->account_kind, $user->id, $device->id);
    app(RequestCode::class)->handle((string) $user->phone_enc, 'sign_in', Surface::Console, 'en');

    return $user->refresh();
}

it('empties the login of a user with no person, in one shape (decision 33)', function (): void {
    $user = tlLoginWithEverything();
    $phoneHash = (string) $user->phone_hash;
    $run = tlRun();

    DB::transaction(fn () => app(TombstoneLogin::class)->handle($user, $run));
    $row = DB::table('users')->where('id', $user->id)->first();

    expect($row->status)->toBe('erased')
        ->and($row->phone_enc)->toBeNull()
        ->and($row->phone_hash)->toBeNull()
        ->and($row->email)->toBeNull()
        ->and($row->pin_hash)->toBeNull()
        ->and($row->erased_at)->not->toBeNull()
        ->and((bool) $row->two_factor_required)->toBeTrue()
        ->and(DB::table('user_roles')->where('user_id', $user->id)->whereNull('revoked_at')->count())->toBe(0)
        ->and(DB::table('device_sessions')->where('user_id', $user->id)->count())->toBe(0)
        ->and(DB::table('personal_access_tokens')->where('tokenable_id', $user->id)->count())->toBe(0)
        ->and(DB::table('sessions')->where('user_id', $user->id)->count())->toBe(0)
        ->and(DB::table('auth_tickets')->where('user_id', $user->id)->count())->toBe(0)
        ->and(DB::table('otp_codes')->where('phone_hash', Bytea::literal($phoneHash))->count())->toBe(0)
        ->and(DB::table('user_two_factor')->where('user_id', $user->id)->value('secret_enc'))->toBeNull()
        ->and(DB::table('user_two_factor')->where('user_id', $user->id)->value('recovery_codes_enc'))->toBeNull();
});

it('writes one deletion_logs row per row it deleted or tombstoned, with the run\'s values', function (): void {
    $user = tlLoginWithEverything();
    $run = tlRun();

    DB::transaction(fn () => app(TombstoneLogin::class)->handle($user, $run));
    $logs = DB::table('deletion_logs')->where('job_run_id', $run->jobRunId)->get();
    $byType = $logs->groupBy('data_type')->map(fn ($rows) => $rows->pluck('method')->unique()->values()->all())->sortKeys()->all();

    expect($byType)->toBe([
        'auth_tickets' => ['deleted'],
        'device_sessions' => ['deleted'],
        // The text of the code above, to this number.
        'message_logs' => ['anonymised'],
        'otp_codes' => ['deleted'],
        'users' => ['tombstoned'],
    ])
        ->and($logs->where('data_type', 'users')->first()->record_id)->toBe($user->id)
        ->and($logs->pluck('person_id')->unique()->values()->all())->toBe([null])
        ->and($logs->pluck('trigger')->unique()->values()->all())->toBe(['data_rights'])
        ->and($logs->pluck('rule_key')->unique()->values()->all())->toBe(['data_rights.deletion_request'])
        ->and($logs->pluck('rule_value')->unique()->values()->all())->toBe(['request-1'])
        ->and($logs->pluck('files_deleted')->unique()->values()->all())->toBe([0]);
});

it('refuses a login that holds a person when the run does not name that person, and writes nothing', function (): void {
    $user = FactorsFixtures::user(['PAT']);
    $person = Person::factory()->create(['user_id' => $user->id, 'created_by' => $user->id]);

    expect(fn () => DB::transaction(fn () => app(TombstoneLogin::class)->handle($user, tlRun())))->toThrow(LogicException::class)
        ->and(fn () => DB::transaction(fn () => app(TombstoneLogin::class)->handle($user, tlRun((string) Str::uuid7()))))->toThrow(LogicException::class)
        ->and(DB::table('users')->where('id', $user->id)->value('status'))->toBe('active')
        ->and(DB::table('deletion_logs')->count())->toBe(0);

    $run = tlRun($person->id);
    DB::transaction(fn () => app(TombstoneLogin::class)->handle($user, $run));

    expect(DB::table('users')->where('id', $user->id)->value('status'))->toBe('erased')
        ->and(DB::table('deletion_logs')->where('data_type', 'users')->value('person_id'))->toBe($person->id);
});

it('sends no security notice to the erased account, not even one queued before the erasure in the same transaction', function (): void {
    $user = FactorsFixtures::user(['PAT']);
    $person = Person::factory()->create(['user_id' => $user->id, 'created_by' => $user->id]);

    DB::transaction(function () use ($user, $person): void {
        SecurityNotices::sendAfterCommit($user, 'security.new_sign_in');
        app(TombstoneLogin::class)->handle($user, tlRun($person->id));
    });

    expect(DB::table('notifications')->where('user_id', $user->id)->count())->toBe(0)
        ->and(DB::table('message_logs')->count())->toBe(0);
});

it('leaves nothing of the person in the message log, whoever erases: login, person, thing, number and text go', function (): void {
    $user = FactorsFixtures::user(['PAT']);
    $number = (string) $user->phone_enc;
    $theirs = ['user_id' => $user->id, 'template_key' => 'test.message', 'body_enc' => 'Rahima, your code', 'about_type' => 'test', 'about_id' => (string) Str::uuid7(), 'provider' => null, 'status' => 'queued', 'due_at' => now()];
    $toLogin = MessageLog::factory()->create(['to_hash' => null, 'to_masked' => null] + $theirs);
    $toNumber = MessageLog::factory()->create(['circle' => 'number', 'to_enc' => $number, 'to_hash' => $user->phone_hash, 'to_masked' => '01XXXXXX123'] + $theirs);
    $run = tlRun();

    DB::transaction(fn () => app(TombstoneLogin::class)->handle($user, $run));

    $row = MessageLog::query()->whereKey($toNumber->id)->sole();
    expect(MessageLog::query()->whereKey($toLogin->id)->exists())->toBeFalse()
        ->and([$row->status, $row->reason, $row->user_id, $row->about_type, $row->about_id, $row->to_enc, $row->body_enc])->toBe(['skipped', 'erased', null, null, null, null, null])
        ->and(DB::table('deletion_logs')->where('job_run_id', $run->jobRunId)->where('data_type', 'message_logs')->pluck('method', 'record_id')->all())
        ->toEqual([$toLogin->id => 'deleted', $toNumber->id => 'anonymised']);
});

it('leaves a message to the same number alone while another login has that number', function (): void {
    $user = FactorsFixtures::user([], kind: 'doctor');
    $other = FactorsFixtures::user(['PAT']);
    DB::update('UPDATE users SET phone_hash = (SELECT d.phone_hash FROM users d WHERE d.id = ?) WHERE id = ?', [$user->id, $other->id]);
    $row = MessageLog::factory()->create(['circle' => 'number', 'to_enc' => (string) $user->phone_enc, 'to_hash' => $user->phone_hash, 'to_masked' => '01XXXXXX123',
        'template_key' => 'test.message', 'user_id' => null, 'body_enc' => 'An invitation', 'provider' => null, 'status' => 'queued', 'due_at' => now()]);

    DB::transaction(fn () => app(TombstoneLogin::class)->handle($user, tlRun()));

    expect($row->refresh()->status)->toBe('queued')
        ->and($row->body_enc)->toBe('An invitation');
});

it('empties a login that waited switched off as well, and keeps the moment it was closed (plan-WP-08 decision 51)', function (): void {
    $user = FlowsFixtures::patient();
    $person = Person::query()->where('user_id', $user->id)->firstOrFail();
    $closedAt = now()->subDays(61);
    $user->forceFill(['status' => 'closed', 'closed_at' => $closedAt])->save();

    DB::transaction(fn () => app(TombstoneLogin::class)->handle($user->refresh(), tlRun($person->id)));

    $row = User::query()->findOrFail($user->id);
    expect($row->status)->toBe('erased')
        ->and($row->phone_hash)->toBeNull()
        ->and($row->pin_hash)->toBeNull()
        ->and($row->closed_at?->getTimestamp())->toBe($closedAt->getTimestamp());
});
