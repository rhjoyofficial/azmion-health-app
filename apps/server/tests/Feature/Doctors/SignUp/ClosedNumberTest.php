<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\Support\ApplyFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\SignUpFixtures;

/*
 * The number of a closed doctor account at the public sign-up (plan-WP-11, Proof, ConsoleSignUpTest: "a number with a locked
 * or closed one"): the answers of a free number, but no code and no ticket.
 */

beforeEach(function (): void {
    $this->clock = ApplyFixtures::boot();
});

it('answers for a doctor account of any status as for a free number, and sends no code', function (?string $status): void {
    $phone = FlowsFixtures::phone();
    if ($status !== null) {
        User::factory()->kind('doctor')->withPhone($phone)->create(['status' => $status, 'closed_at' => $status === 'closed' ? now() : null]);
    }

    SignUpFixtures::sendCode($phone)->assertStatus(303)->assertRedirect('/console/sign-up');
    $page = ApplyFixtures::props('/console/sign-up', 'console/sign-up/start');
    SignUpFixtures::verify($phone, '000000')->assertStatus(303)->assertRedirect('/console/sign-up');

    expect($page['step'])->toBe('code')->and($page['problem'])->toBeNull()
        ->and(session('auth_problem')['code'])->toBe('code_invalid')
        ->and(FlowsFixtures::code($phone) !== null)->toBe($status === null)
        ->and(DB::table('auth_tickets')->where('kind', 'sign_up')->count())->toBe(0);
})->with(['a free number' => null, 'active' => 'active', 'locked' => 'locked', 'closed' => 'closed']);
