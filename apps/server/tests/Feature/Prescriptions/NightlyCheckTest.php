<?php

declare(strict_types=1);

use App\Modules\Prescriptions\Models\Prescription;
use App\Modules\Prescriptions\Models\PrescriptionVersion;
use Database\Factories\Prescriptions\IngredientFactory;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Tests\Support\RxFixtures;

/*
 * `prescriptions:verify` (plan-WP-17 decision 23): it finds what somebody changed in the database behind our back, with every guard of the
 * database switched off, and it says so without a word of the prescription.
 */

beforeEach(function (): void {
    Storage::fake('local');
    $this->clock = RxFixtures::bootWithRoles();
    RxFixtures::rules(['paracetamol']);
    IngredientFactory::named('paracetamol');
    [$this->consult, $this->doctor] = RxFixtures::writing();
    $this->prescription = RxFixtures::signed($this->consult);
    $this->version = $this->prescription->current_version_id;
});

/** @param  array<string, mixed>  $values */
function behindOurBack(string $versionId, array $values): void
{
    DB::statement('SET LOCAL session_replication_role = replica');
    DB::table('prescription_versions')->where('id', $versionId)->update($values);
    DB::statement('SET LOCAL session_replication_role = origin');
}

it('is content with what we signed and cancelled ourselves', function (): void {
    expect(Artisan::call('prescriptions:verify'))->toBe(0)
        ->and(Artisan::output())->toContain('1 signatures, 0 cancels');

    RxFixtures::post("/console/prescriptions/{$this->prescription->id}/cancel", ['reason' => 'She must not take it'])->assertOk();
    expect(Artisan::call('prescriptions:verify'))->toBe(0)
        ->and(Artisan::output())->toContain('1 signatures, 1 cancels');
});

it('finds changed words, changed hashes and a seal of another version', function (string $what): void {
    $other = PrescriptionVersion::query()->findOrFail(RxFixtures::signed(RxFixtures::writing()[0])->current_version_id);
    $false = json_encode(['format' => 1, 'diagnosis' => 'Something else'], JSON_THROW_ON_ERROR);
    behindOurBack($this->version, match ($what) {
        'the words of the patient' => ['patient_words_enc' => encrypt($false, false)],
        'words and hash together' => ['patient_words_enc' => encrypt($false, false), 'content_hash' => DB::raw("decode('".hash('sha256', $false)."', 'hex')")],
        'the words of the record' => ['record_words_enc' => encrypt($false, false)],
        'the seal' => ['seal' => DB::raw("(SELECT seal FROM prescription_versions WHERE id = '{$other->id}')")],
        default => ['seal_key_id' => 'nobody'],
    });
    Log::spy();

    expect(Artisan::call('prescriptions:verify'))->toBe(1);
    expect(Artisan::output())->toContain($this->version)->not->toContain($other->id)->not->toContain('Something else');
    Log::shouldHaveReceived('critical')->once();
})->with(['the words of the patient', 'words and hash together', 'the words of the record', 'the seal', 'the number of the key']);

it('finds a cancelled prescription that was made valid again, which no seal can tell', function (): void {
    RxFixtures::post("/console/prescriptions/{$this->prescription->id}/cancel", ['reason' => 'She must not take it'])->assertOk();
    behindOurBack($this->version, ['status' => 'signed', 'cancelled_at' => null, 'cancelled_by' => null, 'cancel_reason' => null]);

    expect(Artisan::call('prescriptions:verify'))->toBe(1)
        ->and(Artisan::output())->toContain("version {$this->version}: was cancelled and is signed now");
});

it('writes the hashes of the day into a file, and no word', function (): void {
    Artisan::call('prescriptions:verify');
    $files = Storage::disk('local')->files('rx-seals');
    $version = PrescriptionVersion::query()->findOrFail($this->version);

    expect($files)->toHaveCount(1)
        ->and(Storage::disk('local')->get($files[0]))->toBe("{$version->id} {$version->seal_key_id} ".bin2hex((string) $version->content_hash).' '.bin2hex((string) $version->record_hash)."\n");

    $this->clock->advance('2 days');
    Artisan::call('prescriptions:verify');
    expect(Storage::disk('local')->files('rx-seals'))->toHaveCount(1);
});

it('looks only at the signatures since a day when asked, and refuses what is no day', function (): void {
    $tomorrow = $this->clock->now()->addDays(2)->format('Y-m-d');
    expect(Artisan::call('prescriptions:verify', ['--since' => $tomorrow]))->toBe(0)
        ->and(Artisan::output())->toContain('0 signatures')
        ->and(Artisan::call('prescriptions:verify', ['--since' => 'yesterday']))->toBe(2);
});

it('deletes the drafts only with a yes, and never a signed prescription', function (): void {
    [$consult] = RxFixtures::writing();
    RxFixtures::save($consult, [RxFixtures::lineInput()])->assertOk();

    expect(Artisan::call('prescriptions:drop-drafts'))->toBe(0)
        ->and(Artisan::output())->toContain('Never signed: 1. Signed once: 1.')
        ->and(Prescription::query()->count())->toBe(2);

    Artisan::call('prescriptions:drop-drafts', ['--yes' => true]);
    expect(Prescription::query()->sole()->id)->toBe($this->prescription->id);
});
