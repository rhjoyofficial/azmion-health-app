<?php

declare(strict_types=1);

use App\Core\Files\Encryption;
use App\Core\Files\FileStore;
use App\Core\Files\Models\StoredFile;
use App\Core\Sample\Models\SampleDataRun;
use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Models\PrivacyRule;
use App\Modules\Accounts\Support\DoctorShares;
use App\Modules\Vault\Models\CriticalAlert;
use App\Modules\Vault\Models\Observation;
use App\Modules\Vault\Models\VaultItem;
use App\Modules\Vault\Models\VaultItemPage;
use Database\Sample\LoginsSample;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ReviewPages;
use Tests\Support\VaultFixtures;
use Tests\Support\VaultPapers;

/*
 * The papers of the sample patient and the sample child (plan-WP-18 decision 55): pictures drawn at seed time that say SAMPLE,
 * one live share to the sample doctor; and `sample:reset` takes everything in the vaults of the sample people away, also what a
 * tester added, and nothing of anybody else.
 */

beforeEach(function (): void {
    $this->clock = TestClock::install('2027-01-15 06:00:00');
    Storage::fake('local');
    $this->seed(DatabaseSeeder::class);
    $this->artisan('sample:seed')->assertExitCode(0);
});

afterEach(fn () => ReviewPages::sweep());

const VAULT_SAMPLE_TABLES = ['vault_items', 'vault_item_pages', 'upload_sessions', 'timeline_entries', 'observations', 'critical_alerts', 'access_grants'];

function vsaReset(): void
{
    test()->artisan('sample:reset')
        ->expectsQuestion('This removes every sample row. Type RESET to continue', 'RESET')
        ->assertExitCode(0);
}

function vsaPatient(): Person
{
    return Person::query()->where('user_id', User::query()->where('email', LoginsSample::email('PAT'))->sole()->id)->sole();
}

function vsaChild(): Person
{
    return Person::query()->where('display_name', LoginsSample::DEPENDANT)->where('is_sample', true)->sole();
}

/** @return array<string, int> */
function vsaCounts(): array
{
    $counts = ['files' => DB::table('files')->whereNotNull('owner_person_id')->count()];
    foreach (VAULT_SAMPLE_TABLES as $table) {
        $counts[$table] = DB::table($table)->count();
    }

    return $counts;
}

it('gives the sample patient and the sample child four papers that look like uploads', function (): void {
    $items = VaultItem::query()->with('pages')->orderBy('occurred_on')->get();

    expect($items)->toHaveCount(4)
        ->and($items->pluck('person_id')->countBy()->all())->toEqual([vsaPatient()->id => 3, vsaChild()->id => 1])
        ->and($items->pluck('kind')->unique()->count())->toBeGreaterThan(2)
        ->and($items->pluck('source')->unique()->all())->toBe(['upload'])
        ->and($items->every(fn (VaultItem $item): bool => str_starts_with($item->title, 'Sample') && $item->status === 'active' && $item->uploaded_by === vsaPatient()->user_id))->toBeTrue()
        ->and($items->sum(fn (VaultItem $item): int => $item->pages->count()))->toBe(5)
        ->and($items->every(fn (VaultItem $item): bool => $item->file_id === $item->pages[0]->file_id))->toBeTrue()
        ->and(DB::table('timeline_entries')->where('ref_type', 'vault_item')->pluck('title', 'ref_id')->all())->toEqualCanonicalizing($items->pluck('title', 'id')->all());
});

it('draws the pictures itself: a real picture for each page, encrypted, in the size its row says', function (): void {
    $pages = VaultItemPage::query()->get();
    expect($pages)->toHaveCount(5);
    foreach ($pages as $page) {
        $file = StoredFile::query()->findOrFail($page->file_id);
        $size = getimagesizefromstring(app(FileStore::class)->read($file));

        expect([$size[0] ?? null, $size[1] ?? null, $size['mime'] ?? null])->toBe([$page->width_px, $page->height_px, 'image/jpeg'])
            ->and($file->encryption)->toBe(Encryption::Envelope)
            ->and($file->object_key)->toStartWith("persons/{$file->owner_person_id}/pages/");
    }
});

it('shares one paper of the patient with the sample doctor, and gives a new share when the old one is over', function (): void {
    $doctor = DB::table('doctors')->where('bmdc_number', 'SAMPLE-0001')->value('id');
    $live = fn (): array => app(DoctorShares::class)->live(vsaPatient()->id);

    expect($live())->toHaveCount(1)
        ->and($live()[0]->doctorId)->toBe($doctor)
        ->and($live()[0]->endsAt->greaterThan($this->clock->now()->addDay()))->toBeTrue()
        ->and(app(DoctorShares::class)->live(vsaChild()->id))->toBe([]);

    $this->clock->advance('40 days');
    expect($live())->toBe([]);
    $this->artisan('sample:seed')->assertExitCode(0);

    expect($live())->toHaveCount(1)
        ->and(VaultItem::query()->count())->toBe(4);
});

it('gives the sample patient the numbers of the blood test and a few measured at home, none of them dangerous', function (): void {
    $values = Observation::query()->orderBy('observed_at')->orderBy('id')->get();
    $limits = DB::table('critical_value_rules')->join('rule_sets', 'rule_sets.id', '=', 'critical_value_rules.rule_set_id')->where('rule_sets.status', 'active')->get()->keyBy('code');
    $report = VaultItem::query()->where('title', 'Sample blood test report')->sole();

    expect($values->pluck('person_id')->unique()->all())->toBe([vsaPatient()->id])
        ->and($values->where('source', 'report')->pluck('vault_item_id')->unique()->all())->toBe([$report->id])
        ->and($values->where('source', 'report')->count())->toBe(3)
        ->and($values->where('source', 'wellness')->where('code', 'glucose')->count())->toBeGreaterThan(1)
        ->and($values->contains('is_critical', true))->toBeFalse()
        ->and(CriticalAlert::query()->count())->toBe(0);
    foreach ($values as $value) {
        $limit = $limits[$value->code] ?? null;
        expect($value->danger_check)->toBe($limit === null ? 'no_limits' : 'checked');
        if ($limit !== null) {
            expect($limit->low_critical !== null && $value->value_num < $limit->low_critical)->toBeFalse($value->code)
                ->and($limit->high_critical !== null && $value->value_num > $limit->high_critical)->toBeFalse($value->code);
        }
    }
});

it('does not bring back values that a tester took back', function (): void {
    Observation::query()->update(['deleted_at' => $this->clock->now()]);
    $count = Observation::query()->count();

    $this->artisan('sample:seed')->assertExitCode(0);

    expect(Observation::query()->count())->toBe($count);
});

it('adds nothing on a second seed, and names the vault in the version of the set', function (): void {
    $before = vsaCounts();

    $this->artisan('sample:seed')->assertExitCode(0);

    expect(vsaCounts())->toBe($before)
        ->and(SampleDataRun::query()->latest('id')->firstOrFail()->seed_version)->toContain('wp18-2');
});

it('leaves a paper alone that a tester deleted: the next seed does not bring it back', function (): void {
    $item = VaultItem::query()->where('person_id', vsaChild()->id)->sole();
    $item->forceFill(['status' => 'deleted', 'deleted_at' => $this->clock->now()])->save();

    $this->artisan('sample:seed')->assertExitCode(0);

    expect(VaultItem::query()->where('person_id', vsaChild()->id)->sole()->status)->toBe('deleted');
});

it('takes everything in the vaults of the sample people away, bytes included, and nothing of a real person', function (): void {
    $real = Person::factory()->create(['is_sample' => false]);
    $paper = VaultPapers::paper($real, 2, ['title' => 'A real paper'], withBytes: true);
    Observation::factory()->create(['person_id' => $real->id]);
    $before = [];
    foreach (VAULT_SAMPLE_TABLES as $table) {
        $before[$table] = DB::table($table)->when(Schema::hasColumn($table, 'person_id'), fn ($rows) => $rows->where('person_id', $real->id))->count();
    }
    $before['vault_item_pages'] = 2;
    $before['critical_alerts'] = 0;
    // What a tester did since the seed.
    $patient = vsaPatient();
    $added = VaultPapers::paper($patient, 1, ['title' => 'Added by a tester'], withBytes: true);
    VaultPapers::upload($patient->user()->firstOrFail(), vsaChild(), [1], withBytes: true);
    VaultPapers::file($patient->id, 'nobody names me');
    VaultFixtures::hide($added);
    $value = Observation::factory()->critical()->create(['person_id' => $patient->id, 'vault_item_id' => $added->id]);
    $alert = CriticalAlert::factory()->create(['observation_id' => $value->id]);
    // A second danger that joined the alert, and a value that was hidden.
    $joined = Observation::factory()->critical()->create(['person_id' => $patient->id, 'folded_into_alert_id' => $alert->id]);
    PrivacyRule::factory()->create(['person_id' => $patient->id, 'item_type' => 'observation', 'item_id' => $joined->id]);
    $files = StoredFile::query()->whereNotNull('owner_person_id')->where('owner_person_id', '<>', $real->id)->get()->all();
    expect($files)->toHaveCount(8);

    vsaReset();

    $after = [];
    foreach (VAULT_SAMPLE_TABLES as $table) {
        $after[$table] = DB::table($table)->count();
    }
    expect($after)->toBe($before)
        ->and(StoredFile::query()->whereNotNull('owner_person_id')->orderBy('id')->pluck('id')->all())->toBe(collect(array_column(VaultPapers::filesOf($paper), 'id'))->sort()->values()->all())
        ->and(array_filter($files, VaultPapers::hasObject(...)))->toBe([])
        ->and(array_filter(VaultPapers::filesOf($paper), VaultPapers::hasObject(...)))->toHaveCount(2)
        ->and(DB::table('privacy_rules')->whereIn('item_type', ['vault_item', 'observation'])->count())->toBe(0)
        // The parent agreed for the child (WP-12), and whoever a consent names is kept, without any paper (plan-WP-07 decision 41).
        ->and(Person::query()->where('display_name', LoginsSample::DEPENDANT)->exists())->toBeTrue();
});

it('seeds the papers again after a reset', function (): void {
    $before = vsaCounts();
    expect($before['vault_items'])->toBe(4);
    vsaReset();
    expect(VaultItem::query()->count())->toBe(0);

    $this->artisan('sample:seed')->assertExitCode(0);

    expect(vsaCounts())->toBe($before);
});
