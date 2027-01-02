<?php

declare(strict_types=1);

use App\Core\Http\ETag;
use App\Models\User;
use App\Modules\Accounts\Models\AccessGrant;
use App\Modules\Accounts\Models\CaregiverLink;
use App\Modules\Accounts\Models\FamilyGroup;
use App\Modules\Accounts\Models\Person;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use League\OpenAPIValidation\PSR7\Exception\ValidationFailed;
use League\OpenAPIValidation\PSR7\OperationAddress;
use League\OpenAPIValidation\PSR7\ResponseValidator;
use League\OpenAPIValidation\PSR7\ValidatorBuilder;
use Nyholm\Psr7\Factory\Psr17Factory;
use Symfony\Bridge\PsrHttpMessage\Factory\PsrHttpFactory;
use Symfony\Component\Yaml\Yaml;
use Tests\Support\AccessFixtures;
use Tests\Support\AccountsFlowsFixtures;
use Tests\Support\CmsFixtures;
use Tests\Support\ConsentFixtures;
use Tests\Support\ContentFixtures;
use Tests\Support\DeletionFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\MoveFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\RightsFixtures;

/*
 * FR-FND-13 for the WP-08 API (plan-WP-08, Routes and step 4): the mobile client is generated from openapi/openapi.yaml, so
 * the file names every route of /api/v1 and no other, and the real answers of the Accounts routes match it.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
});

afterEach(function (): void {
    RightsFixtures::cleanFiles();
    ContentFixtures::removeObjects();
});

/** @return array<string, mixed> the parsed file */
function oapFile(): array
{
    static $file = null;

    return $file ??= (array) Yaml::parseFile(base_path('openapi/openapi.yaml'));
}

/** @return array<string, array<string, mixed>> "GET /me/profile" => the operation; a path parameter reads {} */
function oapOperations(): array
{
    $found = [];
    foreach (oapFile()['paths'] as $path => $methods) {
        foreach (array_intersect_key($methods, array_flip(['get', 'post', 'put', 'patch', 'delete'])) as $method => $operation) {
            $found[strtoupper($method).' '.preg_replace('/\{[^}]+\}/', '{}', (string) $path)] = $operation;
        }
    }

    return $found;
}

/** The answer has the shape the file gives for this path, method and status. $path as the file writes it. */
function oapMatches(string $path, string $method, TestResponse $response): TestResponse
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

/** Calls the app route as $user and holds the answer to the file; a real id stands for each {name} of $path. */
function oapCall(User $user, string $method, string $path, int $status, array $data = [], array $ids = [], array $headers = [], bool $stepUp = true): TestResponse
{
    $url = '/api/v1'.preg_replace_callback('/\{([^}]+)\}/', fn (array $name): string => (string) $ids[$name[1]], $path);
    $answer = PeopleFixtures::api(strtoupper($method), $url, $data, PeopleFixtures::app($user, $stepUp) + $headers + ['Idempotency-Key' => (string) Str::uuid7()]);
    $answer->assertStatus($status);

    return oapMatches($path, $method, $answer);
}

/** @return array{0: User, 1: Person, 2: FamilyGroup, 3: Person} Karim, his person, his group and his daughter Tuni */
function oapFamily(): array
{
    [$user, $karim] = PeopleFixtures::patient('Karim Ali');
    $group = PeopleFixtures::group($karim);

    return [$user, $karim, $group->refresh(), PeopleFixtures::dependant($group)];
}

it('names every route of /api/v1 and no other', function (): void {
    $routes = [];
    foreach (Route::getRoutes()->getRoutes() as $route) {
        if (str_starts_with($route->uri(), 'api/v1/') && ! str_contains($route->uri(), '_test/') && ! $route->isFallback) {
            foreach (array_diff($route->methods(), ['HEAD', 'OPTIONS']) as $method) {
                $routes[] = $method.' /'.preg_replace('/\{[^}]+\}/', '{}', substr($route->uri(), 7));
            }
        }
    }

    expect(array_values(array_diff($routes, array_keys(oapOperations()))))->toBe([])
        ->and(array_values(array_diff(array_keys(oapOperations()), $routes)))->toBe([]);
});

it('gives every operation one name of its own, a summary, who may call it and its path parameters', function (): void {
    $names = [];
    foreach (oapFile()['paths'] as $path => $methods) {
        foreach (array_intersect_key($methods, array_flip(['get', 'post', 'put', 'patch', 'delete'])) as $method => $operation) {
            expect($operation)->toHaveKeys(['operationId', 'summary', 'tags', 'security', 'responses'], "{$method} {$path}");
            $names[] = $operation['operationId'];
            preg_match_all('/\{([^}]+)\}/', (string) $path, $wanted);
            $given = [];
            foreach ($operation['parameters'] ?? [] as $parameter) {
                $parameter = isset($parameter['$ref']) ? oapFile()['components']['parameters'][basename((string) $parameter['$ref'])] : $parameter;
                if ($parameter['in'] === 'path') {
                    $given[] = $parameter['name'];
                }
            }
            expect($given)->toEqualCanonicalizing($wanted[1], "{$method} {$path}");
        }
    }

    expect($names)->toBe(array_values(array_unique($names)));
});

it('says for each versioned write that it needs If-Match and what happens without it (decision 8)', function (string $operation): void {
    $described = oapOperations()[$operation];
    $headers = array_map(fn (array $parameter): string => isset($parameter['$ref']) ? basename((string) $parameter['$ref']) : $parameter['name'], $described['parameters'] ?? []);

    expect($headers)->toContain('IfMatch')
        ->and(array_map(strval(...), array_keys($described['responses'])))->toContain('412', '428');
})->with(['PATCH /me/profile', 'PATCH /profiles/{}', 'PUT /profiles/{}/sharing']);

it('describes what an app reads before anybody signs in: its settings, with and without a stored version', function (): void {
    // An object also while it is empty: a generated client reads a map, never a list.
    expect((string) oapMatches('/meta/app-config', 'get', $this->getJson('/api/v1/meta/app-config')->assertOk())->getContent())->toContain('"latest":{}');

    DB::table('app_versions')->insert(['app' => 'patient_app', 'platform' => 'android', 'latest_version' => '1.2.0', 'min_supported_version' => '1.0.0', 'store_url' => null]);
    $answer = oapMatches('/meta/app-config', 'get', $this->getJson('/api/v1/meta/app-config')->assertOk());
    expect($answer->json('app.latest.patient_app.android.latest_version'))->toBe('1.2.0');
    $this->getJson('/api/v1/meta/app-config', ['If-None-Match' => (string) $answer->headers->get('ETag')])->assertStatus(304);
});

it('describes the public texts of the website with every kind of block, and their refusals', function (): void {
    $image = CmsFixtures::liveImage();
    $spans = [['text' => 'Call '], ['text' => 'us', 'marks' => ['bold', 'italic'], 'href' => 'https://example.org/help']];
    foreach (['page' => 'about', 'post' => 'a-post'] as $kind => $slug) {
        $entry = CmsFixtures::entry($kind, $slug);
        CmsFixtures::publish($entry, CmsFixtures::version($entry, ['blocks' => [
            ['type' => 'heading', 'level' => 2, 'text' => 'Who we are'],
            ['type' => 'paragraph', 'spans' => $spans],
            ['type' => 'list', 'ordered' => false, 'items' => [$spans]],
            ['type' => 'faq', 'question' => 'When?', 'answer' => $spans],
            ['type' => 'callout', 'tone' => 'info', 'spans' => $spans],
            CmsFixtures::imageBlock($image->id),
            ['type' => 'button', 'label' => 'Call', 'href' => 'https://example.org/help'],
            ['type' => 'divider'],
        ]]));
    }

    foreach (['pages' => 'about', 'posts' => 'a-post'] as $list => $slug) {
        expect(oapMatches("/cms/{$list}/{slug}", 'get', $this->getJson("/api/v1/cms/{$list}/{$slug}?locale=en")->assertOk())->json('blocks'))->toHaveCount(8);
        oapMatches("/cms/{$list}/{slug}", 'get', $this->getJson("/api/v1/cms/{$list}/not-there?locale=en")->assertNotFound());
        oapMatches("/cms/{$list}/{slug}", 'get', $this->getJson("/api/v1/cms/{$list}/{$slug}?locale=fr")->assertUnprocessable());
    }
    expect(oapMatches('/cms/posts', 'get', $this->getJson('/api/v1/cms/posts?locale=en&limit=1')->assertOk())->json('data'))->toHaveCount(1);
    oapMatches('/cms/posts', 'get', $this->getJson('/api/v1/cms/posts?locale=fr')->assertUnprocessable());
});

it('describes the own account and the profiles', function (): void {
    [$user, $karim, $group, $child] = oapFamily();

    oapCall($user, 'get', '/me', 200);
    oapCall($user, 'get', '/profiles', 200);
    oapCall($user, 'get', '/profiles/{id}', 200, ids: ['id' => $child->id]);
    oapCall($user, 'get', '/profiles/{id}', 404, ids: ['id' => (string) Str::uuid7()]);
    oapCall($user, 'patch', '/me/profile', 200, ['name' => 'Karim Uddin'], headers: ['If-Match' => PeopleFixtures::version($karim)]);
    oapCall($user, 'patch', '/me/profile', 428, ['name' => 'Karim Ali']);
    oapCall($user, 'patch', '/me/profile', 412, ['name' => 'Karim Ali'], headers: ['If-Match' => '"old"']);
    oapCall($user, 'patch', '/profiles/{id}', 200, ['name' => 'Tuni Akter'], ['id' => $child->id], ['If-Match' => PeopleFixtures::version($child)]);
    $added = oapCall($user, 'post', '/profiles', 201, [
        'name' => 'Rafi', 'birth_date' => '2019-05-01', 'sex' => 'male', 'upazila_id' => AccountsFlowsFixtures::upazila(), 'preferred_language' => 'bn', 'relationship' => 'son',
        'ticks' => ['signup_required' => true], 'versions' => AccountsFlowsFixtures::versions(), 'shownLocale' => 'bn', 'family_id' => $group->id,
    ]);
    oapCall($user, 'post', '/profiles', 422, ['name' => '']);

    // The program of a phone names the adults who will see a grown-up dependant too: the list of the families tells who they are.
    $wife = PeopleFixtures::adult($group, PeopleFixtures::patient('Salma Ali')[1]);
    $rows = collect(oapCall($user, 'get', '/families/mine', 200)->json('data.0.members'))->keyBy('id');
    expect($rows[$wife->id]['sees_dependants'])->toBeTrue()->and($rows[$wife->id]['grown_up'])->toBeFalse();
    $grown = ['birth_date' => '1950-02-01', 'declaration' => true, 'versions' => ['dependant_permission' => 2]];
    oapCall($user, 'patch', '/profiles/{id}', 409, $grown, ['id' => $child->id], ['If-Match' => PeopleFixtures::version($child->refresh())]);
    oapCall($user, 'patch', '/profiles/{id}', 200, [...$grown, 'seen_by' => [$wife->id]], ['id' => $child->id], ['If-Match' => PeopleFixtures::version($child->refresh())]);
    $row = collect(oapCall($user, 'get', '/families/mine', 200)->json('data.0.members'))->firstWhere('person_id', $child->id);
    expect($row['grown_up'])->toBeTrue();
    oapCall($user, 'post', '/families/{id}/invitations', 409, ['phone' => '01711000321', 'confirmed' => true, 'relationship' => 'sibling', 'agreed' => true], ['id' => $group->id]);
    oapCall($user, 'post', '/families/{id}/invitations', 201, ['phone' => '01711000321', 'confirmed' => true, 'relationship' => 'sibling', 'agreed' => true, 'dependants' => [$row['id']]], ['id' => $group->id]);
    oapCall($user, 'delete', '/profiles/{id}', 403, ids: ['id' => $added->json('id')], stepUp: false);
    oapCall($user, 'delete', '/profiles/{id}', 204, ids: ['id' => $added->json('id')]);
    oapCall($user, 'post', '/profiles/{id}/restore', 200, ids: ['id' => $added->json('id')]);
    oapCall($user, 'patch', '/me/preferences', 200, ['digits' => 'bangla']);
});

it('describes the family, its invitations and its members', function (): void {
    [$user, , $group] = oapFamily();
    [$salma] = PeopleFixtures::patient('Salma Ali');
    [$jui] = PeopleFixtures::patient('Jui');
    $invite = fn (User $to): TestResponse => oapCall($user, 'post', '/families/{id}/invitations', 201,
        ['phone' => (string) $to->phone_enc, 'confirmed' => true, 'relationship' => 'spouse'], ['id' => $group->id]);

    $sent = $invite($salma);
    $accept = ['ticks' => ['family_membership' => true], 'versions' => ['family_membership' => 1], 'shownLocale' => 'bn'];
    oapCall($salma, 'post', '/family-invitations/{id}/accept', 422, ['code' => MoveFixtures::wrong((string) $sent->json('code'))] + $accept, ['id' => $sent->json('id')]);
    oapCall($salma, 'post', '/family-invitations/{id}/accept', 200, ['code' => $sent->json('code')] + $accept, ['id' => $sent->json('id')]);
    oapCall($jui, 'post', '/family-invitations/{id}/decline', 200, ids: ['id' => $invite($jui)->json('id')]);
    $mine = oapCall($user, 'get', '/families/mine', 200);
    $member = collect($mine->json('data.0.members'))->firstWhere('role', 'adult')['id'];
    oapCall($user, 'post', '/families/{id}/holder', 200, ['member_id' => $member], ['id' => $group->id]);
    // Karim is an adult of the family now: Salma, who holds it, removes him.
    $karim = collect($mine->json('data.0.members'))->firstWhere('role', 'holder')['id'];
    oapCall($salma, 'delete', '/families/{id}/members/{memberId}', 204, ids: ['id' => $group->id, 'memberId' => $karim]);
    oapCall($user, 'post', '/families', 201, ['name' => 'Ali family']);
});

it('describes a caregiver link from the invitation to its end', function (): void {
    [$user, $karim] = oapFamily();
    [$nasrin] = PeopleFixtures::patient('Nasrin');

    $sent = oapCall($user, 'post', '/profiles/{id}/caregiver-links', 201, ['phone' => (string) $nasrin->phone_enc, 'confirmed' => true, 'scopes' => ['bookings'],
        'end_preset_days' => 30, 'versions' => ['caregiver_link' => 2], 'shownLocale' => 'bn'], ['id' => $karim->id]);
    // The id of the invitation: the link itself is made by the accept.
    oapCall($nasrin, 'post', '/caregiver-links/{id}/accept', 200, ['code' => $sent->json('code')], ['id' => $sent->json('id')]);
    $link = CaregiverLink::query()->sole();
    oapCall($user, 'patch', '/caregiver-links/{id}', 200, ['scopes' => ['bookings', 'consults']], ['id' => $link->id]);
    oapCall($nasrin, 'delete', '/caregiver-links/{id}', 204, ids: ['id' => $link->id]);
});

it('describes the consents, the AI listening switch, sharing, hidden items and the access log', function (): void {
    ConsentFixtures::deletions();
    [$user, $karim, $group, $child] = oapFamily();
    [$salma, $salmaP] = PeopleFixtures::patient('Salma Ali');
    PeopleFixtures::adult($group, $salmaP, manages: false);
    $ticks = ['ticks' => ['signup_required' => true, 'signup_optional' => true], 'versions' => AccountsFlowsFixtures::versions(), 'shownLocale' => 'bn'];
    $own = ['id' => $karim->id];

    oapCall($user, 'post', '/profiles/{id}/consents', 201, $ticks, ['id' => $child->id]);
    oapCall($user, 'get', '/me/consents', 200);
    oapCall($user, 'get', '/profiles/{id}/consents', 200, ids: ['id' => $child->id]);
    $row = fn (Person $person): string => (string) DB::table('consent_current')->where('person_id', $person->id)->where('key', 'signup_optional')->whereNull('purpose')->value('consent_record_id');
    oapCall($user, 'post', '/me/consents/{consentId}/withdraw', 200, ids: ['consentId' => $row($karim)]);
    oapCall($user, 'post', '/profiles/{id}/consents/{consentId}/withdraw', 200, ids: ['id' => $child->id, 'consentId' => $row($child)]);
    oapCall($user, 'put', '/profiles/{id}/ai-listening', 200, ['enabled' => false], $own);

    $version = ETag::ofSet('person_sharing', AccessGrant::query()->where('person_id', $karim->id)->whereNull('revoked_at')->pluck('id')->all());
    oapCall($user, 'put', '/profiles/{id}/sharing', 200, ['grants' => [$salma->id => ['profile']]], $own, ['If-Match' => $version]);
    $hidden = oapCall($user, 'post', '/profiles/{id}/hidden-items', 201, ['item_type' => 'consult', 'item_id' => (string) Str::uuid7(), 'hidden_from_user_id' => $salma->id], $own);
    oapCall($user, 'get', '/profiles/{id}/sharing', 200, ids: $own);
    oapCall($user, 'delete', '/profiles/{id}/hidden-items/{hiddenId}', 204, ids: $own + ['hiddenId' => $hidden->json('id')]);

    oapCall($user, 'get', '/me/access-log', 200);
    oapCall($user, 'get', '/profiles/{id}/access-log', 200, ids: ['id' => $child->id]);
});

it('describes the consents given again', function (): void {
    [$user] = oapFamily();
    $this->clock->advance('1 minute');
    $version = AccountsFlowsFixtures::publishNewVersion();
    $user->forceFill(['consent_check_due' => true])->save();

    oapCall($user, 'post', '/me/consents', 201, ['ticks' => ['signup_required' => true], 'versions' => ['signup_required' => $version], 'shownLocale' => 'bn']);
    oapCall($user, 'post', '/me/consents', 422, []);
});

it('describes the data requests, the export file and the record that is kept', function (): void {
    [$user, $karim, , $child] = oapFamily();
    [$export] = RightsFixtures::export($user, $karim);

    oapCall($user, 'get', '/me/data-requests/{id}/download', 200, ids: ['id' => $export->id]);
    oapCall($user, 'get', '/me/data-requests', 200);
    $asked = oapCall($user, 'post', '/me/data-requests', 201, ['type' => 'correction', 'details' => 'The name is wrong']);
    oapCall($user, 'post', '/me/data-requests/{id}/cancel', 200, ids: ['id' => $asked->json('id')]);
    oapCall($user, 'post', '/profiles/{id}/data-requests', 201, ['type' => 'deletion'], ['id' => $child->id]);
    oapCall($user, 'get', '/profiles/{id}/data-requests', 200, ids: ['id' => $child->id]);
});

it('describes the answer to keeping a dependant', function (): void {
    [$user, , , $child] = oapFamily();
    $request = DeletionFixtures::off($child, $user);

    oapCall($user, 'post', '/data-requests/{id}/keep', 200, ids: ['id' => $request->id]);
});

it('describes the move of an account whose number is lost, for the guest and for the owner', function (): void {
    [$user] = PeopleFixtures::patient('Karim Ali');
    $new = FlowsFixtures::phone();

    oapMatches('/phone-change-requests/code', 'post', MoveFixtures::sendCode('api', $new)->assertStatus(202));
    oapMatches('/phone-change-requests/code', 'post', MoveFixtures::sendCode('api', '123')->assertStatus(422));
    $code = (string) FlowsFixtures::code($new);
    oapMatches('/phone-change-requests/verify', 'post', MoveFixtures::verifyCode('api', $new, MoveFixtures::wrong($code))->assertStatus(422));
    $ticket = oapMatches('/phone-change-requests/verify', 'post', MoveFixtures::verifyCode('api', $new, $code)->assertOk())->json('ticket');
    oapMatches('/phone-change-requests', 'post', MoveFixtures::submit('api', $ticket, MoveFixtures::form($user))->assertStatus(202));

    $move = (string) DB::table('phone_change_requests')->where('user_id', $user->id)->value('id');
    oapCall($user, 'post', '/me/phone-change-requests/{id}/object', 204, ids: ['id' => $move]);
});
