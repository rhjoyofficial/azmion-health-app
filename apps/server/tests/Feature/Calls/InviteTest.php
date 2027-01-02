<?php

declare(strict_types=1);

use App\Core\Crypto\InviteCodeMac;
use App\Core\Notify\Models\MessageLog;
use App\Models\User;
use App\Modules\Calls\Models\CallInvite;
use App\Modules\Foundation\SignIn\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Tests\Support\BookingFixtures;
use Tests\Support\CallPagesContract;
use Tests\Support\CallScene;
use Tests\Support\MessageFixtures;
use Tests\Support\OfficeFixtures;
use Tests\Support\PeopleFixtures;

uses(RefreshDatabase::class);

/*
 * plan-WP-16 decision 6: somebody with an account comes into one call with a code of six digits and the ticked terms. The code goes to
 * the account with exactly this number, is stored as a hash alone, dies with the fifth wrong try and after its minutes, and nobody
 * learns whether a number has an account.
 */

beforeEach(function (): void {
    $this->scene = CallScene::booked();
    $this->url = "/app/people/{$this->scene->person->id}/consults/{$this->scene->consultId}/call/invitations";
    [$this->uncle, $this->unclePerson] = PeopleFixtures::patient('Uncle Kamal');
});

function invite16_as(User $user): void
{
    app()->forgetScopedInstances();
    OfficeFixtures::signIn($user, Surface::PatientWeb);
    test()->flushHeaders();
}

function invite16_ask(User $user, string $url, ?string $phone): TestResponse
{
    invite16_as($user);

    return test()->postJson($url, ['phone' => $phone]);
}

/** The code as the SMS to this login says it. */
function invite16_code(User $to): string
{
    $body = (string) MessageLog::query()->where('user_id', $to->id)->where('template_key', 'call.invited')->orderByDesc('created_at')->orderByDesc('id')->firstOrFail()->body_enc;
    preg_match('/(?<!\d)\d{6}(?!\d)/', $body, $found);

    return $found[0] ?? throw new RuntimeException('no code in the text');
}

/** @param  array<string, mixed>  $over */
function invite16_type(User $user, string $code, array $over = []): TestResponse
{
    invite16_as($user);

    return test()->from('/app/calls/code')->post('/app/calls/code', $over + ['code' => $code, 'version' => 1, 'locale' => 'en', 'agreed' => true], ['X-Inertia' => 'true']);
}

it('invites a number, and the one who has it comes in with the code and the terms', function (): void {
    $answer = invite16_ask($this->scene->patient, $this->url, $this->uncle->phone_enc)->assertCreated()->assertHeader('Cache-Control', 'no-store, private');
    $code = invite16_code($this->uncle);
    $row = CallInvite::query()->sole();

    expect(CallPagesContract::mismatches('CallInvitations', $answer->json()))->toBe([])
        ->and($answer->json('invitations.0'))->toMatchArray(['id' => $row->id, 'phone' => '*******'.substr((string) $this->uncle->phone_enc, -3), 'state' => 'waiting'])
        ->and($answer->json('codeMinutes'))->toBe(30)
        ->and((string) $answer->getContent())->not->toContain($code)
        ->and(InviteCodeMac::matches($row->id, $code, $row->code_hash))->toBeTrue()
        ->and($row->invited_user_id)->toBeNull();

    invite16_type($this->uncle, $code)->assertRedirect("/app/calls/{$this->scene->consultId}/call");
    $row->refresh();
    $consent = DB::table('consent_records')->where('person_id', $this->unclePerson->id)->where('context', 'call_invite')->sole();
    expect([$row->invited_user_id, $row->terms_version])->toBe([$this->uncle->id, 1])->and($row->accepted_at)->not->toBeNull()
        ->and([$consent->action, $consent->method, $consent->consult_id])->toBe(['given', 'in_app_tick', null])
        ->and(DB::table('audit_logs')->whereIn('action', ['call.invited', 'call.invite_accepted'])->orderBy('occurred_at')->orderBy('id')->pluck('action')->all())->toBe(['call.invited', 'call.invite_accepted']);
    invite16_as($this->uncle);
    $this->getJson("/app/calls/{$this->scene->consultId}/call/state")->assertOk();
    $this->postJson("/app/calls/{$this->scene->consultId}/call/token")->assertOk();
    expect(invite16_ask($this->scene->patient, $this->url, null)->status())->toBe(422);
    invite16_as($this->scene->patient);
    expect($this->getJson($this->url)->json('invitations.0.state'))->toBe('accepted');
});

it('takes a code in Bangla digits, and works once', function (): void {
    invite16_ask($this->scene->patient, $this->url, $this->uncle->phone_enc)->assertCreated();
    $code = invite16_code($this->uncle);
    invite16_type($this->uncle, strtr($code, array_combine(range(0, 9), mb_str_split('০১২৩৪৫৬৭৮৯'))))->assertRedirect("/app/calls/{$this->scene->consultId}/call");

    invite16_type($this->uncle, $code)->assertSessionHasErrors('code');
});

it('is dead after five wrong tries, also for the right code', function (): void {
    invite16_ask($this->scene->patient, $this->url, $this->uncle->phone_enc)->assertCreated();
    $code = invite16_code($this->uncle);
    $wrong = $code === '111111' ? '222222' : '111111';
    foreach (range(1, 5) as $try) {
        invite16_type($this->uncle, $wrong)->assertSessionHasErrors('code');
        expect(CallInvite::query()->sole()->wrong_tries)->toBe($try);
    }
    invite16_type($this->uncle, $code)->assertSessionHasErrors('code');
    invite16_as($this->scene->patient);

    expect(CallInvite::query()->sole())->accepted_at->toBeNull()->wrong_tries->toBe(5)
        ->and($this->getJson($this->url)->json('invitations.0.state'))->toBe('expired');
});

it('is too late after its minutes', function (): void {
    MessageFixtures::setting('calls.invite_code.expiry_minutes', 10);
    invite16_ask($this->scene->patient, $this->url, $this->uncle->phone_enc)->assertCreated();
    $code = invite16_code($this->uncle);
    $this->scene->clock->advance('10 minutes');
    invite16_type($this->uncle, $code)->assertSessionHasErrors('code');

    expect(CallInvite::query()->sole()->accepted_at)->toBeNull();
});

it('takes the code from no other account, and says the same as to a wrong one', function (): void {
    invite16_ask($this->scene->patient, $this->url, $this->uncle->phone_enc)->assertCreated();
    $code = invite16_code($this->uncle);
    $other = PeopleFixtures::patient('Kamal Hossain')[0];
    invite16_type($other, $code)->assertSessionHasErrors('code');
    $told = session('errors')->first('code');
    invite16_type($this->uncle, $code === '111111' ? '222222' : '111111')->assertSessionHasErrors('code');

    expect(session('errors')->first('code'))->toBe($told)->and(CallInvite::query()->sole()->wrong_tries)->toBe(1);
});

it('wants the terms ticked, in the version that was shown, and counts no try for that', function (): void {
    invite16_ask($this->scene->patient, $this->url, $this->uncle->phone_enc)->assertCreated();
    $code = invite16_code($this->uncle);
    invite16_type($this->uncle, $code, ['agreed' => false])->assertSessionHasErrors('agreed');
    invite16_type($this->uncle, $code, ['version' => 9])->assertSessionHasErrors('agreed');

    expect(CallInvite::query()->sole())->accepted_at->toBeNull()->wrong_tries->toBe(0)
        ->and(DB::table('consent_records')->where('person_id', $this->unclePerson->id)->where('context', 'call_invite')->count())->toBe(0);
    invite16_type($this->uncle, $code)->assertRedirect("/app/calls/{$this->scene->consultId}/call");
});

it('shows the page of the code with the text to tick, and no word about who invites', function (): void {
    invite16_ask($this->scene->patient, $this->url, $this->uncle->phone_enc)->assertCreated();
    foreach ([$this->uncle, PeopleFixtures::patient('Kamal Hossain')[0]] as $user) {
        invite16_as($user);
        $this->get('/app/calls/code')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->component('patient/calls/code')->where('terms.version', 1)->where('postUrl', '/app/calls/code'))
            ->assertDontSee('Rahima');
        expect(CallPagesContract::mismatches('CallCodePage', CallPagesContract::props('/app/calls/code')))->toBe([]);
    }
});

it('answers alike for a number with an account and for one without, and writes nothing about it anywhere', function (): void {
    $has = invite16_ask($this->scene->patient, $this->url, $this->uncle->phone_enc)->assertCreated();
    $second = CallScene::booked();
    $hasNot = invite16_ask($second->patient, "/app/people/{$second->person->id}/consults/{$second->consultId}/call/invitations", '01799999999')->assertCreated();

    expect(array_keys($hasNot->json('invitations.0')))->toBe(array_keys($has->json('invitations.0')))
        ->and($hasNot->json('invitations.0.state'))->toBe($has->json('invitations.0.state'))
        ->and(MessageLog::query()->where('template_key', 'call.invited')->pluck('user_id')->all())->toBe([$this->uncle->id])
        ->and((string) DB::table('audit_logs')->where('action', 'call.invited')->get()->toJson())->not->toContain(substr((string) $this->uncle->phone_enc, -10));
});

it('keeps the code out of the notice, of the log and of the audit', function (): void {
    invite16_ask($this->scene->patient, $this->url, $this->uncle->phone_enc)->assertCreated();
    $code = invite16_code($this->uncle);

    foreach (['notifications', 'audit_logs', 'call_invites', 'message_logs'] as $table) {
        expect((string) json_encode(DB::table($table)->get()->map(fn (object $row): array => array_map(fn (mixed $value): mixed => is_resource($value) ? bin2hex((string) stream_get_contents($value)) : $value, (array) $row))->all()))
            ->not->toMatch('/(?<![\da-f])'.$code.'(?![\da-f])/');
    }
    expect(DB::table('notifications')->where('user_id', $this->uncle->id)->where('template_key', 'call.invited')->count())->toBe(1);
});

it('is given by the patient and a manager of the family, and by nobody else', function (): void {
    $carer = BookingFixtures::caregiver($this->scene->person, ['consults', 'consult_on_behalf']);
    foreach ([$carer, $this->uncle] as $user) {
        invite16_as($user);
        $this->getJson($this->url)->assertNotFound();
        $this->postJson($this->url, ['phone' => '01799999999'])->assertNotFound();
    }
    invite16_as($this->scene->patient);
    $this->postJson("/app/calls/{$this->scene->consultId}/call/invitations", ['phone' => '01799999999'])->assertNotFound();

    expect(CallInvite::query()->count())->toBe(0);
});

it('refuses the own number and what is no number', function (): void {
    invite16_ask($this->scene->patient, $this->url, $this->scene->patient->phone_enc)->assertStatus(422)->assertJsonPath('code', 'invite_self')->assertJsonStructure(['errors' => ['phone']]);
    foreach (['', '12345', 'abc', null] as $wrong) {
        invite16_ask($this->scene->patient, $this->url, $wrong)->assertStatus(422)->assertJsonStructure(['errors' => ['phone']]);
    }

    expect(CallInvite::query()->count())->toBe(0);
});

it('sends a new code to a number that is asked again, and the old one is dead', function (): void {
    invite16_ask($this->scene->patient, $this->url, $this->uncle->phone_enc)->assertCreated();
    $old = invite16_code($this->uncle);
    $this->scene->clock->advance('1 minute');
    $list = invite16_ask($this->scene->patient, $this->url, $this->uncle->phone_enc)->assertCreated()->json('invitations');
    $new = invite16_code($this->uncle);

    expect($list)->toHaveCount(1)->and(CallInvite::query()->whereNull('revoked_at')->count())->toBe(1);
    if ($old !== $new) {
        invite16_type($this->uncle, $old)->assertSessionHasErrors('code');
    }
    invite16_type($this->uncle, $new)->assertRedirect("/app/calls/{$this->scene->consultId}/call");
    // Somebody who is in is not asked again: nothing changes.
    invite16_ask($this->scene->patient, $this->url, $this->uncle->phone_enc)->assertCreated()->assertJsonPath('invitations.0.state', 'accepted');
    expect(CallInvite::query()->whereNotNull('accepted_at')->whereNull('revoked_at')->count())->toBe(1);
});

it('has no more open invitations than places in the room', function (): void {
    MessageFixtures::setting('calls.max_people', 3);
    invite16_ask($this->scene->patient, $this->url, $this->uncle->phone_enc)->assertCreated();
    invite16_ask($this->scene->patient, $this->url, '01799999999')->assertStatus(409)->assertJsonPath('code', 'invite_too_many');
    invite16_as($this->scene->patient);
    $this->deleteJson($this->url.'/'.CallInvite::query()->sole()->id)->assertOk()->assertJsonPath('invitations', []);

    invite16_ask($this->scene->patient, $this->url, '01799999999')->assertCreated();
});

it('ends with the taking back: the code is dead, and who was in is out', function (): void {
    invite16_ask($this->scene->patient, $this->url, $this->uncle->phone_enc)->assertCreated();
    invite16_type($this->uncle, invite16_code($this->uncle))->assertRedirect();
    $id = CallInvite::query()->sole()->id;
    invite16_as($this->scene->patient);
    $this->deleteJson($this->url.'/'.$id)->assertOk();
    $this->deleteJson($this->url.'/'.$id)->assertNotFound();
    $this->deleteJson($this->url.'/'.Str::uuid7())->assertNotFound();
    invite16_as($this->uncle);

    $this->getJson("/app/calls/{$this->scene->consultId}/call/state")->assertNotFound();
    expect(DB::table('audit_logs')->where('action', 'call.invite_revoked')->count())->toBe(1);
});

it('sends no more texts to one number than codes for a sign-in, whoever invites, and nobody learns it', function (): void {
    $other = $this->scene->another();
    MessageFixtures::setting('rate_limits.otp_send', ['per_phone' => [2, 60], 'per_device' => [5, 60], 'per_ip' => [20, 60]]);
    foreach (range(1, 2) as $time) {
        invite16_ask($this->scene->patient, $this->url, $this->uncle->phone_enc)->assertCreated();
    }
    invite16_ask($other->patient, "/app/people/{$other->person->id}/consults/{$other->consultId}/call/invitations", $this->uncle->phone_enc)
        ->assertCreated()->assertJsonPath('invitations.0.state', 'waiting');

    expect(MessageLog::query()->where('template_key', 'call.invited')->count())->toBe(2);
});

it('takes no more invitations of one person than that, whether the numbers have an account or not', function (): void {
    MessageFixtures::setting('rate_limits.otp_send', ['per_phone' => [2, 60], 'per_device' => [5, 60], 'per_ip' => [20, 60]]);
    invite16_ask($this->scene->patient, $this->url, $this->uncle->phone_enc)->assertCreated();
    invite16_ask($this->scene->patient, $this->url, '01799999991')->assertCreated();
    foreach (['01799999992', $this->uncle->phone_enc] as $phone) {
        invite16_ask($this->scene->patient, $this->url, $phone)->assertStatus(429)->assertJsonPath('code', 'invite_too_often');
    }
    $other = $this->scene->another();
    invite16_ask($other->patient, "/app/people/{$other->person->id}/consults/{$other->consultId}/call/invitations", '01799999992')->assertCreated();

    expect(CallInvite::query()->count())->toBe(3);
});

it('says while inviting what a guest will see', function (): void {
    expect(__('call.invite.hint', ['minutes' => 15], 'en'))->toContain('They see only what is written and sent after they come in.')
        ->and(__('call.invite.needs', [], 'en'))->toContain('needs a {brand} account with this number')
        ->and(__('call.invite.needs', [], 'bn'))->toContain('{brand}')->not->toBe(__('call.invite.needs', [], 'en'));
});

it('takes back nothing of another consult', function (): void {
    $other = $this->scene->another();
    $foreign = CallInvite::factory()->create(['consult_id' => $other->consultId]);
    invite16_as($this->scene->patient);
    $this->deleteJson($this->url.'/'.$foreign->id)->assertNotFound();

    expect($foreign->refresh()->revoked_at)->toBeNull();
});

it('invites nobody and lets nobody in when the call is over', function (): void {
    invite16_ask($this->scene->patient, $this->url, $this->uncle->phone_enc)->assertCreated();
    $code = invite16_code($this->uncle);
    DB::table('consults')->where('id', $this->scene->consultId)->update(['status' => 'cancelled']);
    invite16_type($this->uncle, $code)->assertSessionHasErrors('code');

    invite16_ask($this->scene->patient, $this->url, '01799999999')->assertStatus(409)->assertJsonPath('code', 'call_over');
    expect(CallInvite::query()->whereNotNull('accepted_at')->count())->toBe(0);
});

it('has its keys and its limits', function (): void {
    foreach (['index' => 'throttle:api', 'store' => 'throttle:call_write', 'destroy' => 'throttle:call_write'] as $end => $limiter) {
        expect(Route::getRoutes()->getByName("app.people.consults.call.invitations.{$end}")?->gatherMiddleware())->toContain('can:calls.call.invite')->toContain($limiter);
    }
    expect(Route::getRoutes()->getByName('app.calls.code.store')?->gatherMiddleware())->toContain('throttle:call_code')->toContain('can:calls.join_token.get');
});
