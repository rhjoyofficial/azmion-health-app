<?php

declare(strict_types=1);

use App\Core\Auth\Contracts\StepUpGate;
use App\Core\Notify\Models\Notification;
use App\Modules\Accounts\Actions\DataRights\PlaceLegalHold;
use App\Modules\Accounts\Actions\DataRights\ReleaseLegalHold;
use App\Modules\Accounts\Models\LegalHold;
use App\Modules\Calls\Models\Consult;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;
use Tests\Support\AdminPagesContract;
use Tests\Support\PeopleFixtures;
use Tests\Support\RightsFixtures;

/*
 * plan-WP-08 decision 34 after review RW8D1 (L5 and two guards): a release says when another hold still stands on the same
 * person, on the list and in the notice, and both hold Actions ask for the step-up themselves, behind the route's own.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    $this->admin = AccessFixtures::staff(['ADM'], 'Admin One');
    DB::table('users')->where('id', $this->admin->id)->update(['locale' => 'en']);
});

it('says on the list and in the notice that another hold on the same person remains', function (string $second): void {
    $consult = Consult::factory()->create();
    [, $free] = PeopleFixtures::patient('Free One');
    $by = ['placed_by' => $this->admin->id];
    $first = LegalHold::factory()->create(['person_id' => $consult->person_id, ...$by]);
    $other = $second === 'person' ? LegalHold::factory()->create(['person_id' => $consult->person_id, ...$by]) : LegalHold::factory()->onConsult($consult->id)->create($by);
    $alone = LegalHold::factory()->create(['person_id' => $free->id, ...$by]);
    $list = function (): array {
        RightsFixtures::panel($this->admin->refresh(), stepUp: true);
        [$component, $props] = PeopleFixtures::page('/admin/legal-holds');
        expect(AdminPagesContract::mismatches($component, $props))->toBe([]);

        return array_column($props['holds']['data'], 'otherHoldRemains', 'holdId');
    };
    $release = fn (LegalHold $hold) => PeopleFixtures::form('delete', "/admin/legal-holds/{$hold->id}", ['reason' => 'The court lifted the order'], '/admin/legal-holds')->assertSessionHasNoErrors();

    $before = $list();
    $release($first);
    $release($alone);
    $between = $list();
    $release($other);
    $after = $list();

    expect($before)->toEqual([$first->id => true, $other->id => true, $alone->id => false])
        ->and($between)->toEqual([$first->id => true, $other->id => false, $alone->id => false])
        ->and($after)->toEqual([$first->id => false, $other->id => false, $alone->id => false]);
    $notices = Notification::query()->where('user_id', $this->admin->id)->orderBy('id')->get();
    expect($notices->pluck('template_key')->all())->toBe(['accounts.legal_hold_released_other_remains', 'accounts.legal_hold_released', 'accounts.legal_hold_released'])
        ->and($notices[0]->body_enc)->toContain('Another legal hold on the same person is still in force.')
        ->and($notices[0]->body_enc)->toContain('The court lifted the order')
        ->and($notices[0]->body_enc)->toContain($first->id);
})->with(['person', 'consult']);

it('asks for a fresh step-up inside the Action too', function (): void {
    [, $person] = PeopleFixtures::patient();
    $hold = LegalHold::factory()->create(['person_id' => $person->id, 'placed_by' => $this->admin->id]);
    $gate = new class implements StepUpGate
    {
        public bool $fresh = false;

        public function isFresh(): bool
        {
            return $this->fresh;
        }
    };
    app()->instance(StepUpGate::class, $gate);
    $place = fn () => app(PlaceLegalHold::class)->handle($this->admin, 'person', $person->id, 'Court order 12 of 2027, Barguna');
    $release = fn () => app(ReleaseLegalHold::class)->handle($this->admin, $hold->id, 'The court lifted the order');

    $refused = [AccessFixtures::problem($place), AccessFixtures::problem($release)];
    $kept = [LegalHold::query()->count(), $hold->refresh()->released_at];
    $gate->fresh = true;
    $place();
    $release();

    expect($refused)->toBe(['step_up_required', 'step_up_required'])
        ->and($kept)->toBe([1, null])
        ->and(LegalHold::query()->count())->toBe(2)
        ->and($hold->refresh()->released_at)->not->toBeNull();
});
