<?php

declare(strict_types=1);

use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Models\User;
use App\Modules\Accounts\Models\Person;
use App\Modules\Vault\Models\UploadSession;
use App\Modules\Vault\Models\VaultItem;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\ActingFor;
use Tests\Support\ContentFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\VaultFixtures;
use Tests\Support\VaultPapers;

/*
 * Review of the uploads, finding 2: what one person may hold at once. Both ceilings count for the person whose vault it is,
 * whoever sends, because the lock that makes the count true is the lock on the person.
 */

beforeEach(function (): void {
    VaultFixtures::boot();
    [$this->user, $this->person] = PeopleFixtures::patient();
});

afterEach(fn () => ContentFixtures::removeObjects());

/** The app opens an upload of one page. @param array<string, string> $headers */
function uclOpen(User $user, Person $person, array $headers = []): TestResponse
{
    return PeopleFixtures::api('POST', "/api/v1/profiles/{$person->id}/uploads", ['page_count' => 1, 'from_pdf' => false, 'original_bytes' => 1000], [...PeopleFixtures::app($user), ...$headers]);
}

function uclSet(string $key, int $value): void
{
    app(SettingsService::class)->asSystem()->set($key, $value, SettingScope::global(), 'Test');
}

describe('open uploads', function (): void {
    it('opens ten and refuses the eleventh with words that say what to do', function (string $language, string $words): void {
        for ($i = 1; $i <= 10; $i++) {
            uclOpen($this->user, $this->person)->assertCreated();
        }

        uclOpen($this->user, $this->person, ['Accept-Language' => $language])->assertStatus(409)
            ->assertHeader('Content-Type', 'application/problem+json')
            ->assertJsonPath('code', 'too_many_open_uploads')->assertJsonPath('max', 10)->assertJsonPath('title', $words);

        expect(UploadSession::query()->count())->toBe(10)
            ->and(DB::table('audit_logs')->where('action', 'vault.upload.opened')->count())->toBe(10);
    })->with([
        'English' => ['en', '10 uploads into these health records are still open. Finish one or discard one, then try again. An upload that nobody finishes ends by itself after a day.'],
        'Bangla' => ['bn', 'এই স্বাস্থ্য রেকর্ডে 10টি আপলোড এখনো খোলা আছে। একটি শেষ করুন অথবা বাদ দিন, তারপর আবার চেষ্টা করুন। শেষ না করা আপলোড এক দিন পরে নিজেই বন্ধ হয়।'],
    ]);

    it('answers the add page the same way', function (): void {
        uclSet('vault.max_open_uploads', 1);
        VaultPapers::upload($this->user, $this->person);
        PeopleFixtures::web($this->user);

        $this->postJson("/app/people/{$this->person->id}/vault/uploads", ['page_count' => 1, 'from_pdf' => false, 'original_bytes' => 1000])
            ->assertStatus(409)->assertJsonPath('code', 'too_many_open_uploads');
    });

    it('has room again when one is finished, given up, refused or over', function (array $ended): void {
        uclSet('vault.max_open_uploads', 2);
        VaultPapers::upload($this->user, $this->person);
        $second = VaultPapers::upload($this->user, $this->person);
        uclOpen($this->user, $this->person)->assertStatus(409);

        $second->update($ended === ['confirmed'] ? ['status' => 'confirmed', 'vault_item_id' => VaultFixtures::item($this->person)->id] : $ended);

        uclOpen($this->user, $this->person)->assertCreated();
    })->with([
        'finished' => [['confirmed']],
        'given up' => [['status' => 'abandoned']],
        'refused' => [['status' => 'refused', 'refuse_reason' => 'wrong_type']],
        // Its day is over and the hourly job has not been there yet.
        'over' => [['expires_at' => '2027-01-15 06:00:00+00']],
    ]);

    it('has room again after the person discards one in the app', function (): void {
        uclSet('vault.max_open_uploads', 1);
        $id = (string) uclOpen($this->user, $this->person)->assertCreated()->json('id');
        uclOpen($this->user, $this->person)->assertStatus(409);

        PeopleFixtures::api('DELETE', "/api/v1/profiles/{$this->person->id}/uploads/{$id}", [], PeopleFixtures::app($this->user))->assertNoContent();

        uclOpen($this->user, $this->person)->assertCreated();
    });

    it('counts for the person, whoever sends, and never for another person', function (): void {
        uclSet('vault.max_open_uploads', 2);
        $caregiver = ActingFor::asCaregiver($this->person, ['vault_all']);
        uclOpen($caregiver, $this->person)->assertCreated();
        uclOpen($this->user, $this->person)->assertCreated();

        uclOpen($caregiver, $this->person)->assertStatus(409);
        uclOpen($this->user, $this->person)->assertStatus(409);

        [$otherUser, $other] = PeopleFixtures::patient('Kamal Hossain');
        uclOpen($otherUser, $other)->assertCreated();
    });

    it('says nothing of a full vault to somebody who may not upload', function (): void {
        uclSet('vault.max_open_uploads', 1);
        VaultPapers::upload($this->user, $this->person);

        uclOpen(PeopleFixtures::patient('Kamal Hossain')[0], $this->person)->assertNotFound();
    });
});

describe('stored bytes', function (): void {
    it('opens an upload below 2 GB and refuses one at 2 GB, with words that say what to do', function (string $language, string $words): void {
        $file = VaultPapers::row($this->person->id, values: ['size_bytes' => 2 * 1024 ** 3 - 1]);
        uclOpen($this->user, $this->person)->assertCreated();
        DB::table('files')->where('id', $file)->update(['size_bytes' => 2 * 1024 ** 3]);

        uclOpen($this->user, $this->person, ['Accept-Language' => $language])->assertStatus(409)
            ->assertHeader('Content-Type', 'application/problem+json')
            ->assertJsonPath('code', 'vault_full')->assertJsonPath('mb', 2048)->assertJsonPath('title', $words);

        expect(UploadSession::query()->count())->toBe(1);
    })->with([
        'English' => ['en', 'These health records have used all their space (2048 MB). Delete papers that are no longer needed, then try again after about an hour. Every saved paper can still be opened.'],
        'Bangla' => ['bn', 'এই স্বাস্থ্য রেকর্ডের সব জায়গা (2048 MB) ভরে গেছে। যে কাগজ আর লাগে না তা মুছুন, তারপর ঘণ্টাখানেক পরে আবার চেষ্টা করুন। সেভ করা সব কাগজ এখনো খোলা যায়।'],
    ]);

    it('adds up the living files of this person in the vault, and nothing else', function (): void {
        uclSet('vault.max_stored_mb', 100);
        $mb = 1024 * 1024;
        [, $other] = PeopleFixtures::patient('Kamal Hossain');
        VaultPapers::row($this->person->id, values: ['size_bytes' => 60 * $mb]);
        VaultPapers::row($this->person->id, values: ['size_bytes' => 500 * $mb, 'deleted_at' => '2027-01-15 05:00:00+00']);
        VaultPapers::row($this->person->id, values: ['size_bytes' => 500 * $mb, 'bucket' => 'exports']);
        VaultPapers::row($other->id, values: ['size_bytes' => 500 * $mb]);
        uclOpen($this->user, $this->person)->assertCreated();

        VaultPapers::row($this->person->id, values: ['size_bytes' => 40 * $mb]);

        uclOpen($this->user, $this->person)->assertStatus(409)->assertJsonPath('code', 'vault_full')->assertJsonPath('mb', 100);
    });

    it('leaves the papers of a full vault readable and deletable, and an upload that was open can still be saved', function (): void {
        uclSet('vault.max_stored_mb', 100);
        $paper = VaultPapers::paper($this->person, 1, withBytes: true);
        $open = VaultPapers::upload($this->user, $this->person);
        VaultPapers::row($this->person->id, values: ['size_bytes' => 100 * 1024 * 1024]);
        uclOpen($this->user, $this->person)->assertStatus(409);
        $headers = PeopleFixtures::app($this->user, stepUp: true); // a delete asks for a fresh second step
        $url = "/api/v1/profiles/{$this->person->id}/vault-items";

        $shown = PeopleFixtures::api('GET', "{$url}/{$paper->id}", [], $headers)->assertOk();
        PeopleFixtures::api('GET', (string) $shown->json('pages.0.url'), [], $headers)->assertOk();
        PeopleFixtures::api('POST', $url, ['upload_id' => $open->id, 'kind' => 'report', 'title' => 'Blood test', 'occurred_on' => '2027-01-10'], $headers + ['Idempotency-Key' => fake()->uuid()])->assertCreated();
        PeopleFixtures::api('DELETE', "{$url}/{$paper->id}", [], $headers + ['If-Match' => (string) $shown->headers->get('ETag')])->assertNoContent();

        expect(VaultItem::query()->where('status', 'active')->count())->toBe(1);
    });
});
