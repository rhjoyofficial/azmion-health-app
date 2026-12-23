<?php

declare(strict_types=1);

use App\Core\Crypto\BlindIndex;
use App\Modules\Accounts\Actions\Moves\CheckSupportNumberMove;
use App\Modules\Accounts\Models\PhoneChangeRequest;
use App\Modules\Accounts\Support\AccountsProblem;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Tests\Support\AccessFixtures;
use Tests\Support\AdminPagesContract;
use Tests\Support\ContentFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\MoveFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\SettingsFixtures;

/*
 * Review RW8D2, H-3 (plan-WP-08 decision 37): staff call both sides themselves, never whoever calls them. The two full
 * numbers come one time per press, written down each time; a check says what both calls gave, and an owner who does not know
 * of the move stops the check.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    $this->checker = AccessFixtures::staff(['OPS'], 'Ops Checker');
    [$this->user, $this->person] = PeopleFixtures::patient();
    $this->old = (string) $this->user->phone_enc;
    $this->new = FlowsFixtures::phone();
    $this->move = MoveFixtures::request($this->user, $this->new);
});

afterEach(function (): void {
    ContentFixtures::removeObjects();
});

function callsPost(string $step, array $data = []): TestResponse
{
    app()->forgetScopedInstances();

    return test()->postJson('/admin/phone-moves/'.test()->move->id.'/'.$step, $data);
}

/** @return array<string, mixed> the props of the request's page, held to the contract */
function callsPage(): array
{
    $answer = test()->withHeaders(SettingsFixtures::inertia())->get('/admin/phone-moves/'.test()->move->id)->assertOk();
    test()->flushHeaders();
    $props = array_intersect_key($answer->json('props'), array_flip(['move', 'viewerIsChecker', 'actions']));
    expect(AdminPagesContract::mismatches('admin/accounts/phone-move', $props))->toBe([]);

    return $props;
}

/** The open way back of another patient, whose number was moved away from them; it becomes the request of the test. */
function callsWayBack(): PhoneChangeRequest
{
    [$user] = PeopleFixtures::patient('Rahima Begum');
    $old = (string) $user->phone_enc;
    MoveFixtures::wrongMove($user);
    MoveFixtures::wayBack($user, $old);
    test()->move = PhoneChangeRequest::query()->where('user_id', $user->id)->where('returns', true)->sole();

    return test()->move;
}

/** Nothing of a check stands on the request of the test, and no check stands in the trail. */
function callsNothingWritten(): void
{
    expect(test()->move->refresh())->status->toBe('pending')->checked_by->toBeNull()->checked_at->toBeNull()->check_note->toBeNull()
        ->face_matched->toBeNull()->old_number_answer->toBeNull()
        ->and(AccessFixtures::audits('phone_move.checked'))->toBe([])
        ->and(AccessFixtures::audits('phone_move.owner_does_not_know'))->toBe([]);
}

it('gives staff both full numbers on a press, never on a page, and writes each press down', function (): void {
    AccessFixtures::signIn($this->checker);
    $page = callsPage();
    expect($page['actions']['numbers'])->toEndWith("/admin/phone-moves/{$this->move->id}/numbers")
        ->and(json_encode($page))->not->toContain(substr($this->old, 4))
        ->and(json_encode($page))->not->toContain(substr($this->new, 4));

    foreach ([1, 2] as $times) {
        $answer = callsPost('numbers')->assertOk();
        expect($answer->json())->toBe(['old' => $this->old, 'new' => $this->new])
            ->and($answer->headers->get('Cache-Control'))->toContain('no-store')
            ->and(AccessFixtures::audits('phone_move.numbers_shown'))->toHaveCount($times)
            ->and(DB::table('access_logs')->where('subject_type', 'phone_change_requests')->where('subject_id', $this->move->id)
                ->where('person_id', $this->person->id)->where('user_id', $this->checker->id)->where('basis', 'staff_permission')->count())->toBe($times);
    }
    // The numbers themselves stand in no trail.
    foreach (['audit_logs', 'access_logs'] as $table) {
        $rows = implode("\n", array_column(DB::select("SELECT row_to_json(t)::text AS j FROM {$table} t"), 'j'));
        expect($rows)->not->toContain(substr($this->old, 4))->not->toContain(substr($this->new, 4));
    }
});

it('writes down each look of staff at one request, as the look-up page does, and none for the list or for who may not look', function (): void {
    $looks = fn (): array => DB::table('access_logs')->orderBy('occurred_at')->orderBy('id')->get(['person_id', 'user_id', 'basis', 'subject_type', 'subject_id'])->map(fn (object $row): array => (array) $row)->all();
    $row = ['person_id' => $this->person->id, 'user_id' => $this->checker->id, 'basis' => 'staff_permission', 'subject_type' => 'persons', 'subject_id' => $this->person->id];

    AccessFixtures::signIn(AccessFixtures::staff(['CE'], 'Editor One'));
    test()->withHeaders(SettingsFixtures::inertia())->get("/admin/phone-moves/{$this->move->id}")->assertForbidden();
    test()->flushHeaders();
    AccessFixtures::signIn($this->checker);
    test()->withHeaders(SettingsFixtures::inertia())->get('/admin/phone-moves')->assertOk();
    test()->flushHeaders();
    expect($looks())->toBe([]);

    callsPage();
    expect($looks())->toBe([$row]);
    $this->move->forceFill(['status' => 'rejected'])->saveQuietly();
    callsPage();
    expect($looks())->toBe([$row, $row]);
});

it('gives no number of a closed request, of an account that moved since, to staff without the key, or to the holder of the new number', function (): void {
    AccessFixtures::signIn(AccessFixtures::staff(['CE'], 'Editor One'));
    callsPost('numbers')->assertForbidden();
    $insider = AccessFixtures::staff(['OPS'], 'Ops Insider');
    $insider->forceFill(['phone_enc' => $this->new, 'phone_hash' => BlindIndex::of(BlindIndex::PHONE, $this->new)])->save();
    AccessFixtures::signIn($insider);
    callsPost('numbers')->assertStatus(403)->assertJsonPath('code', 'phone_move_own_number');

    AccessFixtures::signIn($this->checker);
    $moved = FlowsFixtures::phone();
    $this->user->forceFill(['phone_enc' => $moved, 'phone_hash' => BlindIndex::of(BlindIndex::PHONE, $moved)])->save();
    callsPost('numbers')->assertStatus(409)->assertJsonPath('code', 'phone_move_account_changed');
    $this->move->forceFill(['status' => 'rejected', 'new_phone_enc' => null])->save();
    callsPost('numbers')->assertStatus(409)->assertJsonPath('code', 'phone_move_changed');

    expect(AccessFixtures::audits('phone_move.numbers_shown'))->toBe([])
        ->and(DB::table('access_logs')->where('subject_type', 'phone_change_requests')->count())->toBe(0)
        ->and(callsPage()['actions']['numbers'])->toBeNull();
});

it('takes no check without both calls', function (array $wrong, string $field): void {
    AccessFixtures::signIn($this->checker);

    $answer = callsPost('check', array_filter(array_replace(MoveFixtures::checked(), $wrong), fn (mixed $value): bool => $value !== null))->assertStatus(422);

    expect(array_keys($answer->json('errors')))->toBe([$field])
        ->and($this->move->refresh()->status)->toBe('pending')
        ->and(AccessFixtures::audits('phone_move.checked'))->toBe([]);
})->with([
    'the face not asked' => [['face_matched' => null], 'face_matched'],
    'the face did not match' => [['face_matched' => false], 'face_matched'],
    'the old number not called' => [['old_number_answer' => null], 'old_number_answer'],
    'an answer that is none' => [['old_number_answer' => 'maybe'], 'old_number_answer'],
]);

it('keeps what the two calls gave and shows it to the second person', function (string $answer): void {
    AccessFixtures::signIn($this->checker);
    expect(callsPage()['move'])->toMatchArray(['faceMatched' => null, 'oldNumberAnswer' => null]);

    callsPost('check', MoveFixtures::checked(['old_number_answer' => $answer]))->assertStatus(303);

    expect($this->move->refresh()->status)->toBe('verified')
        ->and($this->move->old_number_answer)->toBe($answer);
    AccessFixtures::signIn(AccessFixtures::staff(['OPS'], 'Ops Approver'));
    expect(callsPage()['move'])->toMatchArray(['faceMatched' => true, 'oldNumberAnswer' => $answer]);
})->with(['knows', 'no_answer']);

it('refuses the check when the person on the old number does not know of the move, and keeps that answer for everybody', function (): void {
    AccessFixtures::signIn($this->checker);

    callsPost('check', MoveFixtures::checked(['old_number_answer' => 'does_not_know', 'reason' => 'She answered the call']))
        ->assertStatus(409)->assertJsonPath('code', 'phone_move_owner_does_not_know')->assertJsonPath('title', __('accounts_errors.phone_move_owner_does_not_know'));

    $audit = AccessFixtures::audits('phone_move.owner_does_not_know');
    expect($this->move->refresh()->status)->toBe('pending')
        ->and($this->move->checked_by)->toBeNull()
        ->and($this->move->face_matched)->toBeNull()
        ->and($this->move->old_number_answer)->toBe('does_not_know')
        ->and($audit)->toHaveCount(1)
        ->and($audit[0]->actor_user_id)->toBe($this->checker->id)
        ->and($audit[0]->reason)->toBe('She answered the call')
        ->and($this->user->refresh()->phone_enc)->toBe($this->old)
        ->and(callsPage()['move']['oldNumberAnswer'])->toBe('does_not_know');
});

it('clears both answers when the request goes back to be checked again', function (): void {
    MoveFixtures::check($this->checker, $this->move->id);
    $this->checker->forceFill(['status' => 'locked'])->save();
    $approver = AccessFixtures::staff(['OPS'], 'Ops Approver');
    AccessFixtures::signIn($approver);

    callsPost('approve', MoveFixtures::approval($this->move))->assertStatus(409)->assertJsonPath('code', 'phone_move_check_again');

    expect($this->move->refresh())->status->toBe('pending')->face_matched->toBeNull()->old_number_answer->toBeNull();
});

it('takes a note of 10 to 500 characters, as the page does, and refuses any other under its field', function (string $note, bool $taken): void {
    [$user] = PeopleFixtures::patient('Rahima Begum');
    $move = MoveFixtures::request($user);
    AccessFixtures::signIn(AccessFixtures::staff(['OPS'], 'Ops Note'));

    $answer = $this->postJson("/admin/phone-moves/{$move->id}/check", MoveFixtures::checked(['note' => $note]));

    $taken ? $answer->assertStatus(303) : $answer->assertUnprocessable()->assertJsonValidationErrors(['note']);
    expect($move->refresh()->check_note)->toBe($taken ? $note : null);
})->with([
    '9' => [str_repeat('n', 9), false], '10' => [str_repeat('n', 10), true],
    '500, in Bangla' => [str_repeat('ন', 500), true], '501' => [str_repeat('n', 501), false],
]);

/*
 * Lead decision of 23 Dec 2026: the owner on the old number can say that they do not know of the move before anybody was called
 * on video. That answer is written without the tick for the face: it only stops a check. Nothing else is taken without the face.
 */

it('writes down that the old number does not know, also before anybody was seen on video', function (array $face): void {
    AccessFixtures::signIn($this->checker);
    $form = array_diff_key(MoveFixtures::checked(['old_number_answer' => 'does_not_know', 'reason' => 'She answered the call']), ['face_matched' => 1]);

    callsPost('check', $form + $face)->assertStatus(409)->assertJsonPath('code', 'phone_move_owner_does_not_know');

    $audit = AccessFixtures::audits('phone_move.owner_does_not_know');
    expect($this->move->refresh())->status->toBe('pending')->checked_by->toBeNull()->checked_at->toBeNull()
        ->face_matched->toBeNull()->old_number_answer->toBe('does_not_know')
        ->and($audit)->toHaveCount(1)
        ->and($audit[0]->actor_user_id)->toBe($this->checker->id)
        ->and($audit[0]->reason)->toBe('She answered the call')
        ->and(AccessFixtures::audits('phone_move.checked'))->toBe([])
        ->and(callsPage()['move'])->toMatchArray(['faceMatched' => null, 'oldNumberAnswer' => 'does_not_know']);
})->with(['the face left out' => [[]], 'the face not ticked' => [['face_matched' => false]]]);

it('takes no other answer without the face', function (string $answer, array $face): void {
    AccessFixtures::signIn($this->checker);
    $form = array_diff_key(MoveFixtures::checked(['old_number_answer' => $answer]), ['face_matched' => 1]);

    $refused = callsPost('check', $form + $face)->assertStatus(422);

    expect(array_keys($refused->json('errors')))->toBe(['face_matched']);
    callsNothingWritten();
})->with(['knows', 'no_answer'])->with(['the face left out' => [[]], 'the face not ticked' => [['face_matched' => false]]]);

it('wants the face on a way back, where "does not know" stops nothing', function (array $face): void {
    callsWayBack();
    AccessFixtures::signIn($this->checker);
    $form = array_diff_key(MoveFixtures::checked(['old_number_answer' => 'does_not_know']), ['face_matched' => 1]);

    $refused = callsPost('check', $form + $face)->assertStatus(422);

    expect(array_keys($refused->json('errors')))->toBe(['face_matched']);
    callsNothingWritten();

    callsPost('check', MoveFixtures::checked(['old_number_answer' => 'does_not_know']))->assertStatus(303);
    expect($this->move->refresh())->status->toBe('verified')->face_matched->toBeTrue()->old_number_answer->toBe('does_not_know');
})->with(['the face left out' => [[]], 'the face not ticked' => [['face_matched' => false]]]);

it('is refused by the Action itself without a face that matched, whatever a form let through', function (bool $wayBack, string $answer): void {
    $wayBack && callsWayBack();

    expect(fn () => app(CheckSupportNumberMove::class)->handle($this->checker, $this->move->id, 'Video call at noon', 'Checked', $answer, false))
        ->toThrow(function (ValidationException $refused): void {
            expect(array_keys($refused->errors()))->toBe(['face_matched']);
        });

    callsNothingWritten();
})->with([
    'the owner knows' => [false, 'knows'], 'nobody answered' => [false, 'no_answer'],
    'a way back, knows' => [true, 'knows'], 'a way back, does not know' => [true, 'does_not_know'],
]);

it('keeps that answer in the Action without a face, and still checks nothing', function (): void {
    expect(fn () => app(CheckSupportNumberMove::class)->handle($this->checker, $this->move->id, 'She answered the call', 'Called', 'does_not_know', false))
        ->toThrow(AccountsProblem::class);

    expect($this->move->refresh())->status->toBe('pending')->face_matched->toBeNull()->old_number_answer->toBe('does_not_know');
});

/*
 * Lead decision of 23 Dec 2026, corrected the same day: with "does not know" on a normal move nothing is checked, so no note is
 * asked for, and one that is sent is dropped; the reason stays, in the audit row. On a way back that answer checks the request
 * and the second person reads the note, so it is wanted there with every answer. In the form and in the Action.
 */

/** The form of a check without its note, $fields over it. @return array<string, mixed> */
function callsNoNote(array $fields): array
{
    return $fields + array_diff_key(MoveFixtures::checked(['reason' => 'She answered the call']), ['note' => 1]);
}

dataset('the answers that need a note', [
    'a normal move, knows' => [false, 'knows'], 'a normal move, no answer' => [false, 'no_answer'],
    'a way back, knows' => [true, 'knows'], 'a way back, no answer' => [true, 'no_answer'],
    'a way back, does not know' => [true, 'does_not_know'],
]);

it('asks for no note with "does not know" on a normal move, drops one that is sent, and keeps the reason', function (array $note): void {
    AccessFixtures::signIn($this->checker);

    callsPost('check', callsNoNote($note + ['old_number_answer' => 'does_not_know', 'face_matched' => false]))
        ->assertStatus(409)->assertJsonPath('code', 'phone_move_owner_does_not_know');

    $audit = AccessFixtures::audits('phone_move.owner_does_not_know');
    expect($this->move->refresh())->status->toBe('pending')->check_note->toBeNull()->old_number_answer->toBe('does_not_know')
        ->and($audit)->toHaveCount(1)
        ->and($audit[0]->reason)->toBe('She answered the call');
})->with([
    'the note left out' => [[]], 'an empty note' => [['note' => '']],
    'a note' => [['note' => 'She knows nothing about it']], 'a short note' => [['note' => 'No']],
]);

it('keeps the note of a way back with "does not know", and the second person reads it', function (): void {
    callsWayBack();
    AccessFixtures::signIn($this->checker);

    callsPost('check', callsNoNote(['note' => 'They say it is theirs', 'old_number_answer' => 'does_not_know']))->assertStatus(303);

    expect($this->move->refresh())->status->toBe('verified')->face_matched->toBeTrue()->check_note->toBe('They say it is theirs')
        ->old_number_answer->toBe('does_not_know')
        ->and(AccessFixtures::audits('phone_move.checked')[0]->reason)->toBe('She answered the call');
    AccessFixtures::signIn(AccessFixtures::staff(['OPS'], 'Ops Approver'));
    expect(callsPage()['move'])->toMatchArray(['checkNote' => 'They say it is theirs', 'oldNumberAnswer' => 'does_not_know']);
});

it('still wants the reason with "does not know"', function (bool $wayBack): void {
    $wayBack && callsWayBack();
    AccessFixtures::signIn($this->checker);
    $form = array_diff_key(MoveFixtures::checked(['old_number_answer' => 'does_not_know']), ['reason' => 1]);

    $refused = callsPost('check', $form)->assertStatus(422);

    expect(array_keys($refused->json('errors')))->toBe(['reason']);
    callsNothingWritten();
})->with(['a normal move' => [false], 'a way back' => [true]]);

it('wants the note with every answer that checks a request', function (bool $wayBack, string $answer, array $note): void {
    $wayBack && callsWayBack();
    AccessFixtures::signIn($this->checker);

    $refused = callsPost('check', callsNoNote($note + ['old_number_answer' => $answer]))->assertStatus(422);

    expect(array_keys($refused->json('errors')))->toBe(['note']);
    callsNothingWritten();
})->with('the answers that need a note')->with(['the note left out' => [[]], 'a note of 9' => [['note' => 'Nine char']]]);

it('is refused by the Action itself without a note, whatever a form let through', function (bool $wayBack, string $answer, ?string $note): void {
    $wayBack && callsWayBack();

    expect(fn () => app(CheckSupportNumberMove::class)->handle($this->checker, $this->move->id, $note, 'Checked', $answer, true))
        ->toThrow(function (ValidationException $refused): void {
            expect(array_keys($refused->errors()))->toBe(['note']);
        });

    callsNothingWritten();
})->with('the answers that need a note')->with(['none' => [null], '9 characters' => ['Nine char'], 'only spaces' => ['            ']]);

it('names the face and the note together when both are missing', function (bool $wayBack, string $answer): void {
    $wayBack && callsWayBack();

    expect(fn () => app(CheckSupportNumberMove::class)->handle($this->checker, $this->move->id, null, 'Checked', $answer, false))
        ->toThrow(function (ValidationException $refused): void {
            expect(array_keys($refused->errors()))->toEqualCanonicalizing(['face_matched', 'note']);
        });
    AccessFixtures::signIn($this->checker);
    $refused = callsPost('check', ['reason' => 'Checked', 'old_number_answer' => $answer])->assertStatus(422);

    expect(array_keys($refused->json('errors')))->toEqualCanonicalizing(['face_matched', 'note']);
    callsNothingWritten();
})->with('the answers that need a note');
