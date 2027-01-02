<?php

declare(strict_types=1);

use App\Core\DataRights\ErasureContext;
use App\Core\DataRights\ErasureRun;
use App\Core\DataRights\ExportBundle;
use App\Core\DataRights\PersonDataRegistry;
use App\Modules\Support\DataRights\SupportSection;
use App\Modules\Support\Models\Review;
use App\Modules\Support\Support\SupportRetentionDoor;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\ComplaintFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\RatingFixtures;
use Tests\Support\SupportFixtures;

/* Reviews in the copy of somebody's data, at a deletion and at the end of their years (plan-WP-15 decisions 39, 40 and 43). */

beforeEach(function (): void {
    $this->clock = SupportFixtures::boot();
    $this->patient = SupportFixtures::patient();
    $this->office = SupportFixtures::staff();
    $this->person = ComplaintFixtures::person($this->patient);
});

function wp15cErase(string $personId, ?string $loginId): void
{
    app(PersonDataRegistry::class)->section(SupportSection::KEY)?->erase($personId, new ErasureContext(new ErasureRun('data_rights', 'data_rights.deletion_request', '60 days', (string) Str::uuid7(), $personId), $personId, $loginId));
}

it('gives the author their words, and a child the stars alone', function (): void {
    $child = PeopleFixtures::dependant(PeopleFixtures::group($this->person));
    [$own] = RatingFixtures::consult($this->patient);
    [$hers] = RatingFixtures::consult($this->patient, personId: $child->id);
    Review::factory()->create(['consult_id' => $own->id, 'author_user_id' => $this->patient->id, 'rating' => 2, 'comment_enc' => 'He came late.']);
    Review::factory()->create(['consult_id' => $hers->id, 'author_user_id' => $this->patient->id, 'rating' => 4, 'comment_enc' => 'Kind to her.']);
    Review::factory()->byDoctor()->create(['consult_id' => $own->id, 'comment_enc' => 'The line broke.']);

    $copy = function (string $personId): string {
        $bundle = new ExportBundle;
        app(PersonDataRegistry::class)->section(SupportSection::KEY)?->export($personId, $bundle);

        return (string) json_encode($bundle->sections(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    };
    expect($copy($this->person->id))->toContain('He came late.')->toContain('Kind to her.')->toContain('2 / 5')->toContain('review_state.waiting')->not->toContain('The line broke.')
        ->and($copy($child->id))->toContain('4 / 5')->not->toContain('Kind to her.')->not->toContain('2 / 5');
});

it('deletes the words of somebody who goes, also about a child, and keeps the stars', function (): void {
    $child = PeopleFixtures::dependant(PeopleFixtures::group($this->person));
    [$own] = RatingFixtures::consult($this->patient);
    [$hers] = RatingFixtures::consult($this->patient, personId: $child->id);
    foreach ([$own, $hers] as $consult) {
        Review::factory()->approvedBy($this->office)->create(['consult_id' => $consult->id, 'author_user_id' => $this->patient->id, 'comment_enc' => 'Words of mine.']);
    }
    $other = Review::factory()->create();

    wp15cErase($child->id, null);
    $row = fn (string $consult): array => (array) DB::table('reviews')->where('consult_id', $consult)->first(['rating', 'status', 'comment', 'comment_enc']);
    expect($row($hers->id))->toBe(['rating' => 5, 'status' => 'approved', 'comment' => null, 'comment_enc' => null])->and($row($own->id)['comment'])->toBe('Words of mine.');

    wp15cErase($this->person->id, $this->patient->id);
    expect($row($own->id))->toBe(['rating' => 5, 'status' => 'approved', 'comment' => null, 'comment_enc' => null])->and($other->refresh()->comment_enc)->not->toBeNull();
});

it('ends one after its years, and never one under a legal hold', function (): void {
    $consults = array_map(fn (): array => RatingFixtures::consult($this->patient), [1, 2]);
    $old = Review::factory()->create(['consult_id' => $consults[0][0]->id, 'author_user_id' => $this->patient->id, 'created_at' => '2021-01-01 06:00+00']);
    $young = Review::factory()->create(['consult_id' => $consults[1][0]->id, 'author_user_id' => $this->patient->id]);
    $hold = DB::table('legal_holds')->insertGetId(['person_id' => $this->person->id, 'reason' => 'A court asked us to keep all of it', 'placed_by' => $this->office->id, 'placed_at' => now()->format('Y-m-d H:i:sP')]);

    expect(app(SupportRetentionDoor::class)->endReview($old->id))->toBeFalse();
    DB::table('legal_holds')->where('id', $hold)->update(['released_at' => DB::raw('now()'), 'released_by' => $this->office->id, 'release_reason' => 'The court is done']);
    expect(app(SupportRetentionDoor::class)->endReview($old->id))->toBeTrue()->and(app(SupportRetentionDoor::class)->endReview($old->id))->toBeFalse();
    schemaRefuses(fn () => app(SupportRetentionDoor::class)->endReview($young->id), 'less than a year ago');
});
