<?php

declare(strict_types=1);

use App\Modules\Booking\DataRights\BookingSection;
use App\Modules\Booking\Models\Referral;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\DeletionFixtures;
use Tests\Support\ErasureFixtures;
use Tests\Support\ReferralFixtures as R;
use Tests\Support\RightsFixtures;

/*
 * plan-WP-12 decisions 43 and 48: the referrals of a person stand in the copy of their data with the reason, which their own page shows
 * them, and a deletion keeps them with the consult they come from: part of the health record.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    DeletionFixtures::everythingIsBuilt();
    BookingFixtures::shop();
    [$this->user, $this->person] = BookingFixtures::signedUp();
    DB::table('persons')->where('id', $this->person->id)->update(['preferred_language' => 'en']);
    $this->referral = R::waits(R::over($this->user, $this->person, CalendarFixtures::doctor()), CalendarFixtures::doctor());
});

afterEach(fn () => RightsFixtures::cleanFiles());

it('is in the copy with who, whom, why and what came of it, and nobody else has it', function (): void {
    [$other, $person] = BookingFixtures::signedUp();
    $copy = function ($user, $person): array {
        [, $job] = RightsFixtures::export($user, $person);
        $zip = RightsFixtures::zip((string) $job->file_id);

        return [html_entity_decode(implode("\n", $zip), ENT_QUOTES | ENT_HTML5), array_values(array_filter(array_column(json_decode($zip['data.json'], true, flags: JSON_THROW_ON_ERROR)['entry'], 'resource'),
            fn (array $one): bool => $one['resourceType'] === 'ServiceRequest'))];
    };
    [$all, $requests] = $copy($this->user, $this->person);

    expect($all)->toContain('Sent to another doctor')->toContain(R::REASON)->toContain('waits for your answer')
        ->and($requests)->toHaveCount(1)
        ->and($requests[0])->toMatchArray(['id' => $this->referral->id, 'status' => 'draft', 'intent' => 'proposal', 'subject' => ['reference' => "Patient/{$this->person->id}"]])
        ->and($requests[0]['reasonCode'][0]['text'])->toBe(R::REASON)
        ->and($copy($other, $person)[1])->toBe([]);
});

it('is kept at a deletion, and the outcome says so', function (): void {
    expect(app(BookingSection::class)->tables())->toContain('referrals');
    $request = ErasureFixtures::run(ErasureFixtures::due($this->clock, $this->person));

    expect(ErasureFixtures::outcome($request)['referrals'])->toBe(['1 kept (part of the health record, retention.health_records.years_after_last_activity, plan-WP-12 decision 48)'])
        ->and(Referral::query()->count())->toBe(1);
});
