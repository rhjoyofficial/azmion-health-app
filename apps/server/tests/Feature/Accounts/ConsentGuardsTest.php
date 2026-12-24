<?php

declare(strict_types=1);

use App\Core\Auth\Contracts\StepUpGate;
use App\Modules\Accounts\Actions\Consent\PublishConsentText;
use App\Modules\Accounts\Actions\ConsentStatus;
use App\Modules\Accounts\Jobs\ConsentVersionCheckJob;
use App\Modules\Accounts\Models\ConsentDocument;
use App\Modules\Accounts\Support\ConsentLogReader;
use App\Modules\Accounts\Support\ConsentTexts;
use App\Modules\Foundation\Actions\DuplicateRole;
use App\Modules\Foundation\Models\UserRole;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AccessFixtures;
use Tests\Support\ConsentFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\PeopleFixtures;

/*
 * Guards of the consent group that no test saw (review of group C, "Guards taken out one at a time"): each case is red
 * when its one guard is taken out. The two person locks (a dependant's renewal, the AI listening switch) are races and
 * stand in AccountsConsentRaceTest.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
});

it('asks operations for a reason whatever admin role they held before: a role that was taken away counts for nothing', function (): void {
    $staff = AccessFixtures::staff(['OPS']);
    $admin = UserRole::factory()->code('ADM')->create(['user_id' => $staff->id]);
    $reader = app(ConsentLogReader::class);
    expect($reader->needsReason($staff))->toBeFalse();

    DB::table('user_roles')->where('id', $admin->id)->update(['revoked_at' => $this->clock->now()->format('Y-m-d H:i:s.uP')]);

    expect($reader->needsReason($staff))->toBeTrue();
});

it('does not count a role for one area or speciality as the whole role', function (): void {
    $staff = AccessFixtures::staff(['OPS']);
    UserRole::factory()->code('ADM')->create(['user_id' => $staff->id, 'scope_type' => 'area', 'scope_id' => (string) Str::uuid7()]);

    expect(app(ConsentLogReader::class)->needsReason($staff))->toBeTrue();
});

it('counts a copied operations role as operations: it reads, with a reason', function (): void {
    $copy = app(DuplicateRole::class)->handle(AccessFixtures::actor(['ADM']), AccessFixtures::role('OPS'), 'OPSNIGHT', 'রাতের অপারেশনস', 'Night operations', 'A narrower operations role');
    $staff = AccessFixtures::staff(['OPSNIGHT']);

    expect($copy->code)->toBe('OPSNIGHT')->and(app(ConsentLogReader::class)->needsReason($staff))->toBeTrue();
});

it('asks the fresh step-up in the Action itself, not on its route alone', function (): void {
    $admin = AccessFixtures::actor(['ADM']);
    foreach (['bn', 'en'] as $locale) {
        ConsentDocument::factory()->create(['key' => 'family_membership', 'version' => 2, 'locale' => $locale, 'signup_tick' => null, 'is_required' => ConsentFixtures::document('family_membership')->is_required,
            'purposes' => ['sharing'], 'title' => "Title {$locale}", 'body' => "Words {$locale}"]);
    }
    $version = ConsentTexts::draftVersion(ConsentTexts::rowVersions(ConsentDocument::query()->where(['key' => 'family_membership', 'version' => 2])->get()->toBase()));
    $publish = fn (bool $fresh): ?string => AccessFixtures::problem(function () use ($admin, $version, $fresh): void {
        app()->instance(StepUpGate::class, new readonly class($fresh) implements StepUpGate
        {
            public function __construct(private bool $fresh) {}

            public function isFresh(): bool
            {
                return $this->fresh;
            }
        });
        app(PublishConsentText::class)->handle($admin, 'family_membership', 2, $version, 'Signed off');
    });

    expect($publish(false))->toBe('step_up_required')
        ->and(ConsentFixtures::document('family_membership')->version)->toBe(1)
        ->and($publish(true))->toBeNull()
        ->and(ConsentFixtures::document('family_membership')->version)->toBe(2);
});

it('repairs the flag of an account whose own profile is deleted: a consent of a deleted profile lets nobody through', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    app()->call([new ConsentVersionCheckJob, 'handle']);
    expect($user->refresh()->consent_check_due)->toBeFalse();

    DB::table('persons')->where('id', $person->id)->update(['deleted_at' => $this->clock->now()->format('Y-m-d H:i:s.uP')]);
    app()->call([new ConsentVersionCheckJob, 'handle']);

    expect($user->refresh()->consent_check_due)->toBeTrue();
});

it('calls everybody due while no required text is published (the list a manager is led through)', function (): void {
    [$holder, $own] = PeopleFixtures::patient();
    $child = PeopleFixtures::dependant(PeopleFixtures::group($own));
    FlowsFixtures::consent($holder, $child->id);
    $status = app(ConsentStatus::class);
    expect($status->dueAmong([$own->id, $child->id]))->toBe([]);

    DB::table('consent_documents')->where('key', 'signup_required')->update(['status' => 'retired']);

    expect($status->dueAmong([$child->id, $own->id]))->toBe([$child->id, $own->id]);
});

it('keeps every answer about a consent out of the caches of the app', function (): void {
    [$holder, $own] = PeopleFixtures::patient();
    $headers = [...PeopleFixtures::app($holder, stepUp: true), 'Idempotency-Key' => (string) Str::uuid7()];
    $row = (string) DB::table('consent_current')->where('person_id', $own->id)->where('key', 'signup_optional')->value('consent_record_id');

    $answers = [
        PeopleFixtures::api('POST', '/api/v1/me/consents', ['ticks' => ['signup_required' => true], 'versions' => ['signup_required' => 1], 'shownLocale' => 'en'], $headers)->assertCreated(),
        PeopleFixtures::api('PUT', "/api/v1/profiles/{$own->id}/ai-listening", ['enabled' => false], $headers)->assertOk(),
        PeopleFixtures::api('POST', "/api/v1/me/consents/{$row}/withdraw", [], $headers)->assertOk(),
    ];

    foreach ($answers as $answer) {
        expect((string) $answer->headers->get('Cache-Control'))->toContain('no-store');
    }
});
