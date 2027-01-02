<?php

declare(strict_types=1);

use App\Modules\Doctors\Actions\Schedule\ReconcileSlots;
use App\Modules\Doctors\Models\DoctorQualification;
use App\Modules\Doctors\Models\Speciality;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use League\OpenAPIValidation\PSR7\Exception\ValidationFailed;
use League\OpenAPIValidation\PSR7\OperationAddress;
use League\OpenAPIValidation\PSR7\ResponseValidator;
use League\OpenAPIValidation\PSR7\ValidatorBuilder;
use Nyholm\Psr7\Factory\Psr17Factory;
use Symfony\Bridge\PsrHttpMessage\Factory\PsrHttpFactory;
use Tests\Support\AccessFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\DatabaseDoctorWorld;
use Tests\Support\FeeFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\RosterFixtures;
use Tests\Support\ScheduleFixtures;

/*
 * FR-FND-13 for the WP-11 API: the mobile clients are generated from openapi/openapi.yaml, so the real answers of the doctor
 * reads and of the doctor app match it. That the file names every route is asked by AccountsOpenApiTest.
 */

/** The answer has the shape the file gives for this path, method and status. $path as the file writes it. */
function dapMatches(string $path, string $method, TestResponse $response): TestResponse
{
    static $validator = null;
    $validator ??= (new ValidatorBuilder)->fromYamlFile(base_path('openapi/openapi.yaml'))->getResponseValidator();
    assert($validator instanceof ResponseValidator);
    $factory = new Psr17Factory;
    $wrong = [];
    try {
        $validator->validate(new OperationAddress($path, $method), (new PsrHttpFactory($factory, $factory, $factory, $factory))->createResponse($response->baseResponse));
    } catch (ValidationFailed $problem) {
        for (; $problem instanceof Throwable; $problem = $problem->getPrevious()) {
            $wrong[] = $problem->getMessage();
        }
    }
    expect($wrong)->toBe([], "{$method} {$path}");

    return $response;
}

/** Calls the doctor app route with $token, as a new process, and holds the answer to the file. */
function dapCall(string $token, string $method, string $path, int $status, array $data = [], array $headers = [], string $url = ''): TestResponse
{
    auth()->forgetGuards();
    $answer = test()->withToken($token)->json(strtoupper($method), '/api/v1'.($url === '' ? $path : $url), $data, $headers + ['Idempotency-Key' => (string) Str::uuid7()]);
    $answer->assertStatus($status);

    return dapMatches($path, $method, $answer);
}

it('describes the specialities, the list of doctors and the page of a doctor', function (): void {
    AccessFixtures::boot();
    $heart = Speciality::factory()->create(['slug' => 'heart']);
    $doctor = (new DatabaseDoctorWorld)->doctor(['bio_en' => 'Words'], null, $heart);
    DoctorQualification::factory()->create(['doctor_id' => $doctor->id, 'degree' => 'MBBS', 'institute' => 'DMC', 'year' => 2010, 'sort' => 1]);
    FeeFixtures::price($heart->id, 500);
    $bare = (new DatabaseDoctorWorld)->doctor();
    DatabaseDoctorWorld::free($doctor, '2027-01-16 03:00', ['video']);
    $read = fn (string $path, string $url): TestResponse => dapMatches($path, 'get', $this->getJson('/api/v1'.$url));

    expect($read('/specialities', '/specialities')->assertOk()->json('data'))->not->toBe([])
        ->and($read('/doctors', '/doctors?filter[speciality]=heart&sort=fee')->assertOk()->json('data'))->toHaveCount(1)
        ->and($read('/doctors', '/doctors?limit=1')->assertOk()->json('meta.has_more'))->toBeTrue()
        ->and($read('/doctors/{id}', "/doctors/{$doctor->id}")->assertOk()->json('data.fees'))->toHaveCount(1);
    $read('/doctors/{id}', "/doctors/{$bare->id}")->assertOk();
    $read('/doctors', '/doctors?limit=49')->assertUnprocessable();
    $read('/doctors/{id}', '/doctors/'.Str::uuid7())->assertNotFound();
});

it('describes the weekly plan of the doctor app and its leaves', function (): void {
    AccessFixtures::boot();
    $doctor = CalendarFixtures::doctor();
    $token = FlowsFixtures::bareToken(ScheduleFixtures::login($doctor), ['app:doctor']);
    CalendarFixtures::block($doctor, 7, '09:00', '11:00');
    DB::transaction(fn (): array => app(ReconcileSlots::class)->handle($doctor));
    CalendarFixtures::book(CalendarFixtures::slotAt($doctor, '2027-01-17 09:00'));
    $body = ['effective_from' => '2027-01-15', 'blocks' => [ScheduleFixtures::block(7, '10:00', '12:00')]];

    expect(dapCall($token, 'get', '/doctor/me/schedule', 200)->json('kept_consults'))->toBeArray();
    expect(dapCall($token, 'put', '/doctor/me/schedule', 200, $body, ['If-Match' => 'W/"0"'])->json('kept_consults'))->toHaveCount(1);
    dapCall($token, 'put', '/doctor/me/schedule', 412, $body, ['If-Match' => 'W/"0"']);
    dapCall($token, 'put', '/doctor/me/schedule', 409, $body);
    dapCall($token, 'put', '/doctor/me/schedule', 422, ['effective_from' => 'soon'] + $body, ['If-Match' => 'W/"1"'])->assertJsonPath('code', 'validation_failed');

    $leave = dapCall($token, 'post', '/doctor/me/leaves', 201, ['kind' => 'leave', 'starts_at' => '2027-01-16T18:00:00Z', 'ends_at' => '2027-01-17T18:00:00Z', 'note' => 'Family']);
    dapCall($token, 'post', '/doctor/me/leaves', 201, ['kind' => 'extra_hours', 'starts_at' => '2027-01-20 09:00', 'ends_at' => '2027-01-20 10:00', 'slot_minutes' => 30, 'modes' => ['video']]);
    dapCall($token, 'post', '/doctor/me/leaves', 422, ['kind' => 'blocked']);
    expect(dapCall($token, 'get', '/doctor/me/leaves', 200)->json('data'))->toHaveCount(2);
    $url = '/doctor/me/leaves/'.$leave->json('leave.id');
    dapCall($token, 'delete', '/doctor/me/leaves/{exception}', 200, url: $url);
    dapCall($token, 'delete', '/doctor/me/leaves/{exception}', 404, url: $url);
    dapCall('nonsense', 'get', '/doctor/me/schedule', 401);
});

it('describes the own shifts and the duty switch', function (): void {
    RosterFixtures::boot();
    [$boss, $duty, $other] = [RosterFixtures::doctor(['SUP'], 'Boss'), RosterFixtures::doctor(['DUT'], 'Duty'), RosterFixtures::doctor(['DUT'], 'Other')];
    RosterFixtures::live($boss, [$duty], '2027-01-15 11:00', '2027-01-15 18:00');
    $token = FlowsFixtures::bareToken(RosterFixtures::login($duty), ['app:doctor']);
    $free = FlowsFixtures::bareToken(RosterFixtures::login($other), ['app:doctor']);

    expect(dapCall($token, 'get', '/doctor/me/shifts', 200)->json('data.shifts'))->toHaveCount(1);
    dapCall($token, 'post', '/duty/status', 200, ['status' => 'available']);
    dapCall($token, 'post', '/duty/status', 422, ['status' => 'busy']);
    expect(dapCall($free, 'get', '/doctor/me/shifts', 200)->json('data.duty.blockedBy'))->toBe('not_on_shift');
    dapCall($free, 'post', '/duty/status', 409, ['status' => 'available']);
});
