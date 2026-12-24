<?php

declare(strict_types=1);

use App\Core\Audit\AuditLogger;
use App\Core\State\StatusChangedOutsideTransition;
use App\Core\State\TransitionRefused;
use App\Models\User;
use App\Modules\Doctors\Enums\CredentialStatus;
use App\Modules\Doctors\Enums\DoctorStatus;
use App\Modules\Doctors\Enums\DutyAvailability;
use App\Modules\Doctors\Enums\ExceptionKind;
use App\Modules\Doctors\Enums\MemberRole;
use App\Modules\Doctors\Enums\ShiftKind;
use App\Modules\Doctors\Enums\ShiftStatus;
use App\Modules\Doctors\Enums\SlotStatus;
use App\Modules\Doctors\Events\DoctorApproved;
use App\Modules\Doctors\Events\DoctorScheduleClashFound;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\DoctorConsentRecord;
use App\Modules\Doctors\Models\DoctorCredential;
use App\Modules\Doctors\Models\DoctorCredentialFile;
use App\Modules\Doctors\Models\DoctorDocumentType;
use App\Modules\Doctors\Models\DutyShift;
use App\Modules\Doctors\Models\DutyShiftMember;
use App\Modules\Doctors\Models\DutyShiftSwapRequest;
use App\Modules\Doctors\Models\ScheduleException;
use App\Modules\Doctors\Models\Speciality;
use App\Modules\Doctors\Support\DoctorConsentStatus;
use App\Modules\Payments\Models\DoctorFeeOffer;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Support\AccessFixtures;
use Tests\Support\FactorsFixtures;

/*
 * The words, the moves and the reach of the doctor records (plan-WP-11 decisions 4, 7, 9, 40, 43, 45, 46, 52; piece 1K-b).
 * The moves are written out as the plan says them and every other pair is tried too. The reach is what a route binding and
 * a list may find: no key alone opens every row, because a supervisor holds the roster key as a doctor.
 */

beforeEach(function (): void {
    AccessFixtures::boot();
});

/** @return list<string> the values a CHECK of the database allows, sorted */
function wp11kb_check(string $constraint): array
{
    $text = DB::selectOne('SELECT pg_get_constraintdef(oid) AS d FROM pg_constraint WHERE conname = ?', [$constraint]);
    preg_match_all("/'([a-z_]+)'::text/", $text === null ? '' : $text->d, $found);
    sort($found[1]);

    return $found[1];
}

/** A doctor row on a doctor login that holds these roles. @param list<string> $roles @param array<string, mixed> $values */
function wp11kb_doctor(array $roles = [], array $values = []): Doctor
{
    return Doctor::factory()->create(['user_id' => FactorsFixtures::user($roles, kind: 'doctor')->id, ...$values]);
}

/** @return list<string> the ids of $class this login reaches, sorted. @param class-string<Model> $class */
function wp11kb_reach(string $class, ?User $user): array
{
    /** @var list<string> $ids */
    $ids = $class::query()->visibleTo($user)->pluck('id')->sort()->values()->all();

    return $ids;
}

/** @return array<string, mixed> */
function wp11kb_audited(Model $subject): array
{
    return json_decode((string) DB::table('audit_logs')->where('subject_id', $subject->getKey())->orderByDesc('occurred_at')->orderByDesc('id')->value('after'), true);
}

it('knows the same words as the database', function (string $enum, string $constraint): void {
    $values = array_column($enum::cases(), 'value');
    sort($values);

    expect($values)->toBe(wp11kb_check($constraint))->not->toBe([]);
})->with([
    [DoctorStatus::class, 'doctors_status_check'],
    [CredentialStatus::class, 'doctor_credentials_status_check'],
    [ExceptionKind::class, 'schedule_exceptions_kind_check'],
    [SlotStatus::class, 'slots_status_check'],
    [ShiftKind::class, 'duty_shifts_kind_check'],
    [ShiftStatus::class, 'duty_shifts_status_check'],
    [DutyAvailability::class, 'duty_shift_members_availability_check'],
    [MemberRole::class, 'duty_shift_members_role_check'],
]);

it('names the rate setting the database asks for with each kind of shift, and the role of each seat', function (string $code): void {
    $kind = ShiftKind::from($code);
    $shift = DutyShift::factory()->create([
        'kind' => $kind->value, 'rate_setting_key' => $kind->rateSettingKey(),
        'speciality_id' => $kind === ShiftKind::Speciality ? Speciality::factory() : null,
    ]);

    expect($shift->exists)->toBeTrue()
        ->and(DB::table('setting_definitions')->where('key', $kind->rateSettingKey())->exists())->toBeTrue()
        ->and(DB::table('roles')->whereIn('code', array_map(fn (MemberRole $r): string => $r->roleCode(), MemberRole::cases()))->where('account_kind', 'doctor')->count())->toBe(2);
})->with(['instant_gp', 'speciality', 'chat_review']);

it('names the document types the program itself knows as the migration seeds them', function (): void {
    expect(DoctorDocumentType::query()->where('is_system', true)->pluck('code')->all())->toBe([DoctorDocumentType::BMDC_REGISTRATION])
        ->and(DoctorDocumentType::query()->where('code', DoctorDocumentType::NID)->sole()->has_number)->toBeFalse()
        ->and(DoctorDocumentType::query()->where('code', DoctorDocumentType::SPECIALIST_CERTIFICATE)->sole()->required_when)->toBe(DoctorDocumentType::NON_GP_SPECIALITY)
        ->and(DoctorDocumentType::query()->where('code', DoctorDocumentType::NID)->sole()->accepts)->toBe(['image/jpeg', 'image/png', 'application/pdf']);
});

describe('the status of a doctor', function (): void {
    it('moves along the ways of the plan and no other', function (string $from): void {
        $allowed = [
            'draft' => ['applied'],
            'applied' => ['approved', 'changes_requested', 'rejected', 'under_review'],
            'under_review' => ['approved', 'changes_requested', 'rejected'],
            'changes_requested' => ['applied'],
            'rejected' => ['applied'],
            'approved' => ['left', 'suspended'],
            'suspended' => ['approved', 'left'],
            'left' => [],
        ][$from];
        $went = [];
        foreach (DoctorStatus::values() as $to) {
            $doctor = Doctor::factory()->create(['status' => $from, 'is_bookable' => false]);
            // Who applies has the day of it, written with the move (doctors_applied_submitted_check).
            $to === 'applied' && $doctor->fill(['submitted_at' => '2027-01-15 05:00:00+00']);
            try {
                $doctor->transitionTo($to, 'a reason');
                $went[] = $to;
            } catch (TransitionRefused) {
                expect($doctor->fresh()?->status)->toBe($from);
            }
        }
        sort($went);

        expect($went)->toBe($allowed);
    })->with(['draft', 'applied', 'under_review', 'changes_requested', 'approved', 'rejected', 'suspended', 'left']);

    it('writes who, why and when beside each move, and takes no other way', function (): void {
        $doctor = Doctor::factory()->create(['status' => 'under_review', 'is_bookable' => false]);
        $reviewer = AccessFixtures::actor(['ML']);

        $doctor->transitionTo(DoctorStatus::Rejected, 'The certificate could not be read.', $reviewer);

        $row = $doctor->statusHistory()->sole();
        expect([$row->from_status, $row->to_status, $row->changed_by, $row->reason, $row->changed_at->toIso8601ZuluString()])
            ->toBe(['under_review', 'rejected', $reviewer->id, 'The certificate could not be read.', '2027-01-15T06:00:00Z'])
            ->and(fn () => $doctor->update(['status' => 'approved']))->toThrow(StatusChangedOutsideTransition::class)
            ->and($doctor->fresh()?->status)->toBe('rejected');
    });

    it('starts a real doctor as a draft only, a sample doctor anywhere', function (): void {
        foreach (DoctorStatus::values() as $status) {
            $values = ['status' => $status, 'is_bookable' => false, 'bmdc_number' => 'A-'.random_int(10000, 99999)];
            if ($status === 'draft') {
                expect(Doctor::factory()->create([...$values, 'is_sample' => false])->status)->toBe('draft');
            } else {
                expect(fn () => Doctor::factory()->create([...$values, 'is_sample' => false]))->toThrow(StatusChangedOutsideTransition::class);
            }
            unset($values['bmdc_number']);
            expect(Doctor::factory()->create($values)->status)->toBe($status);
        }
    });
});

describe('the duty status of a seat', function (): void {
    it('moves as the plan says and no other way, each move in duty_status_events', function (string $from, array $allowed): void {
        $went = [];
        foreach (DutyAvailability::cases() as $to) {
            $member = DutyShiftMember::factory()->create();
            DB::table('duty_shift_members')->where('id', $member->id)->update(['availability' => $from]);
            try {
                $member->fresh()?->transitionTo($to);
                $went[] = $to->value;
                expect($member->statusEvents()->sole()->only(['from_status', 'to_status']))->toBe(['from_status' => $from, 'to_status' => $to->value]);
            } catch (TransitionRefused) {
                expect($member->statusEvents()->count())->toBe(0);
            }
        }
        sort($went);

        expect($went)->toBe($allowed);
    })->with([
        ['off', ['available']],
        ['available', ['away', 'busy', 'off']],
        ['away', ['available', 'off']],
        ['busy', ['available', 'away', 'off']],
    ]);

    it('starts off', function (): void {
        expect(fn () => DutyShiftMember::factory()->create(['availability' => 'available']))->toThrow(StatusChangedOutsideTransition::class);
    });
});

it('calls a shift live and running by its marks and the clock, never by the status alone', function (array $values, bool $live, bool $running): void {
    $now = CarbonImmutable::parse('2027-01-15 06:00:00');
    $shift = DutyShift::factory()->make(['starts_at' => $now->subHour(), 'ends_at' => $now->addHour(), 'published_at' => $now->subDay(), ...$values]);

    expect($shift->isLive())->toBe($live)->and($shift->isRunningAt($now))->toBe($running);
})->with([
    'planned, inside its times (the tick is late)' => [['status' => 'planned'], true, true],
    'active' => [['status' => 'active'], true, true],
    'a draft' => [['status' => 'planned', 'published_at' => null], false, false],
    'closed' => [['status' => 'closed'], false, false],
    'cancelled' => [['status' => 'cancelled'], false, false],
    'starts now' => [['starts_at' => '2027-01-15 06:00:00', 'status' => 'planned'], true, true],
    'ends now' => [['ends_at' => '2027-01-15 06:00:00', 'status' => 'active'], true, false],
    'later' => [['starts_at' => '2027-01-15 06:00:01', 'status' => 'planned'], true, false],
]);

describe('who reaches a row', function (): void {
    it('opens the doctor rows to staff with a key of the doctor pages, a login to its own, nobody else', function (): void {
        $own = wp11kb_doctor();
        $other = wp11kb_doctor(['DOC', 'SUP']);
        $all = [$own->id, $other->id];
        sort($all);

        expect(wp11kb_reach(Doctor::class, FactorsFixtures::user(['ML'], kind: 'staff')))->toBe($all)
            ->and(wp11kb_reach(Doctor::class, FactorsFixtures::user(['FIN'], kind: 'staff')))->toBe([])
            ->and(wp11kb_reach(Doctor::class, $own->user))->toBe([$own->id])
            // The supervisor holds doctors.roster.manage, as a doctor.
            ->and(wp11kb_reach(Doctor::class, $other->user))->toBe([$other->id])
            ->and(wp11kb_reach(Doctor::class, FactorsFixtures::user(['PAT'], kind: 'patient')))->toBe([])
            ->and(wp11kb_reach(Doctor::class, null))->toBe([]);

        DB::table('doctors')->where('id', $own->id)->update(['is_bookable' => false, 'credentials_valid_until' => null]);
        DB::table('doctors')->where('id', $own->id)->update(['status' => 'draft', 'erased_at' => '2027-01-15 06:00:00+00']);
        expect(wp11kb_reach(Doctor::class, $own->user))->toBe([]);
    });

    it('opens the rows of one doctor to that login and to staff with the key of that screen', function (Closure $make, string $role, string $without): void {
        $own = wp11kb_doctor(['DOC']);
        $mine = $make($own);
        $theirs = $make(wp11kb_doctor(['DOC']));
        $all = [$mine->id, $theirs->id];
        sort($all);

        expect(wp11kb_reach($mine::class, $own->user))->toBe([$mine->id])
            ->and(wp11kb_reach($mine::class, FactorsFixtures::user([$role], kind: 'staff')))->toBe($all)
            ->and(wp11kb_reach($mine::class, FactorsFixtures::user([$without], kind: 'staff')))->toBe([])
            ->and(wp11kb_reach($mine::class, null))->toBe([]);
    })->with([
        'a document' => [fn (Doctor $d) => DoctorCredential::factory()->create(['doctor_id' => $d->id]), 'ML', 'OPS'],
        'a leave' => [fn (Doctor $d) => ScheduleException::factory()->create(['doctor_id' => $d->id]), 'OPS', 'FIN'],
        'a fee offer' => [fn (Doctor $d) => DoctorFeeOffer::factory()->create(['doctor_id' => $d->id]), 'ADM', 'OPS'],
    ]);

    it('shows a doctor the published shifts with an own seat and never a draft', function (): void {
        $doctor = wp11kb_doctor(['DOC', 'DUT', 'SUP']);
        $published = DutyShift::factory()->create(['published_at' => CarbonImmutable::now()]);
        $draft = DutyShift::factory()->create(['starts_at' => '2027-02-01 03:00:00', 'ends_at' => '2027-02-01 07:00:00']);
        $foreign = DutyShift::factory()->create(['published_at' => CarbonImmutable::now(), 'starts_at' => '2027-02-02 03:00:00', 'ends_at' => '2027-02-02 07:00:00']);
        foreach ([$published, $draft] as $shift) {
            DutyShiftMember::factory()->supervisor()->create(['duty_shift_id' => $shift->id, 'doctor_id' => $doctor->id]);
        }
        $colleague = DutyShiftMember::factory()->create(['duty_shift_id' => $published->id]);
        $elsewhere = DutyShiftMember::factory()->create(['duty_shift_id' => $foreign->id]);

        expect(wp11kb_reach(DutyShift::class, $doctor->user))->toBe([$published->id])
            ->and(wp11kb_reach(DutyShiftMember::class, $doctor->user))->toContain($colleague->id)->not->toContain($elsewhere->id)->toHaveCount(2)
            ->and(wp11kb_reach(DutyShift::class, FactorsFixtures::user(['OPS'], kind: 'staff')))->toHaveCount(3)
            ->and(wp11kb_reach(DutyShift::class, FactorsFixtures::user(['FIN'], kind: 'staff')))->toBe([]);
    });

    it('shows a swap request to the one who asks, the named colleague, the supervisor of that shift and the planners', function (): void {
        $supervisor = wp11kb_doctor(['DOC', 'SUP']);
        $asks = wp11kb_doctor(['DOC', 'DUT']);
        $named = wp11kb_doctor(['DOC', 'DUT']);
        $bystander = wp11kb_doctor(['DOC', 'DUT']);
        $shift = DutyShift::factory()->create(['published_at' => CarbonImmutable::now()]);
        DutyShiftMember::factory()->supervisor()->create(['duty_shift_id' => $shift->id, 'doctor_id' => $supervisor->id]);
        DutyShiftMember::factory()->create(['duty_shift_id' => $shift->id, 'doctor_id' => $bystander->id]);
        $seat = DutyShiftMember::factory()->create(['duty_shift_id' => $shift->id, 'doctor_id' => $asks->id]);
        $request = DutyShiftSwapRequest::factory()->with($named)->create(['duty_shift_member_id' => $seat->id]);

        foreach ([$supervisor->user, $asks->user, $named->user, FactorsFixtures::user(['ML'], kind: 'staff')] as $reader) {
            expect(wp11kb_reach(DutyShiftSwapRequest::class, $reader))->toBe([$request->id]);
        }
        foreach ([$bystander->user, FactorsFixtures::user(['FIN'], kind: 'staff'), null] as $stranger) {
            expect(wp11kb_reach(DutyShiftSwapRequest::class, $stranger))->toBe([]);
        }
    });

    it('opens a speciality to who manages it or sets its fee, a document type to the first only', function (): void {
        $speciality = Speciality::factory()->create();
        $manager = FactorsFixtures::user(['ML'], kind: 'staff');

        expect(wp11kb_reach(Speciality::class, $manager))->toContain($speciality->id)
            ->and(wp11kb_reach(DoctorDocumentType::class, $manager))->toHaveCount(6)
            ->and(wp11kb_reach(Speciality::class, wp11kb_doctor(['DOC'])->user))->toBe([])
            ->and(wp11kb_reach(DoctorDocumentType::class, wp11kb_doctor(['DOC'])->user))->toBe([]);
    });
});

describe('what the audit log may hold', function (): void {
    it('keeps the BMDC number in clear, a name, a number to call and free text only as a hash, the payout account not at all', function (): void {
        $doctor = Doctor::factory()->create();
        app(AuditLogger::class)->audit('doctor.profile_updated', $doctor, [], [
            'bmdc_number' => 'SAMPLE-1', 'languages' => ['bn'], 'is_hidden' => true, 'full_name' => 'Dr. Marker', 'contact_phone' => '+8801700000001',
            'bio_en' => 'Marker bio', 'pending_bio_bn' => 'Marker bio', 'payout_account_enc' => 'bKash 017',
        ]);

        $after = wp11kb_audited($doctor);
        expect($after['bmdc_number'])->toBe('SAMPLE-1')->and($after['languages'])->toBe(['bn'])->and($after['is_hidden'])->toBeTrue()
            ->and($after['payout_account_enc'])->toBe(AuditLogger::CHANGED)
            ->and(json_encode($after))->not->toContain('Marker')->not->toContain('+8801')->not->toContain('bKash');
    });

    it('keeps a document number only by its last three characters', function (?string $number, ?string $masked): void {
        $credential = DoctorCredential::factory()->create(['number' => $number]);
        expect($credential->maskedNumber())->toBe($masked);
        if ($number === null) {
            return;
        }

        app(AuditLogger::class)->audit('doctor_credential.uploaded', $credential, [], ['number' => $number, 'number_masked' => $credential->maskedNumber(), 'expires_on' => '2030-12-31']);
        $after = wp11kb_audited($credential);
        expect($after['number_masked'])->toBe($masked)->and($after['expires_on'])->toBe('2030-12-31')
            ->and($after['number'])->toStartWith(AuditLogger::HMAC_PREFIX);
    })->with([['A-54321', '...321'], ['321', '...'], [null, null]]);
});

describe('the onboarding consent', function (): void {
    beforeEach(function (): void {
        // The seeded text steps aside: one published text per key and language. Versions far above any seeded one.
        DB::table('consent_documents')->where('key', DoctorConsentStatus::DOCUMENT_KEY)->where('status', 'published')->update(['status' => 'retired']);
        $this->text = fn (int $version, string $locale = 'en', string $key = DoctorConsentStatus::DOCUMENT_KEY): string => (string) DB::table('consent_documents')->insertGetId([
            'key' => $key, 'audience' => 'doctor', 'purposes' => '{terms,recording,ai_listening}', 'version' => $version, 'locale' => $locale,
            'title' => 'Text', 'body' => 'Text', 'is_required' => true, 'status' => 'published', 'published_at' => '2027-01-01 00:00:00+00',
            'published_by' => User::factory()->kind('staff')->create()->id,
        ]);
        $this->retire = fn (string $id) => DB::table('consent_documents')->where('id', $id)->update(['status' => 'retired']);
        $this->status = app(DoctorConsentStatus::class);
    });

    it('is current when the newest row says yes to the newest version, in either language', function (): void {
        $doctor = Doctor::factory()->create();
        ($this->text)(901);
        $bangla = ($this->text)(901, 'bn');
        expect($this->status->isCurrent($doctor->id))->toBeFalse();

        DoctorConsentRecord::factory()->create(['doctor_id' => $doctor->id, 'consent_document_id' => $bangla]);

        expect($this->status->currentVersion())->toBe(901)->and($this->status->isCurrent($doctor->id))->toBeTrue()
            ->and($this->status->isCurrent(Doctor::factory()->create()->id))->toBeFalse();
    });

    it('is no longer current after a newer version, after a withdrawal, and never by another text', function (): void {
        $doctor = Doctor::factory()->create();
        $first = ($this->text)(901);
        DoctorConsentRecord::factory()->create(['doctor_id' => $doctor->id, 'consent_document_id' => $first, 'recorded_at' => '2027-01-15 06:00:00+00']);
        DoctorConsentRecord::factory()->create(['doctor_id' => $doctor->id, 'consent_document_id' => ($this->text)(950, 'en', 'doctor_other'), 'recorded_at' => '2027-01-15 06:30:00+00']);
        expect($this->status->isCurrent($doctor->id))->toBeTrue();

        DoctorConsentRecord::factory()->create(['doctor_id' => $doctor->id, 'consent_document_id' => $first, 'action' => 'withdrawn', 'recorded_at' => '2027-01-15 07:00:00+00']);
        expect($this->status->isCurrent($doctor->id))->toBeFalse();

        DoctorConsentRecord::factory()->create(['doctor_id' => $doctor->id, 'consent_document_id' => $first, 'recorded_at' => '2027-01-15 08:00:00+00']);
        expect($this->status->isCurrent($doctor->id))->toBeTrue();
        ($this->retire)($first);
        ($this->text)(902);
        expect($this->status->isCurrent($doctor->id))->toBeFalse();
    });

    it('is never current while no text is published', function (): void {
        $doctor = Doctor::factory()->create();
        $text = ($this->text)(901);
        DoctorConsentRecord::factory()->create(['doctor_id' => $doctor->id, 'consent_document_id' => $text]);
        DB::table('consent_documents')->where('key', DoctorConsentStatus::DOCUMENT_KEY)->update(['status' => 'retired']);

        expect($this->status->currentVersion())->toBeNull()->and($this->status->isCurrent($doctor->id))->toBeFalse();
    });
});

it('lists the pages of a document in order', function (): void {
    $credential = DoctorCredential::factory()->create();
    $second = DoctorCredentialFile::factory()->create(['credential_id' => $credential->id, 'sort' => 2]);
    $first = DoctorCredentialFile::factory()->create(['credential_id' => $credential->id]);

    expect($credential->pages->pluck('id')->all())->toBe([$first->id, $second->id])
        ->and($credential->documentType->code)->toBe('bmdc_registration');
});

it('tells its events only after the commit, and names only the causes of a clash the plan names', function (): void {
    $told = [];
    Event::listen(DoctorApproved::class, function (DoctorApproved $e) use (&$told): void {
        $told[] = $e->doctorId;
    });

    DB::transaction(function () use (&$told): void {
        event(new DoctorApproved('d-1', 'u-1'));
        expect($told)->toBe([]);
    });
    try {
        DB::transaction(function (): void {
            event(new DoctorApproved('d-2', 'u-1'));
            throw new RuntimeException('rolled back');
        });
    } catch (RuntimeException) {
    }

    expect($told)->toBe(['d-1'])
        ->and((new DoctorScheduleClashFound('d-1', 'leave', ['s-1']))->slotIds)->toBe(['s-1'])
        ->and(fn () => new DoctorScheduleClashFound('d-1', 'holiday', []))->toThrow(InvalidArgumentException::class);
});
