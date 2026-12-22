<?php

declare(strict_types=1);

use App\Modules\Accounts\Actions\ConfirmPhoneChange;
use App\Modules\Accounts\Actions\FreezeFromLink;
use App\Modules\Accounts\Actions\StartPhoneChange;
use App\Modules\Accounts\Models\PhoneChangeRequest;
use App\Modules\Foundation\Actions\IssueTicket;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Foundation\Support\CodeProblem;
use App\Modules\Foundation\Support\TicketKind;
use Tests\Support\AccessFixtures;
use Tests\Support\AccountsFlowsFixtures;
use Tests\Support\ContentFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\MoveFixtures;
use Tests\Support\PeopleFixtures;

/*
 * Review RW8D2, M-7 and L-2: whatever settles the number of an account closes the support requests that still wait for it,
 * each with its own audit row. One left open held the one place of its account, and an honest request later went unheard.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    $this->checker = AccessFixtures::staff(['OPS'], 'Ops Checker');
    [$this->user] = PeopleFixtures::patient();
});

afterEach(function (): void {
    ContentFixtures::removeObjects();
});

/** The request is closed as $note says, without the new number, and its own audit row says so. */
function closingSeen(PhoneChangeRequest $move, string $note): void
{
    $move->refresh();
    $rows = collect(AccessFixtures::audits('phone_change.cancelled'))->where('subject_id', $move->id);
    expect([$move->status, $move->check_note, $move->new_phone_enc])->toBe(['rejected', $note, null])
        ->and($rows)->toHaveCount(1);
}

it('closes a support request when the owner starts a move with both codes (P12)', function (bool $checked): void {
    $move = MoveFixtures::request($this->user);
    if ($checked) {
        MoveFixtures::check($this->checker, $move->id);
    }

    $first = app(StartPhoneChange::class)->handle($this->user->refresh(), Surface::PatientWeb, FlowsFixtures::phone(), 'en');
    closingSeen($move, 'replaced by a new request');

    // An older move with both codes is closed the same way, by the next one.
    $this->clock->advance('2 minutes');
    app(StartPhoneChange::class)->handle($this->user, Surface::PatientWeb, FlowsFixtures::phone(), 'en');
    closingSeen(PhoneChangeRequest::query()->findOrFail($first['requestId']), 'replaced by a new request');
})->with(['waiting' => [false], 'checked' => [true]]);

it('closes a support request that was opened while the owner moved the number, so a later one is heard (P6)', function (): void {
    $old = (string) $this->user->phone_enc;
    $third = FlowsFixtures::phone();
    $started = app(StartPhoneChange::class)->handle($this->user, Surface::PatientApp, $third, 'en');
    $codes = [AccountsFlowsFixtures::codeFor($old), AccountsFlowsFixtures::codeFor($third)];
    $move = MoveFixtures::request($this->user);

    app(ConfirmPhoneChange::class)->handle($this->user->refresh(), Surface::PatientApp, $started['ticket'], $started['requestId'], $codes[0], $codes[1], null);

    expect($this->user->refresh()->phone_enc)->toBe($third)
        ->and(PhoneChangeRequest::query()->findOrFail($started['requestId'])->status)->toBe('completed');
    closingSeen($move, 'the owner moved the number with both codes');

    $this->clock->advance('2 minutes');
    MoveFixtures::submit('api', MoveFixtures::ticket(FlowsFixtures::phone()), MoveFixtures::form($this->user))->assertStatus(202);
    expect(PhoneChangeRequest::query()->where('user_id', $this->user->id)->where('method', 'support_check')->where('status', 'pending')->count())->toBe(1);
});

it('leaves a support request open when the codes of the other move are wrong', function (): void {
    $old = (string) $this->user->phone_enc;
    $started = app(StartPhoneChange::class)->handle($this->user, Surface::PatientApp, FlowsFixtures::phone(), 'en');
    $right = (string) AccountsFlowsFixtures::codeFor($old);
    $move = MoveFixtures::request($this->user);

    expect(fn () => app(ConfirmPhoneChange::class)->handle($this->user->refresh(), Surface::PatientApp,
        $started['ticket'], $started['requestId'], $right, '000000', null))->toThrow(CodeProblem::class, 'code_invalid')
        ->and($move->refresh()->status)->toBe('pending');
});

it('closes every open request of both kinds with the freeze link', function (): void {
    $started = app(StartPhoneChange::class)->handle($this->user, Surface::PatientApp, FlowsFixtures::phone(), 'en');
    $move = MoveFixtures::request($this->user);
    $link = app(IssueTicket::class)->handle(TicketKind::Freeze, Surface::PatientWeb, (string) $this->user->phone_hash, 'patient', $this->user->id)->ticket;

    app(FreezeFromLink::class)->handle($link);

    closingSeen($move, 'the account was frozen from the owner link');
    closingSeen(PhoneChangeRequest::query()->findOrFail($started['requestId']), 'the account was frozen from the owner link');
});
