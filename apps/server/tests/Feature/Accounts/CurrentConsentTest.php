<?php

declare(strict_types=1);

use App\Modules\Accounts\Actions\Consent\AiListeningStatus;
use App\Modules\Accounts\Actions\ConsentStatus;
use App\Modules\Calls\Actions\OpenConsult;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\FlowsFixtures;

uses(RefreshDatabase::class);

/*
 * Speed package: a booking asks once whether the sign-up consent of the person is current, and hands the answer on to the consult.
 * What it hands on is CurrentConsent and no yes or no: it names the person, and only ConsentStatus makes one (RulesTest).
 */

beforeEach(function (): void {
    FlowsFixtures::boot();
    BookingFixtures::shop();
    [, $this->person] = BookingFixtures::signedUp();
    [, $this->other] = BookingFixtures::signedUp();
});

it('is given for a person whose consent is current, with the person and the versions it found', function (): void {
    $consent = app(ConsentStatus::class)->currentConsentOf($this->person->id);
    $versions = DB::table('consent_documents')->where('key', 'signup_required')->where('status', 'published')->where('audience', 'patient')->max('version');

    expect($consent?->personId)->toBe($this->person->id)
        ->and($consent?->versions)->toBe(['signup_required' => (int) $versions]);
});

it('is null exactly when the consent is not current', function (): void {
    $status = app(ConsentStatus::class);
    DB::table('consent_documents')->where('key', 'signup_required')->update(['status' => 'retired']);

    expect($status->currentConsentOf($this->person->id))->toBeNull()
        ->and($status->isCurrentFor($this->person->id))->toBeFalse();
});

it('gives the AI the same answer with it and without it, and asks for the texts only without it', function (): void {
    $listening = app(AiListeningStatus::class);
    $consent = app(ConsentStatus::class)->currentConsentOf($this->person->id);
    $texts = function (Closure $ask): array {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $answer = $ask();

        return [$answer, count(array_filter(DB::getQueryLog(), fn (array $one): bool => str_contains($one['query'], 'consent_documents')))];
    };

    expect($texts(fn (): bool => $listening->allowed($this->person->id)))->toBe([true, 1])
        ->and($texts(fn (): bool => $listening->allowed($this->person->id, $consent)))->toBe([true, 0]);
});

it('never turns a choice of the person into a yes: AI listening that was turned off stays off', function (): void {
    $consent = app(ConsentStatus::class)->currentConsentOf($this->person->id);
    $row = (array) DB::table('consent_records')->where('person_id', $this->person->id)->where('key', 'signup_required')->whereNull('purpose')->orderByDesc('recorded_at')->first();
    DB::table('consent_records')->insert(['id' => (string) Str::uuid7(), 'purpose' => AiListeningStatus::PURPOSE, 'action' => 'withdrawn'] + $row);

    expect(app(AiListeningStatus::class)->allowed($this->person->id, $consent))->toBeFalse();
});

it('is refused for another person, by the AI question and by the consult', function (): void {
    $consent = app(ConsentStatus::class)->currentConsentOf($this->other->id);
    $doctor = CalendarFixtures::doctor();
    $speciality = (string) DB::table('doctor_specialities')->where('doctor_id', $doctor)->value('speciality_id');

    expect(fn () => app(AiListeningStatus::class)->allowed($this->person->id, $consent))->toThrow(LogicException::class)
        ->and(fn () => app(OpenConsult::class)->handle((string) Str::uuid7(), $this->person->id, $doctor, $speciality, 'scheduled', 'video', 'new', consent: $consent))->toThrow(LogicException::class)
        ->and(DB::table('consults')->count())->toBe(0);
});
