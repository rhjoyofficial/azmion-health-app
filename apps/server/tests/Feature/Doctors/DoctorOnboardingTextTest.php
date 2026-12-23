<?php

declare(strict_types=1);

use App\Modules\Accounts\Actions\ConsentStatus;
use App\Modules\Accounts\Support\ConsentPages;
use App\Modules\Doctors\Support\DoctorConsentStatus;
use Database\Seeders\Accounts\ConsentDocumentSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;
use Tests\Support\FactorsFixtures;

/*
 * The text every doctor accepts before an application is sent (plan-WP-11 decision 9; piece 1K-b): one published row for
 * each language, for doctors only.
 */

beforeEach(function (): void {
    AccessFixtures::boot();
});

it('is seeded once, in Bangla and English, as a legal draft', function (): void {
    $this->seed(ConsentDocumentSeeder::class);
    $rows = DB::table('consent_documents')->where('key', DoctorConsentStatus::DOCUMENT_KEY)->orderBy('locale')->get();

    expect($rows->pluck('locale')->all())->toBe(['bn', 'en'])
        ->and(app(DoctorConsentStatus::class)->currentVersion())->toBe(1);
    foreach ($rows as $row) {
        expect([$row->audience, $row->purposes, $row->version, $row->is_required, $row->signup_tick, $row->status])
            ->toBe(['doctor', '{terms,recording,ai_listening}', 1, true, null, 'published'])
            ->and($row->body)->toStartWith(ConsentPages::DRAFT_MARK)
            ->and($row->body)->not->toMatch('/[০-৯]/u');
    }
});

it('is never shown to a patient', function (): void {
    $keys = array_map(fn (object $d): string => $d->key, array_values([...app(ConsentStatus::class)->current('bn')]));

    expect($keys)->toEqualCanonicalizing(['signup_required', 'signup_optional'])
        ->and(app(ConsentStatus::class)->isCurrent(FactorsFixtures::user()))->toBeFalse();
});
