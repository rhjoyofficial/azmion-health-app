<?php

declare(strict_types=1);

use App\Modules\Accounts\Actions\Consent\DeletionOfWithdrawal;
use App\Modules\Accounts\Actions\DataRights\AcceptDeletion;
use App\Modules\Accounts\Actions\DataRights\EraseAccount;
use App\Modules\Accounts\Actions\DataRights\EraseDependant;
use App\Modules\Accounts\Actions\DataRights\KeepAccount;
use App\Modules\Accounts\Actions\DataRights\KeepDependant;
use App\Modules\Accounts\Actions\DataRights\RunDeletion;
use App\Modules\Accounts\Actions\DataRights\UndoDeletionAccept;
use App\Modules\Accounts\Actions\Moves\AcceptOwnAccountMove;
use App\Modules\Accounts\Actions\Moves\StartOwnAccountMove;
use App\Modules\Accounts\Jobs\DeleteErasedFilesJob;
use App\Modules\Accounts\Jobs\EraseDuePersonJob;
use App\Modules\Accounts\Jobs\OwnAccountAgeJob;
use App\Modules\Accounts\Jobs\RunDueDeletionsJob;
use App\Modules\Accounts\Jobs\SendDeletionNoticeJob;
use App\Modules\Accounts\Models\DataRightsRequest;
use App\Modules\Accounts\Models\Person;
use App\Modules\Foundation\SignIn\Surface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\AccessFixtures;
use Tests\Support\DeletionFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\RightsFixtures;

/*
 * plan-WP-08 group F, part F0: until F1, F2 and F3 fill their classes, every one of them refuses and writes nothing.
 * Whoever fills a class takes ITS lines out of this file in the same step; the file is gone when the last part is merged.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
});

/** What a deletion could change, counted. @return array<string, mixed> */
function dnbState(): array
{
    return [
        'requests' => DB::table('data_rights_requests')->orderBy('id')->get(['id', 'status', 'erase_after', 'closed_at'])->toJson(),
        'logins' => DB::table('users')->orderBy('id')->get(['id', 'status', 'closed_at'])->toJson(),
        'people' => DB::table('persons')->orderBy('id')->get(['id', 'user_id', 'display_name', 'deleted_at', 'erased_at'])->toJson(),
        'log' => DB::table('deletion_logs')->count(),
        'invitations' => DB::table('account_invitations')->count(),
    ];
}

it('refuses in every Action and one-person job of the part that is not built', function (string $class, array $arguments): void {
    [$holder, , , $child] = RightsFixtures::family();
    $request = DeletionFixtures::off($child, $holder);
    $before = dnbState();
    $values = array_map(fn (string $name): mixed => match ($name) {
        'user' => $holder,
        'request' => $request,
        'id' => $request->id,
        'person' => $child->id,
        'surface' => Surface::PatientWeb,
        'list' => [],
        default => $name,
    }, $arguments);

    expect(fn () => app($class)->handle(...$values))->toThrow(LogicException::class, 'is not built yet')
        ->and(dnbState())->toBe($before);
})->with([
    'F1 accept' => [AcceptDeletion::class, ['user', 'id', '678']],
    'F1 undo' => [UndoDeletionAccept::class, ['user', 'id', 'A wrong accept']],
    'F1 keep the account' => [KeepAccount::class, ['surface', 'ticket', 'list', 'list', 'bn']],
    'F1 keep a dependant' => [KeepDependant::class, ['user', 'id']],
    'F2 run' => [RunDeletion::class, ['id']],
    'F2 erase an account' => [EraseAccount::class, ['request']],
    'F2 erase a dependant' => [EraseDependant::class, ['request']],
    'F3 start the move' => [StartOwnAccountMove::class, ['user', 'person', '01712345678']],
    'F3 accept the move' => [AcceptOwnAccountMove::class, ['user', 'id', 'list', 'list', 'bn']],
]);

it('refuses in the consent part, for open and for cancel', function (): void {
    [$holder, , , $child] = RightsFixtures::family();

    expect(fn () => (new DeletionOfWithdrawal)->open($holder, $child->id))->toThrow(LogicException::class, 'is not built yet')
        ->and(fn () => (new DeletionOfWithdrawal)->cancel($holder, $child->id))->toThrow(LogicException::class, 'is not built yet')
        ->and(DataRightsRequest::query()->count())->toBe(0);
});

it('refuses in the jobs of one request and of the files', function (): void {
    foreach ([new SendDeletionNoticeJob('x'), new EraseDuePersonJob('x'), new DeleteErasedFilesJob([], 'x', 'y')] as $job) {
        expect(fn () => app()->call([$job, 'handle']))->toThrow(LogicException::class, 'is not built yet');
    }
});

it('does nothing in the two scheduled jobs, also when a date has passed', function (): void {
    [$holder, , , $child] = RightsFixtures::family();
    DeletionFixtures::off($child, $holder);
    $this->clock->advance('90 days');
    $before = dnbState();
    Queue::fake();

    app()->call([new RunDueDeletionsJob, 'handle']);
    app()->call([new OwnAccountAgeJob, 'handle']);

    expect(dnbState())->toBe($before);
    Queue::assertNothingPushed();
});

it('sends every visit of the keep page back to sign-in, with a ticket that stands at the gate too', function (): void {
    $user = FlowsFixtures::patient();
    DeletionFixtures::off(Person::query()->where('user_id', $user->id)->firstOrFail());
    FlowsFixtures::webSignIn($user->refresh(), 'app')->assertRedirect('/app/sign-in/gates/keep-account');
    $before = dnbState();

    $this->get('/app/sign-in/gates/keep-account')->assertRedirect('/app/sign-in');
    $this->post('/app/sign-in/gates/keep-account', ['choice' => 'keep'])->assertRedirect('/app/sign-in');

    $this->assertGuest();
    expect(dnbState())->toBe($before);
});

it('takes no ticket at the gate of the app', function (): void {
    $user = FlowsFixtures::patient();
    DeletionFixtures::off(Person::query()->where('user_id', $user->id)->firstOrFail());
    $ticket = FlowsFixtures::apiSignIn($user->refresh())->json('ticket');

    $this->postJson('/api/v1/auth/gates/keep-account', ['ticket' => $ticket, 'choice' => 'keep'])->assertStatus(422)->assertJsonPath('code', 'ticket_invalid');
});

it('answers 404 on the signed-in routes that lead to a part not built', function (): void {
    [$holder, , , $child] = RightsFixtures::family();
    $request = DeletionFixtures::off($child, $holder);
    $other = PeopleFixtures::dependant(PeopleFixtures::group(PeopleFixtures::patient('Other')[1]));
    $before = dnbState();
    PeopleFixtures::web($holder, stepUp: true);

    $this->post("/app/data-requests/{$request->id}/keep")->assertNotFound();
    $this->get("/app/people/{$other->id}/own-account")->assertNotFound();
    expect(dnbState())->toBe($before);
});

it('answers 404 to an admin who accepts or takes back, and 403 to operations', function (string $step): void {
    [$holder, , , $child] = RightsFixtures::family();
    $request = DeletionFixtures::asked($child, $holder);
    [$admin, $operations] = [AccessFixtures::staff(['ADM'], 'Admin'), AccessFixtures::staff(['OPS'], 'Operations')];
    $before = dnbState();

    RightsFixtures::panel($admin, stepUp: true);
    $this->post("/admin/data-requests/{$request->id}/{$step}", ['typed' => '678', 'reason' => 'A wrong accept'])->assertNotFound();
    app('auth')->forgetGuards();
    RightsFixtures::panel($operations, stepUp: true);
    $this->post("/admin/data-requests/{$request->id}/{$step}", ['typed' => '678', 'reason' => 'A wrong accept'])->assertForbidden();

    expect(dnbState())->toBe($before);
})->with(['accept-deletion', 'undo-accept']);
