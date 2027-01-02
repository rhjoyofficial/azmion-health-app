<?php

declare(strict_types=1);

use App\Core\Notify\Models\Notification;
use App\Models\User;
use App\Modules\Accounts\Models\AccountInvitation;
use App\Modules\Accounts\Support\InvitationTexts;
use App\Modules\Support\Actions\Notices\NoticeAddresses;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;
use Tests\Support\AuthPagesContract;
use Tests\Support\PeopleFixtures;

/*
 * Finding 59 of the walk of WP-26: whoever was invited signed in and saw it nowhere. The home page says that invitations wait and leads to
 * them. Not who sent one, or about whom: a wrong number must learn nothing before it says yes (plan-WP-08 decision 14).
 */

beforeEach(function (): void {
    $this->withoutVite();
    $this->clock = AccessFixtures::boot();
});

/** @return list<array<string, mixed>> the lines about invitations on the home page of this login */
function w26nWaits(User $user): array
{
    PeopleFixtures::web($user);
    [$component, $props] = PeopleFixtures::page('/app');
    expect($component)->toBe('patient/home')->and(AuthPagesContract::mismatches('PatientHomePageProps', $props))->toBe([])->and($props['waits']['isRead'])->toBeTrue();

    return array_values(array_filter($props['waits']['data'], fn (array $line): bool => $line['key'] === 'invitation'));
}

it('says that invitations wait, how many, and where; not from whom', function (): void {
    [$user] = PeopleFixtures::patient();
    $sender = User::factory()->create();
    $to = ['phone_hash' => $user->phone_hash, 'invited_by' => $sender->id];
    expect(w26nWaits($user))->toBe([]);
    AccountInvitation::factory()->create($to);
    AccountInvitation::factory()->caregiver()->create($to);
    AccountInvitation::factory()->create(['invited_by' => $sender->id]);
    $seen = DB::table('access_logs')->count();

    expect(w26nWaits($user))->toBe([['key' => 'invitation', 'count' => 2, 'taka' => null, 'at' => null, 'title' => null, 'url' => '/app/invitations']])
        ->and(PeopleFixtures::page('/app/invitations')[1]['invitations'])->toHaveCount(2)
        ->and(DB::table('access_logs')->count())->toBe($seen);
});

it('says nothing of an invitation that is answered, too old, or from an account that is locked', function (array $gone): void {
    [$user] = PeopleFixtures::patient();
    $sender = User::factory()->create(['status' => $gone['sender'] ?? 'active']);
    AccountInvitation::factory()->create(['phone_hash' => $user->phone_hash, 'invited_by' => $sender->id, ...array_diff_key($gone, ['sender' => 0])]);

    expect(w26nWaits($user))->toBe([]);
})->with([
    'declined' => [['status' => 'declined', 'responded_at' => '2027-01-01 00:00:00+00']],
    'too old' => [['created_at' => '2026-11-01 00:00:00+00', 'expires_at' => '2026-11-08 00:00:00+00']],
    'sender locked' => [['sender' => 'locked']],
]);

it('stands there for the login on the page of a child too, as its notices do', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    $child = PeopleFixtures::dependant(PeopleFixtures::group($person));
    AccountInvitation::factory()->create(['phone_hash' => $user->phone_hash, 'invited_by' => User::factory()->create()->id]);
    PeopleFixtures::web($user);
    PeopleFixtures::form('post', "/app/people/{$child->id}/pick", [], '/app')->assertRedirect();

    expect(array_column(PeopleFixtures::page('/app')[1]['waits']['data'], 'key'))->toContain('invitation');
});

it('leads from the notice of an invitation to the page that holds it', function (): void {
    [$sender] = PeopleFixtures::patient();
    [$invited] = PeopleFixtures::patient('Karim Mia');
    $row = AccountInvitation::factory()->create(['phone_hash' => $invited->phone_hash, 'invited_by' => $sender->id]);

    app(InvitationTexts::class)->sendAfterCommit($row->id, (string) $invited->phone_enc, (string) $invited->phone_hash);
    $notice = Notification::query()->where('user_id', $invited->id)->where('template_key', InvitationTexts::KEY)->sole();

    expect(app(NoticeAddresses::class)->of('app', [$notice])[$notice->id] ?? null)->toBe('/app/invitations');
});
