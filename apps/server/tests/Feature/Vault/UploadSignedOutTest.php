<?php

declare(strict_types=1);

use App\Core\Settings\SettingsService;
use App\Modules\Vault\Models\UploadSession;
use App\Modules\Vault\Models\VaultItem;
use Illuminate\Testing\TestResponse;
use Tests\Support\CmsFixtures;
use Tests\Support\ContentFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\UploadPictures;
use Tests\Support\VaultFixtures;
use Tests\Support\VaultPapers;

/*
 * Walk of 26 Dec, M1: the login ends between two pages of an upload. The page that comes then is not kept, the answer is the way
 * to the sign-in page or a 401 (the page of the browser knows both, lib/forget-history.ts), and after a new sign-in the same
 * upload goes on where it stopped.
 */

beforeEach(function (): void {
    $this->clock = VaultFixtures::boot();
    [$this->user, $this->person] = PeopleFixtures::patient();
    $this->upload = VaultPapers::upload($this->user, $this->person, [1], ['page_count' => 2], withBytes: true);
    $this->sendPageTwo = function (): TestResponse {
        app()->forgetScopedInstances();

        return $this->post("/app/people/{$this->person->id}/vault/uploads/{$this->upload->id}/pages",
            ['page_no' => 2, 'file' => UploadPictures::upload(CmsFixtures::jpeg())], ['Accept' => 'application/json', 'X-Requested-With' => 'XMLHttpRequest']);
    };
});

afterEach(fn () => ContentFixtures::removeObjects());

it('keeps no page that comes after the end of the login, and goes on in the same upload after a new sign-in', function (string $how): void {
    PeopleFixtures::web($this->user);
    if ($how === 'by hand') {
        $this->post('/app/sign-out')->assertRedirect();
        app('auth')->forgetGuards();
        ($this->sendPageTwo)()->assertStatus(401);
    } else {
        $this->clock->advance('PT'.app(SettingsService::class)->int('sessions.patient_web_idle_minutes').'M');
        ($this->sendPageTwo)()->assertRedirect('/app/sign-in');
    }

    expect($this->upload->pages()->pluck('page_no')->all())->toBe([1])
        ->and(UploadSession::query()->sole()->status)->toBe('reduced');

    PeopleFixtures::web($this->user);
    ($this->sendPageTwo)()->assertCreated();
    PeopleFixtures::form('post', "/app/people/{$this->person->id}/vault/items",
        ['upload_id' => $this->upload->id, 'kind' => 'report', 'title' => 'Blood test', 'occurred_on' => '2027-01-10'], "/app/people/{$this->person->id}/vault/add")
        ->assertSessionHasNoErrors();

    expect(VaultItem::query()->sole()->pages()->pluck('page_no')->all())->toBe([1, 2]);
})->with(['by hand', 'by time']);
