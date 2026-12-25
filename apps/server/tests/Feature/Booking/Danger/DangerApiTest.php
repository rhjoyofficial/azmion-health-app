<?php

declare(strict_types=1);

use App\Core\RuleSets\RuleSetKind;
use App\Modules\Booking\Models\DangerSignCheck;
use App\Modules\Foundation\Models\DeviceSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\BookingFixtures;
use Tests\Support\BookingPagesContract;
use Tests\Support\FlowsFixtures;
use Tests\Support\OpenApiAnswer;
use Tests\Support\PeopleFixtures;
use Tests\Support\RuleSetFixtures;

uses(RefreshDatabase::class);

/*
 * The danger check of the app and of a guest, and the public numbers (plan-WP-12 decisions 7, 9 and 11). Whatever the answer is,
 * also a refusal, it brings 999 and the helplines.
 */

beforeEach(function (): void {
    $this->clock = FlowsFixtures::boot();
    BookingFixtures::shop();
    RuleSetFixtures::activeSet(RuleSetKind::Helplines);
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->sign = RuleSetFixtures::activeEntryId(RuleSetKind::DangerSigns);
    $this->version = RuleSetFixtures::currentActiveSet(RuleSetKind::DangerSigns);
});

/** @param  array<string, mixed>  $data */
function wp12a_a_ask(array $data = [], array $headers = []): TestResponse
{
    $answer = PeopleFixtures::api('post', '/api/v1/danger-checks', ['version' => test()->version, 'signs' => [], ...$data], $headers);
    OpenApiAnswer::assertMatches('/danger-checks', 'post', $answer);

    return $answer;
}

/** @return array<string, mixed> */
function wp12a_a_data(TestResponse $answer): array
{
    $data = $answer->assertOk()->json('data');
    expect(BookingPagesContract::typeMismatches('ApiDangerAnswer', $data))->toBe([]);

    return $data;
}

describe('a guest', function (): void {
    it('is judged and never stored', function (): void {
        expect(wp12a_a_data(wp12a_a_ask()))->toBe(['result' => 'clear', 'check_id' => null, 'valid_until' => null, 'help' => null]);

        $danger = wp12a_a_data(wp12a_a_ask(['signs' => [$this->sign]]));
        expect([$danger['result'], $danger['check_id'], $danger['valid_until'], $danger['help']['number']])->toBe(['emergency', null, null, '999'])
            ->and($danger['help']['helplines'][0])->toHaveKeys(['name_bn', 'name_en', 'number', 'available'])->not->toHaveKey('id')
            ->and($danger['help']['hospitals'])->toBe([])
            ->and(DangerSignCheck::query()->count())->toBe(0)
            ->and(DB::table('audit_logs')->where('action', 'like', 'danger_check.%')->count())->toBe(0);
    });

    it('gets the hospitals of the place they name', function (): void {
        RuleSetFixtures::activeSet(RuleSetKind::Hospitals, [['upazila_id' => $this->person->upazila_id, 'name_en' => 'Near']]);
        $danger = wp12a_a_data(wp12a_a_ask(['signs' => [$this->sign], 'upazila' => $this->person->upazila_id]));

        expect(array_column($danger['help']['hospitals'], 'name_en'))->toBe(['Near']);
    });

    it('cannot name a person: that needs a sign-in', function (): void {
        wp12a_a_ask(['person_id' => $this->person->id])->assertStatus(401);
        expect(DangerSignCheck::query()->count())->toBe(0);
    });

    it('is told of the new list when theirs was replaced, and gets help at once for a sign of the older one', function (): void {
        $new = RuleSetFixtures::activeSet(RuleSetKind::DangerSigns, [['label_en' => 'New question']]);

        $again = wp12a_a_ask()->assertStatus(409);
        expect($again->json('code'))->toBe('danger_list_changed')
            ->and($again->json('danger_list.version'))->toBe($new)
            ->and($again->json('danger_list.signs.0'))->toBe(['id' => RuleSetFixtures::activeEntryId(RuleSetKind::DangerSigns), 'label_bn' => 'শ্বাস নিতে কষ্ট', 'label_en' => 'New question'])
            ->and($again->json('help.number'))->toBe('999')
            ->and(wp12a_a_data(wp12a_a_ask(['signs' => [$this->sign]]))['result'])->toBe('emergency');
    });
});

describe('signed in', function (): void {
    it('stores the answer for the own person and gives the id a booking needs', function (): void {
        $clear = wp12a_a_data(wp12a_a_ask([], PeopleFixtures::app($this->user)));
        $check = DangerSignCheck::query()->sole();

        expect($clear)->toBe(['result' => 'clear', 'check_id' => $check->id, 'valid_until' => '2027-01-15T06:30:00Z', 'help' => null])
            ->and([$check->person_id, $check->checked_by_user_id])->toBe([$this->person->id, $this->user->id]);
    });

    it('keeps a ticked sign, gives no id for it, and shows the hospitals of the home', function (): void {
        RuleSetFixtures::activeSet(RuleSetKind::Hospitals, [['upazila_id' => $this->person->upazila_id, 'name_en' => 'Near home']]);
        $danger = wp12a_a_data(wp12a_a_ask(['signs' => [$this->sign]], PeopleFixtures::app($this->user)));

        expect([$danger['result'], $danger['check_id'], $danger['valid_until']])->toBe(['emergency', null, null])
            ->and(array_column($danger['help']['hospitals'], 'name_en'))->toBe(['Near home'])
            ->and(DangerSignCheck::query()->sole()->outcome)->toBe('emergency_shown');
    });

    it('answers for a child, and tells a caregiver without the right to act nothing about the home', function (): void {
        RuleSetFixtures::activeSet(RuleSetKind::Hospitals, [['upazila_id' => $this->person->upazila_id]]);
        $child = BookingFixtures::child($this->person);
        PeopleFixtures::sync($this->person);
        wp12a_a_data(wp12a_a_ask(['person_id' => strtoupper($child->id)], PeopleFixtures::app($this->user)));
        expect(DangerSignCheck::query()->sole()->person_id)->toBe($child->id);

        $helper = PeopleFixtures::app(BookingFixtures::caregiver($this->person, ['bookings']));
        $danger = wp12a_a_data(wp12a_a_ask(['person_id' => $this->person->id, 'signs' => [$this->sign]], $helper));
        expect([$danger['result'], $danger['help']['number'], $danger['help']['hospitals']])->toBe(['emergency', '999', []]);
    });

    it('answers one and the same 404 for everybody they may not book for, with help in it', function (): void {
        [$stranger] = PeopleFixtures::patient('Nobody To Them');
        $head = PeopleFixtures::app($stranger);
        $no = function (string $id) use ($head): array {
            $answer = wp12a_a_ask(['person_id' => $id, 'signs' => [$this->sign]], $head);

            return [$answer->status(), preg_replace('/"request_id":"[^"]*"/', '', (string) $answer->getContent()), $answer->json('help.number')];
        };

        expect($no($this->person->id))->toBe($no((string) Str::uuid7()))
            ->and($no($this->person->id)[0])->toBe(404)
            ->and($no($this->person->id)[2])->toBe('999')
            ->and(DangerSignCheck::query()->count())->toBe(0);
    });

    it('asks the same of the token as every signed-in address, and a refusal still brings help', function (Closure $broken, int $status, string $code): void {
        $head = $broken();
        $answer = wp12a_a_ask(['signs' => [$this->sign]], $head)->assertStatus($status);

        expect($answer->json('code'))->toBe($code)
            ->and($answer->json('help.number'))->toBe('999')
            ->and(DangerSignCheck::query()->count())->toBe(0);
    })->with([
        'a token nobody knows' => [fn (): array => ['Authorization' => 'Bearer 1|nothing'], 401, 'token_revoked'],
        'a session that was ended' => [function (): array {
            $head = PeopleFixtures::app(test()->user);
            DeviceSession::query()->where('user_id', test()->user->id)->update(['revoked_at' => now()]);

            return $head;
        }, 401, 'token_revoked'],
        'a locked login' => [function (): array {
            $head = PeopleFixtures::app(test()->user);
            DB::table('users')->where('id', test()->user->id)->update(['status' => 'locked']);

            return $head;
        }, 423, 'account_locked'],
    ]);
});

it('brings help with every refusal', function (Closure $ask, int $status): void {
    $answer = $ask();
    $answer->assertStatus($status);

    expect($answer->headers->get('Content-Type'))->toStartWith('application/problem+json')
        ->and($answer->json('help.number'))->toBe('999')
        ->and($answer->json('help.helplines.0.number'))->toBe('999')
        ->and(BookingPagesContract::typeMismatches('ApiEmergencyHelp', $answer->json('help')))->toBe([])
        ->and($answer->headers->get('Cache-Control'))->toContain('no-store');
})->with([
    'no list named' => [fn (): TestResponse => wp12a_a_ask(['version' => null]), 422],
    'too many answers' => [function (): TestResponse {
        foreach (range(1, 60) as $try) {
            wp12a_a_ask();
        }

        return wp12a_a_ask(['signs' => [test()->sign]]);
    }, 429],
]);

it('says in the 409 that there is no list, when none is published', function (): void {
    DB::table('rule_sets')->where(['kind' => RuleSetKind::DangerSigns->value, 'status' => 'active'])->update(['status' => 'retired']);
    $answer = wp12a_a_ask()->assertStatus(409);

    expect($answer->json())->toHaveKey('danger_list')->and($answer->json('danger_list'))->toBeNull()->and($answer->json('help.number'))->toBe('999');
});

it('counts the answers of each login by itself: many phones share one address of the mobile network', function (): void {
    $first = PeopleFixtures::app($this->user);
    [$neighbour] = BookingFixtures::signedUp();
    $second = PeopleFixtures::app($neighbour);
    foreach (range(1, 60) as $try) {
        if (wp12a_a_ask([], $first)->status() === 429) {
            break;
        }
    }

    wp12a_a_ask([], $first)->assertStatus(429)->assertJsonPath('help.number', '999');
    wp12a_a_ask([], $second)->assertOk();
});

describe('the public numbers', function (): void {
    it('answers for the country and for one upazila, served or not, and is never kept', function (): void {
        RuleSetFixtures::activeSet(RuleSetKind::Hospitals, [['upazila_id' => BookingFixtures::upazila(covered: false), 'name_en' => 'Near']]);
        $country = PeopleFixtures::api('get', '/api/v1/emergency-help')->assertOk();
        $near = PeopleFixtures::api('get', "/api/v1/emergency-help?upazila={$this->person->upazila_id}")->assertOk();

        foreach ([$country, $near] as $answer) {
            OpenApiAnswer::assertMatches('/emergency-help', 'get', $answer);
            expect(BookingPagesContract::typeMismatches('ApiEmergencyHelp', $answer->json('data')))->toBe([])
                ->and($answer->json('data.number'))->toBe('999')
                ->and($answer->headers->get('Cache-Control'))->toContain('no-store');
        }
        expect($country->json('data.hospitals'))->toBe([])->and(array_column($near->json('data.hospitals'), 'name_en'))->toBe(['Near']);
        PeopleFixtures::api('get', '/api/v1/emergency-help?upazila=dhaka')->assertStatus(422);
        PeopleFixtures::api('get', '/api/v1/emergency-help?upazila='.Str::uuid7())->assertOk()->assertJsonPath('data.hospitals', []);
    });

    it('still names 999 when somebody asked too often', function (): void {
        DB::table('settings')->where('key', 'rate_limits.public')->delete();
        foreach (range(1, 400) as $try) {
            $answer = PeopleFixtures::api('get', '/api/v1/emergency-help');
            if ($answer->status() === 429) {
                break;
            }
        }

        expect($answer->status())->toBe(429)->and($answer->json('help.number'))->toBe('999');
    });

    it('names every upazila under its district, served or not, and says of none that it is not served', function (): void {
        $answer = PeopleFixtures::api('get', '/api/v1/emergency-help/areas')->assertOk();
        OpenApiAnswer::assertMatches('/emergency-help/areas', 'get', $answer);
        $upazilas = array_merge(...array_column($answer->json('data'), 'upazilas'));

        expect(count($upazilas))->toBe(DB::table('areas')->where('level', 'upazila')->count())
            ->and(count($answer->json('data')))->toBe(DB::table('areas')->where('level', 'district')->count())
            ->and(array_keys($answer->json('data.0')))->toBe(['id', 'name_bn', 'name_en', 'upazilas'])
            ->and(array_keys($upazilas[0]))->toBe(['id', 'name_bn', 'name_en']);
    });
});
