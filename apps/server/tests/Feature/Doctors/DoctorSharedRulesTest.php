<?php

declare(strict_types=1);

use App\Core\Files\Models\StoredFile;
use App\Core\Notify\Models\NotificationTemplate;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Models\User;
use App\Modules\Doctors\Enums\SwapCloseReason;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\DoctorCredential;
use App\Modules\Doctors\Models\DoctorDocumentType;
use App\Modules\Doctors\Models\DoctorSpeciality;
use App\Modules\Doctors\Models\DutyShift;
use App\Modules\Doctors\Models\DutyShiftMember;
use App\Modules\Doctors\Models\DutyShiftSwapRequest;
use App\Modules\Doctors\Models\Speciality;
use App\Modules\Doctors\Support\DoctorProblem;
use App\Modules\Doctors\Support\NotSelfRule;
use App\Modules\Doctors\Support\OwnDocumentWindow;
use App\Modules\Doctors\Support\RequiredDocuments;
use App\Modules\Doctors\Support\SwapRequests;
use App\Modules\Payments\Actions\Fees\CloseOpenOffer;
use App\Modules\Payments\Models\DoctorFeeOffer;
use Carbon\CarbonImmutable;
use Database\Factories\Doctors\DoctorCredentialFactory;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;
use Tests\Support\FactorsFixtures;

/*
 * The rules several groups of WP-11 ask the same way (plan-WP-11 decisions 14, 15, 20, 21, 30, 45; piece 1K-b): never
 * about oneself, which documents are missing, how long an own PDF is open, and the ends nobody decided.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
});

/** @param array<string, mixed> $values */
function wp11kb_paper(Doctor $doctor, string $type, string $status = 'verified', array $values = []): DoctorCredential
{
    return DoctorCredential::factory()->create(['doctor_id' => $doctor->id, 'type' => $type, 'number' => null, 'status' => $status, ...$values]);
}

/** @param Collection<int, DoctorDocumentType> $types @return list<string> */
function wp11kb_codes(Collection $types): array
{
    return array_values($types->pluck('code')->all());
}

describe('never about oneself', function (): void {
    it('knows the person by the login, the phone number and the staff BMDC number', function (Closure $make, bool $self): void {
        [$actor, $doctor] = $make();
        $rule = app(NotSelfRule::class);

        expect($rule->isSelf($actor, $doctor->id))->toBe($self);
        if ($self) {
            try {
                $rule->assertNotSelf($actor, $doctor->id);
                $this->fail('an own record was let through');
            } catch (DoctorProblem $e) {
                expect([$e->problem, $e->status])->toBe(['own_record', 403]);
            }
        } else {
            $rule->assertNotSelf($actor, $doctor->id);
        }
    })->with([
        'the same login' => [function (): array {
            $doctor = Doctor::factory()->create();

            return [$doctor->user, $doctor];
        }, true],
        'the same phone number on two logins' => [function (): array {
            $staff = AccessFixtures::staff(['ML']);
            $login = User::factory()->kind('doctor')->sample()->withPhone($staff->phone_enc)->create();

            return [$staff, Doctor::factory()->create(['user_id' => $login->id])];
        }, true],
        'the same BMDC number, written another way' => [fn (): array => [
            AccessFixtures::staff(['ML'], bmdc: 'SAMPLE-77-1'), Doctor::factory()->create(['bmdc_number' => 'SAMPLE-771']),
        ], true],
        'another person' => [fn (): array => [
            AccessFixtures::staff(['ML'], bmdc: 'A-1'), Doctor::factory()->create(['bmdc_number' => 'SAMPLE-771']),
        ], false],
        'two logins with no phone number are not one person' => [fn (): array => [
            User::factory()->kind('staff')->create(), Doctor::factory()->create(['user_id' => User::factory()->kind('doctor')->sample()->create()->id]),
        ], false],
    ]);
});

describe('the documents a doctor must have', function (): void {
    it('are the required types of the list, the specialist certificate only with a speciality other than general practice', function (bool $isGp, array $codes): void {
        $doctor = Doctor::factory()->applied()->create();
        DoctorSpeciality::factory()->create(['doctor_id' => $doctor->id, 'speciality_id' => Speciality::factory()->create(['is_gp' => $isGp])->id, 'is_primary' => true]);

        expect(wp11kb_codes(app(RequiredDocuments::class)->of($doctor->id)))->toBe($codes);
    })->with([
        'a general practitioner' => [true, ['bmdc_registration', 'degree_certificate', 'nid', 'background']],
        'a specialist' => [false, ['bmdc_registration', 'degree_certificate', 'nid', 'specialist_certificate', 'background']],
    ]);

    it('follow the admin: a type switched off is not asked, a new required one is', function (): void {
        $doctor = Doctor::factory()->applied()->create();
        DoctorDocumentType::query()->where('code', 'background')->sole()->update(['is_active' => false]);
        DoctorDocumentType::factory()->required()->create(['code' => 'police_check', 'sort' => 9]);

        expect(wp11kb_codes(app(RequiredDocuments::class)->of($doctor->id)))->toBe(['bmdc_registration', 'degree_certificate', 'nid', 'police_check']);
    });

    it('are there for sending when they wait or were accepted, not when they were refused', function (): void {
        $doctor = Doctor::factory()->applied()->create();
        wp11kb_paper($doctor, 'bmdc_registration', 'pending');
        wp11kb_paper($doctor, 'nid');
        wp11kb_paper($doctor, 'background', 'rejected');
        wp11kb_paper(Doctor::factory()->applied()->create(), 'degree_certificate');

        expect(wp11kb_codes(app(RequiredDocuments::class)->missingForSubmit($doctor->id)))->toBe(['degree_certificate', 'background']);
    });

    it('are there for an approval only when accepted, or accepted by this very decision, and the registration still runs', function (): void {
        $doctor = Doctor::factory()->applied()->create();
        $registration = wp11kb_paper($doctor, 'bmdc_registration', values: ['expires_on' => '2027-01-16']);
        wp11kb_paper($doctor, 'degree_certificate');
        wp11kb_paper($doctor, 'nid', 'pending');
        wp11kb_paper($doctor, 'background', 'pending');
        $documents = app(RequiredDocuments::class);

        expect(wp11kb_codes($documents->missingForApproval($doctor->id)))->toBe(['nid', 'background'])
            ->and(wp11kb_codes($documents->missingForApproval($doctor->id, ['nid', 'background'])))->toBe([]);

        // The last day of the registration is not in the future any more.
        $registration->update(['expires_on' => '2027-01-15']);
        expect(wp11kb_codes($documents->missingForApproval($doctor->id, ['nid', 'background'])))->toBe(['bmdc_registration']);
    });

    it('make a task for an approved doctor only, one for each type, and only for the types that doctor needs', function (): void {
        $documents = app(RequiredDocuments::class);
        $doctor = Doctor::factory()->create();
        foreach (['bmdc_registration', 'degree_certificate', 'nid'] as $type) {
            wp11kb_paper($doctor, $type);
        }
        wp11kb_paper($doctor, 'background', 'pending');
        Doctor::factory()->applied()->create();
        $rows = fn (?string $type = null, ?string $id = null): array => $documents->tasks($type, $id)->get()->map(fn (object $r): array => [$r->doctor_id, $r->type])->all();

        expect($rows())->toBe([[$doctor->id, 'background']])
            ->and($rows('nid'))->toBe([])
            ->and($rows('background', $doctor->id))->toHaveCount(1)
            ->and($rows(null, Doctor::factory()->create(['status' => 'suspended', 'is_bookable' => false])->id))->toBe([]);
    });
});

describe('an own PDF', function (): void {
    it('is open until the hours of the setting are over, closed at that very moment', function (): void {
        $file = StoredFile::query()->findOrFail(DoctorCredentialFactory::sampleFileId());
        DB::table('files')->where('id', $file->id)->update(['created_at' => '2027-01-15 06:00:00.5+00']);
        $file->refresh();
        $window = app(OwnDocumentWindow::class);

        $this->clock->set(CarbonImmutable::parse('2027-01-16 06:00:00.499999', 'UTC'));
        expect($window->openUntil($file)?->format('Y-m-d H:i:s.u'))->toBe('2027-01-16 06:00:00.500000');
        $this->clock->set(CarbonImmutable::parse('2027-01-16 06:00:00.5', 'UTC'));
        expect($window->openUntil($file))->toBeNull();
    });

    it('follows the setting at once, also for a file that is there already; 0 is never', function (): void {
        $file = StoredFile::query()->findOrFail(DoctorCredentialFactory::sampleFileId());
        DB::table('files')->where('id', $file->id)->update(['created_at' => '2027-01-15 04:00:00+00']);
        $file->refresh();
        $this->actingAs(User::factory()->create());
        FactorsFixtures::allowSettings();
        $save = fn (int $hours) => app(SettingsService::class)->set('doctors.own_document_open_hours', $hours, SettingScope::global(), 'test');
        $isOpen = fn (): bool => app(OwnDocumentWindow::class)->openUntil($file) !== null;

        expect($isOpen())->toBeTrue();
        $save(2);
        expect($isOpen())->toBeFalse();
        $save(3);
        expect($isOpen())->toBeTrue();
        $save(0);
        expect($isOpen())->toBeFalse();
    });
});

describe('the end of a swap request that nobody decided', function (): void {
    beforeEach(function (): void {
        foreach (['bn', 'en'] as $locale) {
            DB::table('notification_templates')->insert([
                'key' => 'doctor.shift_swap_closed', 'channel' => 'in_app', 'locale' => $locale, 'version' => 1, 'status' => 'published',
                'title' => 'Closed', 'body' => '{{date}} {{time}}', 'edited_by' => NotificationTemplate::SEEDED_BY,
            ]);
        }
        $this->actor = AccessFixtures::actor(['OPS']);
        $this->shift = DutyShift::factory()->create(['starts_at' => '2027-01-20 03:00:00+00', 'ends_at' => '2027-01-20 07:00:00+00']);
        $this->member = DutyShiftMember::factory()->create(['duty_shift_id' => $this->shift->id]);
        $this->colleague = Doctor::factory()->create();
        $this->request = DutyShiftSwapRequest::factory()->with($this->colleague)->create(['duty_shift_member_id' => $this->member->id]);
    });

    it('closes the request of a seat that goes, tells both doctors when the shift was, and frees the seat', function (): void {
        $other = DutyShiftSwapRequest::factory()->create();

        expect(app(SwapRequests::class)->closeForMember($this->member->id, $this->actor, SwapCloseReason::DoctorLeft))->toBe(1);
        $row = $this->request->fresh();
        expect([$row?->status, $row?->decided_by, $row?->decided_reason])->toBe(['closed', $this->actor->id, 'doctor left'])
            ->and($row?->decided_at?->format('Y-m-d H:i:s'))->toBe('2027-01-15 06:00:00')
            ->and($other->fresh()?->status)->toBe('open')
            ->and(AccessFixtures::audits('duty_swap.closed'))->toHaveCount(1)
            ->and(AccessFixtures::audits('duty_swap.closed')[0]->reason)->toBe('doctor left')
            ->and(DB::table('notifications')->where('template_key', 'doctor.shift_swap_closed')->pluck('user_id')->sort()->values()->all())
            ->toBe(collect([$this->member->doctor->user_id, $this->colleague->user_id])->sort()->values()->all())
            ->and(Crypt::decryptString((string) DB::table('notifications')->where('template_key', 'doctor.shift_swap_closed')->value('body_enc')))->toBe('20/01/2027 9:00 am');

        $this->member->delete();
        expect($row?->fresh()?->duty_shift_member_id)->toBeNull();
    });

    it('closes every open request of a cancelled shift and leaves an answered one alone', function (): void {
        $second = DutyShiftSwapRequest::factory()->create(['duty_shift_member_id' => DutyShiftMember::factory()->create(['duty_shift_id' => $this->shift->id])->id]);
        $done = DutyShiftSwapRequest::factory()->create(['duty_shift_member_id' => DutyShiftMember::factory()->create(['duty_shift_id' => $this->shift->id])->id, 'status' => 'withdrawn']);

        expect(app(SwapRequests::class)->closeForShift($this->shift->id, $this->actor))->toBe(2)
            ->and($second->fresh()?->decided_reason)->toBe('shift cancelled')
            ->and($done->fresh()?->status)->toBe('withdrawn')
            ->and(app(SwapRequests::class)->closeForShift($this->shift->id, $this->actor))->toBe(0);
    });

    it('lets a request expire when its shift starts, by the clock, with no name beside it', function (): void {
        $swaps = app(SwapRequests::class);
        $this->clock->set(CarbonImmutable::parse('2027-01-20 02:59:59.999999', 'UTC'));
        expect($swaps->expireStarted($this->shift->id))->toBe(0);
        $this->clock->set(CarbonImmutable::parse('2027-01-20 03:00:00', 'UTC'));
        expect($swaps->expireStarted($this->shift->id))->toBe(1);

        $row = $this->request->fresh();
        expect([$row?->status, $row?->decided_by, $row?->decided_reason])->toBe(['expired', null, null])
            ->and(AccessFixtures::audits('duty_swap.expired'))->toHaveCount(1);
    });

    it('keeps nothing and tells nobody when the change around it is taken back', function (): void {
        try {
            DB::transaction(function (): void {
                app(SwapRequests::class)->closeForMember($this->member->id, $this->actor, SwapCloseReason::SeatRemoved);
                throw new RuntimeException('taken back');
            });
        } catch (RuntimeException) {
        }

        expect($this->request->fresh()?->status)->toBe('open')
            ->and(AccessFixtures::audits('duty_swap.closed'))->toBe([])
            ->and(DB::table('notifications')->where('template_key', 'doctor.shift_swap_closed')->count())->toBe(0);
    });

    it('stands when the words of the notice are not there yet', function (): void {
        DB::table('notification_templates')->where('key', 'doctor.shift_swap_closed')->update(['status' => 'retired']);

        expect(app(SwapRequests::class)->closeForMember($this->member->id, $this->actor, SwapCloseReason::SeatRemoved))->toBe(1);
    });
});

describe('the fee offer of a rejected application', function (): void {
    it('is taken back once, in the name of the reviewer', function (): void {
        $doctor = Doctor::factory()->applied()->create();
        $offer = DoctorFeeOffer::factory()->create(['doctor_id' => $doctor->id]);
        $other = DoctorFeeOffer::factory()->create();
        $reviewer = AccessFixtures::actor(['ML']);
        $close = app(CloseOpenOffer::class);

        expect($close->handle($doctor->id, $reviewer))->toBeTrue();
        $row = $offer->fresh();
        expect([$row?->status, $row?->answered_by, $row?->answer_reason, $row?->fee_taka])->toBe(['withdrawn', $reviewer->id, 'application rejected', 600])
            ->and($row?->answered_at?->format('Y-m-d H:i:s'))->toBe('2027-01-15 06:00:00')
            ->and($other->fresh()?->status)->toBe('open')
            ->and(AccessFixtures::audits('fee_offer.withdrawn'))->toHaveCount(1)
            ->and($close->handle($doctor->id, $reviewer))->toBeFalse()
            ->and(AccessFixtures::audits('fee_offer.withdrawn'))->toHaveCount(1);
    });
});
