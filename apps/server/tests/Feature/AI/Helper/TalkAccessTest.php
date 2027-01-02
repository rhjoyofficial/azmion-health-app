<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Accounts\Models\CaregiverLink;
use App\Modules\Accounts\Models\FamilyGroup;
use App\Modules\AI\Broadcasting\HelperTalkChannel;
use App\Modules\AI\Models\AiChatSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\BookingFixtures;
use Tests\Support\HelperScene;
use Tests\Support\OfficeFixtures;
use Tests\Support\PeopleFixtures;

uses(RefreshDatabase::class);

/* A talk belongs to the login that wrote it, while it may act for the person (plan-WP-21 decision 21). Everybody else gets the 404 of a number that does not exist. */

beforeEach(function (): void {
    $this->scene = HelperScene::signedUp();
});

/** Every door of one talk, as this login. @return list<int> */
function access21_doors(HelperScene $scene, User $as, string $talkId): array
{
    return [
        $scene->call('GET', "talks/{$talkId}", as: $as)->status(),
        $scene->call('POST', "talks/{$talkId}/messages", ['text' => HelperScene::DANGER, 'clientKey' => (string) Str::uuid7()], $as)->status(),
        $scene->call('POST', "talks/{$talkId}/end", as: $as)->status(),
    ];
}

function access21_hears(User $user, string $talkId): bool
{
    app()->forgetScopedInstances();

    return app(HelperTalkChannel::class)->join($user->refresh(), $talkId);
}

it('is shut for another patient, for the other parent and for a number that does not exist', function (): void {
    $child = BookingFixtures::child($this->scene->person);
    PeopleFixtures::sync($this->scene->person);
    $talkId = $this->scene->open(personId: $child->id);
    [$stranger] = BookingFixtures::signedUp();
    [$mother, $motherPerson] = PeopleFixtures::patient('Salma Khatun', '1992-02-02');
    $group = FamilyGroup::query()->where('holder_user_id', $this->scene->user->id)->sole();
    PeopleFixtures::adult($group, $motherPerson);
    PeopleFixtures::sync($motherPerson);

    expect(access21_doors($this->scene, $stranger, $talkId))->toBe([404, 404, 404])
        ->and($this->scene->call('POST', 'talks', ['person' => $child->id], $mother)->status())->toBe(201)
        ->and(access21_doors($this->scene, $mother, $talkId))->toBe([404, 404, 404])
        ->and(access21_doors($this->scene, $this->scene->user, (string) Str::uuid7()))->toBe([404, 404, 404])
        ->and($this->scene->call('POST', 'talks', ['person' => $child->id], $stranger)->status())->toBe(404)
        ->and([access21_hears($this->scene->user, $talkId), access21_hears($mother, $talkId), access21_hears($stranger, $talkId), access21_hears($stranger, 'x')])->toBe([true, false, false, false])
        ->and(DB::table('danger_sign_checks')->count())->toBe(0);
});

it('needs the leave to act for the person from a caregiver, and closes with the end of the care', function (): void {
    $reads = BookingFixtures::caregiver($this->scene->person, ['bookings', 'consults']);
    $acts = BookingFixtures::caregiver($this->scene->person, ['act_for']);
    $open = fn (User $as) => $this->scene->call('POST', 'talks', ['person' => $this->scene->person->id], $as);

    expect($open($reads)->status())->toBe(404);
    $talkId = $open($acts)->assertCreated()->json('id');
    expect($this->scene->call('GET', "talks/{$talkId}", as: $acts)->status())->toBe(200)->and(access21_doors($this->scene, $this->scene->user, $talkId))->toBe([404, 404, 404])
        ->and(access21_hears($acts, $talkId))->toBeTrue();

    DB::table('access_grants')->where('grantee_id', $acts->id)->update(['revoked_at' => now()]);
    CaregiverLink::query()->where('caregiver_user_id', $acts->id)->update(['status' => 'revoked', 'revoked_at' => now(), 'ended_by' => $acts->id]);
    expect(access21_doors($this->scene, $acts, $talkId))->toBe([404, 404, 404])->and(access21_hears($acts, $talkId))->toBeFalse();
});

it('is shut for the staff and without a login', function (): void {
    $talkId = $this->scene->open();
    auth()->logout();
    $this->flushSession();
    $this->flushHeaders()->getJson("/app/helper/talks/{$talkId}")->assertUnauthorized();
    OfficeFixtures::signIn(OfficeFixtures::office(['ADM']));
    expect($this->flushHeaders()->getJson("/app/helper/talks/{$talkId}")->status())->toBeIn([401, 403, 404]);
});

it('keeps one open talk for each person, and two people apart', function (): void {
    $child = BookingFixtures::child($this->scene->person);
    PeopleFixtures::sync($this->scene->person);
    $own = $this->scene->open();

    expect($this->scene->open())->toBe($own)->and($this->scene->open(personId: $child->id))->not->toBe($own)->and(AiChatSession::query()->count())->toBe(2);
});

it('reads a long talk in pages of fifty', function (): void {
    $talkId = $this->scene->open();
    foreach (range(1, 60) as $n) {
        DB::table('ai_chat_messages')->insert(['session_id' => $talkId, 'role' => 'user', 'body_enc' => encrypt("Line {$n}", false), 'sent_at' => now()->addSeconds($n)]);
    }
    $new = $this->scene->call('GET', "talks/{$talkId}")->json();
    $old = $this->scene->call('GET', "talks/{$talkId}?before={$new['lines'][0]['id']}")->json();

    expect([count($new['lines']), $new['hasMore'], $new['lines'][49]['text']])->toBe([50, true, 'Line 60'])->and([count($old['lines']), $old['hasMore'], $old['lines'][0]['text']])->toBe([10, false, 'Line 1']);
});

it('loses no line when many were written in one moment', function (): void {
    $talkId = $this->scene->open();
    $at = now()->addMinute();
    $ids = array_map(static fn (int $n): string => sprintf('01980000-0000-7000-8000-%012d', $n), range(1, 60));
    foreach (array_reverse($ids) as $id) {
        DB::table('ai_chat_messages')->insert(['id' => $id, 'session_id' => $talkId, 'role' => 'user', 'body_enc' => encrypt('One of many', false), 'sent_at' => $at]);
    }
    $new = $this->scene->call('GET', "talks/{$talkId}")->json();
    $old = $this->scene->call('GET', "talks/{$talkId}?before={$new['lines'][0]['id']}")->json();

    expect($new['hasMore'])->toBeTrue()->and($old['hasMore'])->toBeFalse()
        ->and([...array_column($old['lines'], 'id'), ...array_column($new['lines'], 'id')])->toBe($ids);
});
