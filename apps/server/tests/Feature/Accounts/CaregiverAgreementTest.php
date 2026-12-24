<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Accounts\Actions\Consent\RecordConsent;
use App\Modules\Accounts\Models\AccountInvitation;
use App\Modules\Accounts\Models\CaregiverLink;
use App\Modules\Accounts\Support\CaregiverAgreement;
use App\Modules\Accounts\Support\CaregiverLists;
use Database\Seeders\Accounts\ConsentDocumentSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\BookingFixtures;
use Tests\Support\ConsentFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\PeopleFixtures;

uses(RefreshDatabase::class);

/*
 * plan-WP-08 decision 48 as corrected on 25 Dec 2026: the scope `bookings` opens the form and the recording of a booking only for
 * a caregiver whose link was agreed to on a text that says so. An agreement never grows because the text did.
 */

beforeEach(function (): void {
    $this->clock = FlowsFixtures::boot();
    BookingFixtures::shop();
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->covers = fn (User $caregiver): bool => app(CaregiverAgreement::class)->covers($caregiver->id, $this->person->id, CaregiverAgreement::CONSULT_FORM);
});

/** @return list<string> */
function caregiverTexts(): array
{
    return DB::table('consent_documents')->where('key', 'caregiver_link')->orderBy('version')->orderBy('locale')->get()
        ->map(fn (stdClass $row): string => "{$row->version} {$row->locale} {$row->status} {$row->purposes}")->all();
}

const CAREGIVER_TEXTS = [
    '1 bn retired {sharing}', '1 en retired {sharing}',
    '2 bn published {sharing,consult_form}', '2 en published {sharing,consult_form}',
];

it('publishes a second version that names the form and the recording, in both languages, and keeps the first as evidence', function (): void {
    expect(caregiverTexts())->toBe(CAREGIVER_TEXTS)
        ->and(ConsentFixtures::document('caregiver_link', 'en')->body)->toContain('form')->toContain('recording')
        ->and(ConsentFixtures::document('caregiver_link', 'bn')->body)->toContain('ফর্ম')->toContain('রেকর্ড');
});

it('brings the second version to a database that has the first, once, and leaves a draft of the office alone', function (): void {
    $before = function (): void {
        DB::statement('ALTER TABLE consent_documents DISABLE TRIGGER USER');
        DB::table('consent_documents')->where('key', 'caregiver_link')->where('version', 2)->delete();
        DB::table('consent_documents')->where('key', 'caregiver_link')->update(['status' => 'published']);
        DB::statement('ALTER TABLE consent_documents ENABLE TRIGGER USER');
    };
    $before();
    $this->seed(ConsentDocumentSeeder::class);
    $ids = DB::table('consent_documents')->orderBy('id')->pluck('id')->all();
    $this->seed(ConsentDocumentSeeder::class);
    expect(caregiverTexts())->toBe(CAREGIVER_TEXTS)->and(DB::table('consent_documents')->orderBy('id')->pluck('id')->all())->toBe($ids);

    $before();
    DB::table('consent_documents')->insert(['key' => 'caregiver_link', 'audience' => 'patient', 'purposes' => '{sharing}', 'version' => 2, 'locale' => 'bn',
        'title' => 'Draft', 'body' => 'Draft', 'is_required' => true, 'status' => 'draft']);
    $this->seed(ConsentDocumentSeeder::class);
    expect(caregiverTexts())->toBe(['1 bn published {sharing}', '1 en published {sharing}', '2 bn draft {sharing}']);
});

it('covers the form for a link agreed to on the second version, and for no other', function (): void {
    $caregiver = fn (?int $text): User => BookingFixtures::caregiver($this->person, ['bookings'], $text);
    [$new, $old, $none] = [$caregiver(2), $caregiver(1), $caregiver(null)];

    expect([($this->covers)($new), ($this->covers)($old), ($this->covers)($none), ($this->covers)($this->user)])->toBe([true, false, false, false]);

    // Agreed to again on the new text: from then on it is covered.
    BookingFixtures::agreed(CaregiverLink::query()->where('caregiver_user_id', $old->id)->sole(), 2);
    expect(($this->covers)($old))->toBeTrue();

    // A link that is over covers nothing, whether or not the hourly job was by.
    CaregiverLink::query()->where('caregiver_user_id', $new->id)->update(['valid_until' => $this->clock->now()->addDay()]);
    expect(($this->covers)($new))->toBeTrue();
    $this->clock->advance('2 days');
    expect(($this->covers)($new))->toBeFalse();
});

it('keeps an invitation sent on the first text on the first text, also when it is accepted after the second came', function (): void {
    $caregiver = BookingFixtures::caregiver($this->person, ['bookings'], null);
    $link = CaregiverLink::query()->where('caregiver_user_id', $caregiver->id)->sole();
    $invitation = AccountInvitation::factory()->create();
    DB::table('consent_records')->insert([
        'person_id' => $this->person->id, 'given_by_user_id' => $this->user->id, 'method' => 'in_app_tick', 'action' => 'given', 'context' => 'caregiver_link',
        'consent_document_id' => DB::table('consent_documents')->where(['key' => 'caregiver_link', 'version' => 1, 'locale' => 'bn'])->value('id'),
        'target_type' => 'account_invitation', 'target_id' => $invitation->id, 'recorded_at' => now(),
    ]);
    // The writer of the accept puts the consent of the invitation on the link.
    expect(app(RecordConsent::class)->carryToLink($invitation->id, $link))->not->toBeNull()
        ->and(($this->covers)($caregiver))->toBeFalse();
});

it('tells the person and the caregiver on the list of links why the form is closed', function (): void {
    $old = BookingFixtures::caregiver($this->person, ['bookings'], 1);
    BookingFixtures::caregiver($this->person, ['bookings'], 2);
    $payer = BookingFixtures::caregiver($this->person, ['payments'], 1);
    app()->forgetScopedInstances();
    $page = fn (User $viewer): array => app(CaregiverLists::class)->forPage($viewer);

    $closed = array_column($page($this->user)['given'], 'formClosed', 'linkId');
    expect($closed)->toHaveCount(3)
        ->and(array_keys($closed, true, true))->toBe([CaregiverLink::query()->where('caregiver_user_id', $old->id)->value('id')])
        ->and($page($old)['caringFor'][0]['formClosed'])->toBeTrue()
        ->and($page($payer)['caringFor'][0]['formClosed'])->toBeFalse();
});

it('tells the person on the page of the link, whatever is ticked', function (int $text, bool $closed): void {
    $caregiver = BookingFixtures::caregiver($this->person, ['payments'], $text);
    $link = CaregiverLink::query()->where('caregiver_user_id', $caregiver->id)->sole();
    PeopleFixtures::web($this->user);

    [, $props] = PeopleFixtures::page("/app/caregiver-links/{$link->id}");

    expect($props['link']['formClosed'])->toBe($closed);
})->with(['the first text' => [1, true], 'the second text' => [2, false]]);
