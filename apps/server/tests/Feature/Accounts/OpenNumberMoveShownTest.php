<?php

declare(strict_types=1);

use App\Core\Notify\Models\Notification;
use App\Core\Ui\Words;
use App\Models\User;
use App\Modules\Accounts\Models\PhoneChangeRequest;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Support\Actions\Notices\NoticeAddresses;
use Database\Seeders\Core\NotificationTemplateSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;
use Tests\Support\AccountsFlowsFixtures;
use Tests\Support\AuthPagesContract;
use Tests\Support\ContentFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\MoveFixtures;
use Tests\Support\PeopleFixtures;

/*
 * Finding 62 of the walk of WP-26: the notice says press "This was not me", and no page of the app had that button. The security page shows
 * the open request of the own login, to which number by its last three digits, and where to stop it. Nobody else sees that there is one.
 */

beforeEach(function (): void {
    $this->withoutVite();
    $this->clock = AccessFixtures::boot();
});

afterEach(function (): void {
    ContentFixtures::removeObjects();
});

/** What the security page of this login says of an open request. */
function w26nShown(User $user, string $url = '/app/settings/security'): ?array
{
    PeopleFixtures::web($user);
    // The helper takes `problem` off every page as a shared prop.
    [$component, $props] = PeopleFixtures::page($url);
    expect($component)->toBe('patient/settings/security')->and(AuthPagesContract::mismatches('SecurityPageProps', $props + ['problem' => null]))->toBe([])
        ->and(array_key_exists('numberMove', $props))->toBeTrue();

    return $props['numberMove'];
}

it('shows the owner the open request, and the press stops it', function (string $status): void {
    [$user] = PeopleFixtures::patient();
    $request = MoveFixtures::request($user, '+8801912345678', hoursAgo: 2);
    if ($status === 'verified') {
        MoveFixtures::check(AccessFixtures::staff(['OPS'], 'Ops One'), $request->id);
    }
    $shown = w26nShown($user);

    expect($request->refresh()->status)->toBe($status)
        ->and($shown)->toBe(['newPhoneLast3' => '678', 'askedAt' => $request->created_at->toIso8601ZuluString(), 'objectUrl' => "/app/phone-moves/{$request->id}/object"]);

    PeopleFixtures::form('post', $shown['objectUrl'], [], '/app/settings/security')->assertStatus(303)->assertRedirect('/app/settings/security');

    expect($request->refresh()->status)->toBe('rejected')->and(w26nShown($user))->toBeNull();
})->with(['pending', 'verified']);

it('shows nothing once the request is closed, and nothing of a change the owner made with two codes', function (): void {
    [$user] = PeopleFixtures::patient();
    $request = MoveFixtures::request($user);
    DB::table('phone_change_requests')->where('id', $request->id)->update(['status' => 'rejected', 'refused_at' => $this->clock->now(), 'new_phone_enc' => null]);
    PhoneChangeRequest::factory()->create(['user_id' => $user->id, 'status' => 'pending']);

    expect(w26nShown($user))->toBeNull();
});

it('tells a caregiver, a manager of the family and a stranger nothing', function (): void {
    [$owner, $person] = PeopleFixtures::patient();
    $group = PeopleFixtures::group($person);
    [$manager, $other] = PeopleFixtures::patient('Karim Mia');
    PeopleFixtures::adult($group, $other);
    [$stranger] = PeopleFixtures::patient('Jamila Khatun');
    MoveFixtures::request($owner);

    expect(w26nShown($manager))->toBeNull()->and(w26nShown($stranger))->toBeNull()->and(w26nShown($owner))->not->toBeNull();
});

it('has nothing of it on the security page of the staff', function (): void {
    $staff = AccessFixtures::staff(['OPS'], 'Ops One');
    $this->actingAs($staff)->withSession(FlowsFixtures::webSession($staff, Surface::Admin));
    [, $props] = PeopleFixtures::page('/admin/settings/security');

    expect($props['numberMove'] ?? null)->toBeNull();
});

it('leads from the notice to the button, also while a new text waits for a yes', function (): void {
    [$user] = PeopleFixtures::patient();
    MoveFixtures::request($user);
    $notice = Notification::query()->where('user_id', $user->id)->where('template_key', 'accounts.phone_move_requested')->sole();
    $address = app(NoticeAddresses::class)->of('app', [$notice])[$notice->id] ?? null;
    AccountsFlowsFixtures::publishNewVersion();
    $user->forceFill(['consent_check_due' => true])->save();

    expect($address)->toBeString()->and(w26nShown($user, (string) $address))->not->toBeNull();
});

it('names the page and the button in the notice by the words they have', function (string $locale): void {
    $text = DB::table('notification_templates')->where(['key' => 'accounts.phone_move_requested', 'channel' => 'in_app', 'locale' => $locale, 'status' => 'published'])->sole();

    app()->setLocale($locale);
    expect($text->body)->toContain('"'.Words::get('accounts.number_move.confirm').'"')->toContain(Words::get('auth.security.title'));
    // A second run changes nothing, and a text that somebody wrote since stays.
    $this->seed(NotificationTemplateSeeder::class);
    expect(DB::table('notification_templates')->where(['key' => $text->key, 'channel' => 'in_app', 'locale' => $locale, 'status' => 'published'])->sole()->id)->toBe($text->id);
})->with(['bn', 'en']);
