<?php

declare(strict_types=1);

use App\Core\Files\FileStore;
use App\Core\Files\Models\StoredFile;
use App\Core\Files\ObjectPath;
use App\Core\Settings\SettingsService;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Models\IntakeForm;
use App\Modules\Booking\Models\VoiceNote;
use App\Modules\Booking\Support\BookingAccess;
use App\Modules\Calls\Models\Consult;
use App\Modules\Foundation\SignIn\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\BookingFixtures;
use Tests\Support\BookingPagesContract;
use Tests\Support\FlowsFixtures;
use Tests\Support\HelperFixtures;
use Tests\Support\OfficeFixtures;
use Tests\Support\RosterFixtures;

uses(RefreshDatabase::class);

/*
 * The doctor's own bookings (plan-WP-12 decisions 6, 24 and 27; RL-01, RL-07): one day of them, one of them with its form, and the
 * recording. Group C builds ReadIntake: a stand-in answers here.
 */

beforeEach(function (): void {
    $this->clock = FlowsFixtures::boot();
    BookingFixtures::shop();
    [$this->user, $this->person] = BookingFixtures::signedUp();
    DB::table('persons')->where('id', $this->person->id)->update(['sex' => 'female']);
    $this->doctor = RosterFixtures::doctor(['DUT'], 'Farhana Haque');
    $this->login = RosterFixtures::login($this->doctor);
    $this->signIn = fn () => OfficeFixtures::signIn($this->login, Surface::Console);
    ($this->signIn)();
    $this->list = fn (string $query = ''): array => OfficeFixtures::props("/console/bookings{$query}");
    $this->ids = fn (string $query = ''): array => array_map(fn (array $row): string => basename($row['url']), ($this->list)($query)['bookings']['data']);
});

/** A booking of this doctor in this state. */
function wp12a_d_state(string $status, string $start): Booking
{
    return OfficeFixtures::row(test()->person->id, test()->user->id, test()->doctor->id, $status, $start);
}

/** A recording of this booking, stored for real. */
function wp12a_d_voice(Booking $booking): string
{
    $file = app(FileStore::class)->storeGenerated(ObjectPath::prescription((string) Str::uuid7(), 1), 'OggS sound of a cough', 'audio/ogg');
    VoiceNote::factory()->create(['booking_id' => $booking->id, 'file_id' => $file->id, 'duration_s' => 42]);

    return $file->id;
}

it('shows the bookings of today, soonest first, and every field of the contract', function (): void {
    $late = OfficeFixtures::confirmed($this->user, $this->person->id, $this->doctor->id, '2027-01-15 17:00');
    $soon = OfficeFixtures::confirmed($this->user, $this->person->id, $this->doctor->id, '2027-01-15 15:00');
    IntakeForm::factory()->create(['booking_id' => $soon->id, 'submitted_by' => $this->user->id]);
    VoiceNote::factory()->create(['booking_id' => $late->id]);
    $props = ($this->list)();

    expect(BookingPagesContract::mismatchesFor('console/bookings/index', $props))->toBe([])
        ->and($props['day'])->toBe('2027-01-15')
        ->and($props['bookings']['data'][0])->toBe([
            'patientName' => 'Rahima Begum', 'patientAge' => 36, 'patientSex' => 'female', 'startsAt' => '2027-01-15T09:00:00Z', 'endsAt' => '2027-01-15T09:30:00Z',
            'mode' => 'video', 'label' => $soon->label, 'status' => 'confirmed', 'waitsForYes' => false, 'asksAloud' => false, 'hasForm' => true, 'hasVoice' => false, 'url' => "/console/bookings/{$soon->id}",
            'cannotComeUrl' => "/console/bookings/{$soon->id}/pass-doctors",
        ])
        ->and($props['bookings']['data'][1])->toMatchArray(['hasForm' => false, 'hasVoice' => true, 'url' => "/console/bookings/{$late->id}"]);
});

it('goes by the day in Dhaka, and shows today for a day it cannot read', function (): void {
    $night = OfficeFixtures::confirmed($this->user, $this->person->id, $this->doctor->id, '2027-01-17 00:00');
    $evening = OfficeFixtures::confirmed($this->user, $this->person->id, $this->doctor->id, '2027-01-17 23:30');
    OfficeFixtures::confirmed($this->user, $this->person->id, $this->doctor->id, '2027-01-18 00:00');

    expect(($this->ids)('?day=2027-01-17'))->toBe([$night->id, $evening->id]);
    foreach (['?day=2027-02-30', '?day=x', '?day[]=2027-01-17', '?day='] as $query) {
        expect(($this->list)($query))->toMatchArray(['day' => '2027-01-15']);
    }
});

it('counts the age on the day of the consult', function (string $born, ?int $age): void {
    OfficeFixtures::confirmed($this->user, $this->person->id, $this->doctor->id, '2027-01-17 00:15');
    // Afterwards: who is erased can book nothing any more.
    DB::table('persons')->where('id', $this->person->id)->update($born === '' ? ['birth_date' => null, 'erased_at' => now()] : ['birth_date' => $born]);

    expect(($this->list)('?day=2027-01-17')['bookings']['data'][0]['patientAge'])->toBe($age);
})->with(['the birthday itself' => ['1990-01-17', 37], 'the day after' => ['1990-01-18', 36], 'under one' => ['2026-12-01', 0], 'nobody knows' => ['', null]]);

it('agrees with the rule for one booking in every state, in the list and on the page', function (string $status, bool $reads): void {
    OfficeFixtures::standInIntake();
    $booking = wp12a_d_state($status, '2027-01-15 11:00');

    expect(app(BookingAccess::class)->doctorMayRead($this->doctor->id, $booking))->toBe($reads)
        ->and(($this->ids)())->toBe($reads ? [$booking->id] : [])
        ->and(OfficeFixtures::visit("/console/bookings/{$booking->id}")->status())->toBe($reads ? 200 : 404);
})->with([
    ['pending_payment', false], ['confirmed', true], ['in_queue', false], ['assigned', true], ['in_call', true], ['completed', true],
    ['cancelled', false], ['no_show_patient', false], ['no_show_doctor', false], ['expired', false],
]);

it('keeps one that is done for the days after it was closed, and then for nobody', function (?string $closed, string $last, string $over): void {
    OfficeFixtures::standInIntake();
    $booking = wp12a_d_state('completed', '2027-01-15 11:00');
    if ($closed !== null) {
        Consult::factory()->create(['booking_id' => $booking->id, 'person_id' => $this->person->id, 'doctor_id' => $this->doctor->id, 'closed_at' => $closed]);
    }
    foreach ([[$last, true], [$over, false]] as [$at, $reads]) {
        $this->clock->set($at);
        ($this->signIn)();
        expect(($this->ids)('?day=2027-01-15'))->toBe($reads ? [$booking->id] : [])
            ->and(OfficeFixtures::visit("/console/bookings/{$booking->id}")->status())->toBe($reads ? 200 : 404);
    }
})->with([
    // access.consult_window_days is 14.
    'closed on the next day' => ['2027-01-16 05:00:00+00', '2027-01-30 05:00:00', '2027-01-30 05:00:01'],
    'nobody closed it' => [null, '2027-01-29 05:00:00', '2027-01-29 05:00:01'],
]);

it('closes a consult nobody ever closed after the days of the rule, except while the call runs', function (string $status, bool $staysOpen): void {
    OfficeFixtures::standInIntake();
    $booking = wp12a_d_state($status, '2027-01-15 11:00');
    $fileId = wp12a_d_voice($booking);
    // Day 14 to the second, the second after it, day 16. The start is 05:00 UTC.
    foreach (['2027-01-29 05:00:00' => true, '2027-01-29 05:00:01' => $staysOpen, '2027-01-31 05:00:00' => $staysOpen] as $at => $reads) {
        $this->clock->set($at);
        ($this->signIn)();
        $link = app(FileStore::class)->link(StoredFile::query()->findOrFail($fileId), 'console.bookings.voice-notes.show');
        expect(($this->ids)('?day=2027-01-15'))->toBe($reads ? [$booking->id] : [])
            ->and(OfficeFixtures::visit("/console/bookings/{$booking->id}")->status())->toBe($reads ? 200 : 404)
            ->and(OfficeFixtures::visit($link)->baseResponse->getStatusCode())->toBe($reads ? 200 : 404)
            ->and(app(BookingAccess::class)->doctorMayRead($this->doctor->id, $booking))->toBe($reads);
    }
})->with([['confirmed', false], ['assigned', false], ['in_call', true]]);

it('says in one sentence why a doctor who is not approved now sees nobody, and shows them again after the return', function (string $status): void {
    $booking = OfficeFixtures::confirmed($this->user, $this->person->id, $this->doctor->id, '2027-01-15 15:00');
    expect(($this->list)()['isApproved'])->toBeTrue()->and(($this->list)()['officePhone'])->toBeNull()->and(($this->ids)())->toBe([$booking->id]);

    DB::table('doctors')->where('id', $this->doctor->id)->update(['status' => $status, 'is_bookable' => false]);
    $props = ($this->list)();
    expect(BookingPagesContract::mismatchesFor('console/bookings/index', $props))->toBe([])
        ->and($props['isApproved'])->toBeFalse()
        ->and($props['officePhone'])->toBe(app(SettingsService::class)->get('brand.support_phone'))
        ->and($props['bookings']['data'])->toBe([])
        ->and($props['bookings']['links']['next'])->toBeNull();

    DB::table('doctors')->where('id', $this->doctor->id)->update(['status' => 'approved']);
    expect(($this->ids)())->toBe([$booking->id]);
})->with(['suspended', 'left']);

it('names the health worker who made the booking with the patient, and nobody on any other one', function (): void {
    $booking = OfficeFixtures::confirmed($this->user, $this->person->id, $this->doctor->id, '2027-01-15 15:00');
    OfficeFixtures::standInIntake();
    ($this->signIn)();
    expect(OfficeFixtures::props("/console/bookings/{$booking->id}"))->not->toHaveKey('helpedBy');

    $booking->forceFill(['assisted_by_user_id' => HelperFixtures::worker()->id])->save();
    OfficeFixtures::agreed($booking);
    $props = OfficeFixtures::props("/console/bookings/{$booking->id}");
    expect($props['helpedBy'])->toBe('Rina Helper')->and(BookingPagesContract::mismatchesFor('console/bookings/show', $props))->toBe([]);
});

it('shows no booking of a colleague', function (): void {
    $other = RosterFixtures::doctor(['DUT'], 'Somebody Else');
    OfficeFixtures::confirmed($this->user, $this->person->id, $other->id, '2027-01-15 15:00');

    expect(($this->ids)())->toBe([]);
});

it('costs the same number of questions for twenty rows as for two', function (): void {
    foreach (range(0, 21) as $at) {
        wp12a_d_state('confirmed', sprintf('2027-01-17 %02d:%02d', intdiv($at, 2) + 8, ($at % 2) * 30));
    }
    $count = function (int $limit): int {
        DB::enableQueryLog();
        DB::flushQueryLog();
        expect(($this->ids)("?day=2027-01-17&limit={$limit}"))->toHaveCount($limit);

        return count(DB::getQueryLog());
    };
    $count(2);

    expect($count(20))->toBe($count(2));
    $first = ($this->list)('?day=2027-01-17')['bookings'];
    expect($first['data'])->toHaveCount(20)->and(OfficeFixtures::props((string) $first['links']['next'])['bookings']['data'])->toHaveCount(2);
});

describe('one booking', function (): void {
    beforeEach(function (): void {
        $this->booking = OfficeFixtures::confirmed($this->user, $this->person->id, $this->doctor->id, '2027-01-17 09:00');
        $this->url = "/console/bookings/{$this->booking->id}";
    });

    it('shows what the patient wrote and said, no phone and no price, and writes the access log at every look', function (): void {
        $fileId = wp12a_d_voice($this->booking);
        OfficeFixtures::standInIntake(voice: ['id' => (string) Str::uuid7(), 'fileId' => $fileId, 'seconds' => 42, 'recordedAt' => '2027-01-15T05:00:00Z']);
        $props = OfficeFixtures::props($this->url);
        $body = (string) OfficeFixtures::visit($this->url)->getContent();

        expect(BookingPagesContract::mismatchesFor('console/bookings/show', $props))->toBe([])
            ->and($props['answers'])->toBe([['question' => 'wrong', 'answer' => 'Jhor and kashi since Monday']])
            ->and($props['questions'])->toHaveCount(1)
            ->and($props['voice'])->toMatchArray(['seconds' => 42, 'recordedAt' => '2027-01-15T05:00:00Z'])
            ->and($props['listUrl'])->toBe('/console/bookings?day=2027-01-17')
            ->and($body)->not->toContain(substr((string) $this->user->refresh()->phone_enc, 4))->not->toContain('feeTaka')->not->toContain($this->booking->number)
            ->and(OfficeFixtures::reads($this->login))->toBe(array_fill(0, 2, [$this->person->id, 'consult', OfficeFixtures::reads($this->login)[0][2], $this->booking->id]));
    });

    it('shows no question when nobody filled in the form, and no recording that is gone', function (): void {
        $fileId = wp12a_d_voice($this->booking);
        app(FileStore::class)->delete(StoredFile::query()->findOrFail($fileId), 'test');
        OfficeFixtures::standInIntake(filled: false, voice: ['id' => (string) Str::uuid7(), 'fileId' => $fileId, 'seconds' => 42, 'recordedAt' => '2027-01-15T05:00:00Z']);

        expect(OfficeFixtures::props($this->url))->toMatchArray(['questions' => [], 'answers' => [], 'voice' => null]);
    });

    it('says that the patient can still write until the consult begins, and not from then on', function (): void {
        OfficeFixtures::standInIntake(filled: false);
        $this->clock->set('2027-01-17 02:59:59');
        ($this->signIn)();
        expect(OfficeFixtures::props($this->url)['patientCanWrite'])->toBeTrue();

        $this->clock->set('2027-01-17 03:00:00');
        expect(OfficeFixtures::props($this->url)['patientCanWrite'])->toBeFalse();
    });

    it('plays the recording through a signed link, and writes the access log at every play', function (): void {
        $fileId = wp12a_d_voice($this->booking);
        $link = app(FileStore::class)->link(StoredFile::query()->findOrFail($fileId), 'console.bookings.voice-notes.show');
        $answer = OfficeFixtures::visit($link)->assertOk();

        expect($answer->streamedContent())->toBe('OggS sound of a cough')
            ->and($answer->headers->get('Content-Type'))->toBe('audio/ogg')
            ->and($answer->headers->get('Cache-Control'))->toContain('no-store')
            ->and(OfficeFixtures::reads($this->login))->toHaveCount(1);
        OfficeFixtures::visit($link)->assertOk();
        expect(OfficeFixtures::reads($this->login))->toHaveCount(2);
    });

    it('opens nothing for a doctor who is not approved now, also behind a link that was made before', function (string $status): void {
        OfficeFixtures::standInIntake();
        $fileId = wp12a_d_voice($this->booking);
        $link = app(FileStore::class)->link(StoredFile::query()->findOrFail($fileId), 'console.bookings.voice-notes.show');
        DB::table('doctors')->where('id', $this->doctor->id)->update(['status' => $status, 'is_bookable' => false]);

        expect(OfficeFixtures::visit($this->url)->status())->toBe(404)
            ->and(OfficeFixtures::visit($link)->status())->toBe(404)
            ->and(OfficeFixtures::reads())->toBe([]);
    })->with(['suspended', 'left']);

    it('stays open for a doctor whose registration has ended: what was theirs to read stays theirs for the days of the rule', function (): void {
        OfficeFixtures::standInIntake();
        DB::table('doctors')->where('id', $this->doctor->id)->update(['credentials_valid_until' => '2027-01-14', 'is_bookable' => false]);

        expect(OfficeFixtures::visit($this->url)->status())->toBe(200)->and(($this->ids)('?day=2027-01-17'))->toBe([$this->booking->id]);
    });

    it('asks again behind a link that still lives: cancelled, given to a colleague, another login', function (Closure $given): void {
        $fileId = wp12a_d_voice($this->booking);
        $link = app(FileStore::class)->link(StoredFile::query()->findOrFail($fileId), 'console.bookings.voice-notes.show');
        $unknown = app(FileStore::class)->link(StoredFile::query()->findOrFail(VoiceNote::factory()->create()->file_id), 'console.bookings.voice-notes.show');
        $given();

        expect(OfficeFixtures::visit($link)->status())->toBe(404)
            ->and(OfficeFixtures::visit($unknown)->status())->toBe(404)
            ->and(OfficeFixtures::reads())->toBe([]);
    })->with([
        'cancelled' => [fn () => DB::table('bookings')->where('id', test()->booking->id)->update(['status' => 'cancelled', 'cancelled_at' => now()])],
        'a colleague' => [fn () => OfficeFixtures::signIn(RosterFixtures::login(RosterFixtures::doctor(['DUT'], 'Somebody Else')), Surface::Console)],
    ]);

    it('refuses a link without its signature or after its time, whichever file it names', function (): void {
        $fileId = wp12a_d_voice($this->booking);
        $link = app(FileStore::class)->link(StoredFile::query()->findOrFail($fileId), 'console.bookings.voice-notes.show');

        $asked = [OfficeFixtures::visit("/console/bookings/voice-notes/{$fileId}")->status(), OfficeFixtures::visit('/console/bookings/voice-notes/'.Str::uuid7())->status(), OfficeFixtures::visit($link.'0')->status()];
        $this->clock->advance('2 hours');
        ($this->signIn)();
        expect([...$asked, OfficeFixtures::visit($link)->status()])->toBe([403, 403, 403, 403])->and(OfficeFixtures::reads())->toBe([]);
    });
});
