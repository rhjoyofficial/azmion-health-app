<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Perks\Models\InviteRedemption;
use App\Modules\Perks\Models\LoyaltyStatus;
use App\Modules\Perks\Models\LoyaltyTier;
use App\Modules\Perks\Support\InviteCodes;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\AccountsFlowsFixtures;
use Tests\Support\BookingFixtures;
use Tests\Support\PayFixtures as Pay;
use Tests\Support\PeopleFixtures;
use Tests\Support\PerkFixtures as Perks;

uses(RefreshDatabase::class);

/*
 * What the app shows a patient of the own tokens (plan-WP-14 decisions 7, 8 and 11): facts of this login alone, no consult, no doctor, no
 * rule, no countdown and no friend.
 */

beforeEach(function (): void {
    $this->clock = Pay::boot();
    [$this->user] = BookingFixtures::signedUp();
    $this->mobile = fn (string $method, string $path, array $sent = [], ?User $who = null): TestResponse => PeopleFixtures::api($method, "/api/v1{$path}", $sent,
        [...PeopleFixtures::app($who ?? $this->user), 'Idempotency-Key' => (string) Str::uuid7()]);
});

it('says how many tokens there are, what they are worth, and on which day which part ends', function (): void {
    Perks::tokens($this->user->id, 1000);
    Perks::tokens($this->user->id, 300);
    [$stranger] = BookingFixtures::signedUp();
    $answer = ($this->mobile)('GET', '/me/perks')->assertOk();

    expect($answer->headers->get('Cache-Control'))->toContain('no-store')
        ->and($answer->json('data'))->toMatchArray(['tokens' => 1300, 'worth_taka' => 10, 'tokens_per_taka' => 120, 'waiting' => false])
        ->and(array_sum(array_column($answer->json('data.parts'), 'tokens')))->toBe(1300)
        ->and(array_keys($answer->json('data')))->toBe(['tokens', 'worth_taka', 'tokens_per_taka', 'parts', 'waiting'])
        ->and(($this->mobile)('GET', '/me/perks', who: $stranger)->json('data.tokens'))->toBe(0);
});

it('lists where tokens came from in pages, with a plain word and nothing else', function (): void {
    foreach ([100, 200, 300] as $tokens) {
        Perks::tokens($this->user->id, $tokens);
    }
    $first = ($this->mobile)('GET', '/me/reward-tokens/ledger?limit=2')->assertOk();
    $second = ($this->mobile)('GET', '/me/reward-tokens/ledger?limit=2&cursor='.$first->json('meta.next_cursor'))->assertOk();

    expect(array_column([...$first->json('data'), ...$second->json('data')], 'tokens'))->toBe([300, 200, 100])
        ->and(array_keys($first->json('data.0')))->toBe(['id', 'what', 'tokens', 'day', 'month'])->and($second->json('meta.has_more'))->toBeFalse();
});

it('shows the step without what is missing for the next one', function (): void {
    $tier = LoyaltyTier::factory()->create(['name_en' => 'Silver', 'name_bn' => 'রুপা', 'discount_bp' => 300, 'max_discount_taka' => 50, 'valid_from' => $this->clock->now()->subDay()]);
    LoyaltyStatus::factory()->create(['user_id' => $this->user->id, 'tier_id' => $tier->id]);

    expect(($this->mobile)('GET', '/me/loyalty')->assertOk()->json('data'))
        ->toBe(['loyalty' => ['name_en' => 'Silver', 'name_bn' => 'রুপা', 'percent_bp' => 300, 'most_taka' => 50, 'last_day' => null], 'shop' => null]);
});

describe('invites', function (): void {
    it('makes one code of my own, and takes the code of a friend once', function (): void {
        [$friend] = BookingFixtures::signedUp();
        $mine = ($this->mobile)('GET', '/me/invite-code')->assertOk()->json('data');
        expect($mine)->toBe(['code' => InviteCodes::of($this->user->id)->code, 'friends_counted' => 0, 'tokens' => 0])
            ->and(($this->mobile)('GET', '/me/invite-code')->json('data.code'))->toBe($mine['code']);

        ($this->mobile)('POST', '/invites/redeem', ['invite_code' => ' '.strtolower($mine['code']).' '], $friend)->assertCreated();
        ($this->mobile)('POST', '/invites/redeem', ['invite_code' => $mine['code']], $friend)->assertStatus(409)->assertJsonPath('code', 'invite_taken');
        expect(InviteRedemption::query()->sole()->invitee_user_id)->toBe($friend->id);
    });

    it('refuses a wrong code with words, and slows down whoever guesses', function (): void {
        ($this->mobile)('POST', '/invites/redeem', [])->assertStatus(422);
        ($this->mobile)('POST', '/invites/redeem', ['invite_code' => 'NOBODY99'])->assertStatus(422)->assertJsonPath('code', 'invite_wrong');
        $answers = array_map(fn (int $try): string => (string) ($this->mobile)('POST', '/invites/redeem', ['invite_code' => "NOBODY{$try}"])->json('code'), range(1, 12));
        expect($answers)->toContain('too_many_codes');
    });

    it('is closed by the switch', function (): void {
        Pay::set('invite.enabled', false);
        ($this->mobile)('GET', '/me/invite-code')->assertStatus(409)->assertJsonPath('code', 'invites_paused');
    });

    it('takes a code at sign-up, and makes the account also with a wrong one', function (string $typed, int $taken): void {
        $code = InviteCodes::of($this->user->id)->code;
        [, $ticket] = AccountsFlowsFixtures::signUpTicket();
        $this->postJson('/api/v1/auth/register', AccountsFlowsFixtures::registerBody($ticket, ['invite_code' => str_replace('GOOD', $code, $typed)]))->assertCreated();
        expect(InviteRedemption::query()->count())->toBe($taken);
    })->with(['right' => ['GOOD', 1], 'wrong' => ['NOBODY99', 0], 'empty' => ['', 0]]);
});
