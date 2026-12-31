<?php

declare(strict_types=1);

use App\Core\Notify\Models\Notification;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Models\User;
use App\Modules\Doctors\Jobs\ReconcileDoctorSlotsJob;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\Speciality;
use App\Modules\Payments\Actions\Fees\AnswerFeeOffer;
use App\Modules\Payments\Actions\Fees\ProposeFee;
use App\Modules\Payments\Actions\Fees\SetFee;
use App\Modules\Payments\Actions\Fees\WithdrawFeeOffer;
use App\Modules\Payments\Actions\Fees\WithdrawFutureFee;
use App\Modules\Payments\Models\DoctorFeeOffer;
use App\Modules\Payments\Models\FeeSchedule;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Tests\Support\AccessFixtures;
use Tests\Support\FactorsFixtures;
use Tests\Support\FeeFixtures;
use Tests\Support\OfferTemplates;

/*
 * The talk about a doctor's fee: offer, another offer, yes or no (plan-WP-11 decision 30; Joy's D11). The describe "the
 * state table" has one case per line of the table of decision 30.
 */

// The database lets a price go only before its day by the real clock, and an offer reaches 366 days ahead at the most: in January 2028 the clock below has to move.
const FEEC_OFFER_DAY = '2028-01-10';
const FEEC_OFFER_DAY_START = '2028-01-09 18:00:00.000000';
const FEEC_OFFER_NOW = '2027-01-15 06:00:00.000000';

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    OfferTemplates::add();
    Queue::fake();
    $this->admin = AccessFixtures::actor(['ADM']);
    $this->speciality = Speciality::factory()->create();
    $this->doctor = FeeFixtures::doctor(speciality: $this->speciality, login: FactorsFixtures::user(['DOC'], kind: 'doctor'));
    FeeFixtures::price($this->speciality->id, 500);
});

function feec_from_doctor(Doctor $doctor, int $taka = 800, ?string $note = null, string $mode = 'video'): DoctorFeeOffer
{
    return app(ProposeFee::class)->byDoctor($doctor->user, $mode, $taka, $note);
}

function feec_from_admin(User $admin, Doctor $doctor, int $taka = 600, string $from = FEEC_OFFER_DAY, ?string $note = null, string $mode = 'video'): DoctorFeeOffer
{
    return app(ProposeFee::class)->byAdmin($admin, $doctor->id, $mode, $taka, $from, $note, 'Office reason');
}

/** What the table shows of an offer. */
function feec_offer_row(DoctorFeeOffer $offer): array
{
    $row = $offer->fresh();

    return ['status' => $row->status, 'applies_from' => $row->applies_from?->format('Y-m-d'), 'fee' => $row->fee_schedule_id !== null, 'withdrawn' => $row->fee_withdrawn_at !== null];
}

/** @return list<string> the audit actions about fees so far, in order */
function feec_fee_audits(): array
{
    return DB::table('audit_logs')->where(fn ($query) => $query->where('action', 'like', 'fee_offer.%')->orWhere('action', 'like', 'fee_schedule.%'))
        ->orderBy('occurred_at')->orderBy('id')->pluck('action')->all();
}

/** @return list<string> template keys of the notices this login got, in order */
function feec_notices(User $user): array
{
    return Notification::query()->where('user_id', $user->id)->orderBy('created_at')->orderBy('id')->pluck('template_key')->all();
}

/** @return list<string> the fields a refused input names */
function feec_offer_errors(Closure $call): array
{
    try {
        $call();
    } catch (ValidationException $e) {
        return array_keys($e->errors());
    }

    return [];
}

describe('the state table', function (): void {
    it('accept, the doctor approved: the price begins on the agreed day, or now, and both audit rows name each other', function (string $side, ?string $day, string $start, string $kept): void {
        if ($side === 'doctor') { // the doctor says yes to the admin's offer
            $offer = feec_from_admin($this->admin, $this->doctor, 600, $kept);
            app(AnswerFeeOffer::class)->byDoctor($this->doctor->user, $offer->id, 'accept');
        } else {
            $offer = feec_from_doctor($this->doctor, 600);
            app(AnswerFeeOffer::class)->byAdmin($this->admin, $offer->id, 'accept', 'Agreed by phone', appliesFrom: $day);
        }
        $fee = FeeSchedule::query()->where('doctor_id', $this->doctor->id)->sole();
        $accepted = AccessFixtures::audits('fee_offer.accepted')[0];
        $set = AccessFixtures::audits('fee_schedule.set')[0];

        expect(FeeFixtures::chain($this->speciality->id, $this->doctor->id))->toBe([[600, $start, null]])
            ->and(feec_offer_row($offer))->toBe(['status' => 'accepted', 'applies_from' => $kept, 'fee' => true, 'withdrawn' => false])
            ->and($offer->fresh()->fee_schedule_id)->toBe($fee->id)
            ->and([$fee->speciality_id, $fee->booking_kind, $fee->mode])->toBe([$this->speciality->id, 'scheduled', 'video'])
            ->and($fee->created_by)->toBe($side === 'doctor' ? $this->doctor->user_id : $this->admin->id)
            ->and(feec_fee_audits())->toEqualCanonicalizing(['fee_offer.made', 'fee_schedule.set', 'fee_offer.accepted'])
            ->and([$accepted->subject_id, json_decode($accepted->after, true)['fee_schedule_id']])->toBe([$offer->id, $fee->id])
            ->and([$set->subject_id, json_decode($set->after, true)['offer_id']])->toBe([$fee->id, $offer->id]);
    })->with([
        'by the doctor, a later day' => ['doctor', null, FEEC_OFFER_DAY_START, FEEC_OFFER_DAY],
        'by the doctor, today' => ['doctor', null, FEEC_OFFER_NOW, '2027-01-15'],
        'by the admin, a later day' => ['admin', FEEC_OFFER_DAY, FEEC_OFFER_DAY_START, FEEC_OFFER_DAY],
        'by the admin, no day' => ['admin', null, FEEC_OFFER_NOW, '2027-01-15'],
    ]);

    it('accept after the offered day has passed: the price begins at that moment and never earlier', function (): void {
        $offer = feec_from_admin($this->admin, $this->doctor, 600, '2027-01-20');
        $this->clock->set('2027-01-25 04:30:00');
        app(AnswerFeeOffer::class)->byDoctor($this->doctor->user, $offer->id, 'accept');

        expect(FeeFixtures::chain($this->speciality->id, $this->doctor->id))->toBe([[600, '2027-01-25 04:30:00.000000', null]])
            ->and(feec_offer_row($offer)['applies_from'])->toBe('2027-01-20');
    });

    it('accept with an own price in force: it ends where the new one begins', function (): void {
        FeeFixtures::price($this->speciality->id, 700, $this->doctor->id);
        $offer = feec_from_admin($this->admin, $this->doctor, 600);
        app(AnswerFeeOffer::class)->byDoctor($this->doctor->user, $offer->id, 'accept');

        expect(FeeFixtures::chain($this->speciality->id, $this->doctor->id))
            ->toBe([[700, '2026-01-01 00:00:00.000000', FEEC_OFFER_DAY_START], [600, FEEC_OFFER_DAY_START, null]]);
    });

    it('accept, an applicant or a suspended doctor: refused on both sides, the offer stays open, no price, no audit row', function (string $status): void {
        $byDoctor = feec_from_doctor($this->doctor);
        DB::table('doctors')->where('id', $this->doctor->id)->update(['is_bookable' => false, 'status' => $status, 'submitted_at' => '2027-01-10 00:00:00+00']);

        expect(AccessFixtures::problem(fn () => app(AnswerFeeOffer::class)->byAdmin($this->admin, $byDoctor->id, 'accept', 'Yes')))->toBe('doctor_not_approved')
            ->and(feec_offer_row($byDoctor)['status'])->toBe('open');
        app(WithdrawFeeOffer::class)->byDoctor($this->doctor->user, $byDoctor->id);

        $byAdmin = DoctorFeeOffer::factory()->create([
            'doctor_id' => $this->doctor->id, 'speciality_id' => $this->speciality->id, 'made_by_side' => 'admin', 'made_by' => $this->admin->id, 'applies_from' => FEEC_OFFER_DAY,
        ]);
        expect(AccessFixtures::problem(fn () => app(AnswerFeeOffer::class)->byDoctor($this->doctor->user, $byAdmin->id, 'accept')))->toBe('doctor_not_approved')
            ->and(feec_offer_row($byAdmin)['status'])->toBe('open')
            ->and(FeeFixtures::chain($this->speciality->id, $this->doctor->id))->toBe([])
            ->and(feec_fee_audits())->toBe(['fee_offer.made', 'fee_offer.withdrawn']);
    })->with(['draft', 'applied', 'under_review', 'changes_requested', 'suspended']);

    it('accept, the speciality no longer the doctor\'s: refused, and the offer can be declined or withdrawn', function (): void {
        $offer = feec_from_admin($this->admin, $this->doctor);
        DB::table('doctor_specialities')->where('doctor_id', $this->doctor->id)->delete();
        FeeFixtures::practises($this->doctor, Speciality::factory()->create(), primary: true);

        expect(AccessFixtures::problem(fn () => app(AnswerFeeOffer::class)->byDoctor($this->doctor->user, $offer->id, 'accept')))->toBe('offer_speciality_changed')
            ->and(feec_offer_row($offer)['status'])->toBe('open')
            ->and(feec_fee_audits())->toBe(['fee_offer.made']);
        app(AnswerFeeOffer::class)->byDoctor($this->doctor->user, $offer->id, 'decline');
        expect(feec_offer_row($offer)['status'])->toBe('declined');
    });

    it('accept, another speciality became the primary one: the price lands on the one that was discussed', function (): void {
        $offer = feec_from_admin($this->admin, $this->doctor);
        DB::table('doctor_specialities')->where('doctor_id', $this->doctor->id)->update(['is_primary' => false]);
        FeeFixtures::practises($this->doctor, $new = Speciality::factory()->create(), primary: true);
        app(AnswerFeeOffer::class)->byDoctor($this->doctor->user, $offer->id, 'accept');

        expect(FeeFixtures::chain($this->speciality->id, $this->doctor->id))->toHaveCount(1)
            ->and(FeeFixtures::chain($new->id, $this->doctor->id))->toBe([]);
    });

    it('withdraw the agreed price before its day: the offer stays accepted and says so, the price before it runs on', function (): void {
        FeeFixtures::price($this->speciality->id, 700, $this->doctor->id);
        $offer = feec_from_admin($this->admin, $this->doctor, 600);
        app(AnswerFeeOffer::class)->byDoctor($this->doctor->user, $offer->id, 'accept');
        $feeId = (string) $offer->fresh()->fee_schedule_id;
        $this->clock->advance('1 hour');
        AccessFixtures::signIn($this->admin);
        app(WithdrawFutureFee::class)->handle($this->admin, $feeId, 'Agreed otherwise');

        $row = $offer->fresh();
        $ofOffer = AccessFixtures::audits('fee_offer.fee_withdrawn')[0];
        $ofFee = AccessFixtures::audits('fee_schedule.future_withdrawn')[0];
        expect(feec_offer_row($offer))->toBe(['status' => 'accepted', 'applies_from' => FEEC_OFFER_DAY, 'fee' => false, 'withdrawn' => true])
            ->and($row->fee_withdrawn_by)->toBe($this->admin->id)
            ->and($row->fee_withdrawn_at->format('Y-m-d H:i:s.u'))->toBe('2027-01-15 07:00:00.000000')
            ->and(FeeFixtures::chain($this->speciality->id, $this->doctor->id))->toBe([[700, '2026-01-01 00:00:00.000000', null]])
            ->and([$ofOffer->subject_id, json_decode($ofOffer->before, true)])->toEqual([$offer->id, ['applies_from' => FEEC_OFFER_DAY, 'fee_schedule_id' => $feeId, 'fee_taka' => 600]])
            ->and([$ofFee->subject_id, json_decode($ofFee->before, true)['offer_id'], json_decode($ofFee->before, true)['fee_taka']])->toBe([$feeId, $offer->id, 600])
            ->and(feec_notices($this->doctor->user))->toBe(['doctor.fee_offer_made', 'doctor.fee_future_withdrawn']);

        // And a new talk can begin.
        expect(feec_from_doctor($this->doctor, 650)->thread_id)->not->toBe($offer->thread_id);
    });

    it('a price that did not come from an offer is withdrawn without a word to the doctor', function (): void {
        $fee = app(SetFee::class)->handle($this->admin, $this->speciality->id, 'scheduled', 'video', $this->doctor->id, 900, FEEC_OFFER_DAY, 'List');
        app(WithdrawFutureFee::class)->handle($this->admin, $fee->id, 'Typed wrong');

        expect(feec_notices($this->doctor->user))->toBe([])->and(AccessFixtures::audits('fee_offer.fee_withdrawn'))->toBe([]);
    });
});

describe('making an offer', function (): void {
    it('is for the primary speciality and a scheduled consult, begins its own thread, and tells the other side', function (): void {
        FeeFixtures::practises($this->doctor, Speciality::factory()->create());
        $desk = AccessFixtures::staff(['ADM']);
        AccessFixtures::staff(['OPS']);
        $offer = feec_from_doctor($this->doctor, 800, '  My clinic takes 1000  ');
        $audit = AccessFixtures::audits('fee_offer.made')[0];

        expect($offer->only(['speciality_id', 'booking_kind', 'mode', 'thread_id', 'made_by_side', 'made_by', 'fee_taka', 'applies_from', 'note', 'status']))->toBe([
            'speciality_id' => $this->speciality->id, 'booking_kind' => 'scheduled', 'mode' => 'video', 'thread_id' => $offer->id, 'made_by_side' => 'doctor',
            'made_by' => $this->doctor->user_id, 'fee_taka' => 800, 'applies_from' => null, 'note' => 'My clinic takes 1000', 'status' => 'open',
        ])
            ->and(json_decode($audit->after, true))->toMatchArray(['fee_taka' => 800, 'mode' => 'video', 'made_by_side' => 'doctor', 'status' => 'open'])
            ->and($audit->after)->not->toContain('clinic')
            ->and($audit->reason)->toBeNull()
            ->and([feec_notices($this->admin), feec_notices($desk), feec_notices($this->doctor->user)])->toBe([['staff.fee_offer_waiting'], ['staff.fee_offer_waiting'], []])
            ->and(DB::table('notifications')->count())->toBe(2)
            ->and(FeeFixtures::chain($this->speciality->id, $this->doctor->id))->toBe([]);
    });

    it('by an admin names the day, and the doctor reads the amount and the day', function (): void {
        $offer = feec_from_admin($this->admin, $this->doctor, 1250, note: 'For the first three months');
        $notice = Notification::query()->where('user_id', $this->doctor->user_id)->sole();

        expect([$offer->made_by_side, $offer->applies_from->format('Y-m-d'), $offer->note])->toBe(['admin', FEEC_OFFER_DAY, 'For the first three months'])
            ->and(AccessFixtures::audits('fee_offer.made')[0]->reason)->toBe('Office reason')
            ->and($notice->template_key)->toBe('doctor.fee_offer_made')
            ->and($notice->body_enc)->toContain('1,250৳')->toContain('2028')
            ->and($notice->body_enc)->not->toContain('Office reason')
            ->and($notice->body_enc)->not->toContain('three months');
    });

    it('is possible while the application runs and for an approved doctor, and for nobody else', function (string $status, bool $may): void {
        $doctor = FeeFixtures::doctor($status, $this->speciality);
        $byDoctor = fn () => feec_from_doctor($doctor);
        $byAdmin = fn () => feec_from_admin($this->admin, $doctor);

        if ($may) {
            expect($byDoctor()->status)->toBe('open');
        } else {
            expect($byDoctor)->toThrow(ModelNotFoundException::class)
                ->and(AccessFixtures::problem($byAdmin))->toBe('offer_not_possible')
                ->and(DB::table('doctor_fee_offers')->where('doctor_id', $doctor->id)->count())->toBe(0);
        }
        expect(Gate::forUser($doctor->user)->inspect('propose', DoctorFeeOffer::class)->status() ?? 200)->toBe($may ? 200 : 404);
    })->with([
        ['draft', true], ['applied', true], ['under_review', true], ['changes_requested', true], ['approved', true],
        ['rejected', false], ['suspended', false], ['left', false],
    ]);

    it('refuses a second open offer from either side, and a new one goes once the first is closed', function (): void {
        $first = feec_from_doctor($this->doctor);

        expect(AccessFixtures::problem(fn () => feec_from_doctor($this->doctor, 900, mode: 'audio')))->toBe('offer_open')
            ->and(AccessFixtures::problem(fn () => feec_from_admin($this->admin, $this->doctor)))->toBe('offer_open')
            ->and(DB::table('doctor_fee_offers')->count())->toBe(1);
        app(WithdrawFeeOffer::class)->byDoctor($this->doctor->user, $first->id);
        expect(feec_from_doctor($this->doctor, 900, mode: 'audio')->mode)->toBe('audio');
    });

    it('needs a primary speciality', function (): void {
        DB::table('doctor_specialities')->where('doctor_id', $this->doctor->id)->delete();
        expect(AccessFixtures::problem(fn () => feec_from_doctor($this->doctor)))->toBe('speciality_first');
    });

    it('keeps the amount inside the bounds and the day inside 366 days', function (): void {
        app(SettingsService::class)->asSystem()->set('payments.fee.min_taka', 300, SettingScope::global(), 'Floor');

        expect(feec_offer_errors(fn () => feec_from_doctor($this->doctor, 299)))->toBe(['fee_taka'])
            ->and(feec_offer_errors(fn () => feec_from_admin($this->admin, $this->doctor, 5001)))->toBe(['fee_taka'])
            ->and(feec_offer_errors(fn () => feec_from_admin($this->admin, $this->doctor, 600, '2027-01-14')))->toBe(['applies_from'])
            ->and(feec_offer_errors(fn () => feec_from_admin($this->admin, $this->doctor, 600, '2028-01-17')))->toBe(['applies_from'])
            ->and(feec_offer_errors(fn () => feec_from_doctor($this->doctor, 600, mode: 'chat')))->toBe(['mode'])
            ->and(DB::table('doctor_fee_offers')->count())->toBe(0);
    });
});

describe('answering an offer', function (): void {
    it('with another amount closes the offer and opens the next one of the thread, back and forth', function (): void {
        $first = feec_from_doctor($this->doctor, 900);
        $this->clock->advance('1 minute');
        app(AnswerFeeOffer::class)->byAdmin($this->admin, $first->id, 'counter', 'Budget', 600, FEEC_OFFER_DAY);
        $second = DoctorFeeOffer::query()->where('status', 'open')->sole();
        $this->clock->advance('1 minute');
        app(AnswerFeeOffer::class)->byDoctor($this->doctor->user, $second->id, 'counter', 750, 'Meet in the middle');
        $third = DoctorFeeOffer::query()->where('status', 'open')->sole();

        expect([$first->fresh()->status, $second->fresh()->status, $third->status])->toBe(['countered', 'countered', 'open'])
            ->and([$first->fresh()->answered_by, $second->fresh()->answered_by])->toBe([$this->admin->id, $this->doctor->user_id])
            ->and([$second->thread_id, $third->thread_id])->toBe([$first->id, $first->id])
            ->and([$second->made_by_side, $second->fee_taka, $second->applies_from->format('Y-m-d'), $second->note])->toBe(['admin', 600, FEEC_OFFER_DAY, null])
            ->and([$third->made_by_side, $third->fee_taka, $third->applies_from, $third->note])->toBe(['doctor', 750, null, 'Meet in the middle'])
            ->and([$first->fresh()->answer_reason, $second->fresh()->answer_reason])->toBe([null, null])
            ->and(array_map(fn (object $row): ?string => $row->reason, AccessFixtures::audits('fee_offer.countered')))->toBe(['Budget', null])
            ->and(feec_notices($this->doctor->user))->toBe(['doctor.fee_offer_countered'])
            ->and(feec_notices($this->admin))->toBe(['staff.fee_offer_waiting', 'staff.fee_offer_waiting']);
    });

    it('with another amount needs one, and the admin a day', function (): void {
        $offer = feec_from_doctor($this->doctor, 900);
        $counter = fn (?int $taka, ?string $day) => feec_offer_errors(fn () => app(AnswerFeeOffer::class)->byAdmin($this->admin, $offer->id, 'counter', 'Why', $taka, $day));

        expect([$counter(null, FEEC_OFFER_DAY), $counter(900, FEEC_OFFER_DAY), $counter(5001, FEEC_OFFER_DAY), $counter(700, null), $counter(700, '2027-01-01')])
            ->toBe([['fee_taka'], ['fee_taka'], ['fee_taka'], ['applies_from'], ['applies_from']])
            ->and(feec_offer_row($offer)['status'])->toBe('open')
            ->and(feec_offer_errors(fn () => app(AnswerFeeOffer::class)->byAdmin($this->admin, $offer->id, 'maybe', 'Why')))->toBe(['answer']);
    });

    it('with no needs a reason from the admin, which the doctor reads, and none from the doctor', function (): void {
        $offer = feec_from_doctor($this->doctor, 900);
        expect(feec_offer_errors(fn () => app(AnswerFeeOffer::class)->byAdmin($this->admin, $offer->id, 'decline', '  ')))->toBe(['reason']);
        app(AnswerFeeOffer::class)->byAdmin($this->admin, $offer->id, 'decline', 'Too high for this area');

        $second = feec_from_admin($this->admin, $this->doctor);
        app(AnswerFeeOffer::class)->byDoctor($this->doctor->user, $second->id, 'decline');
        $audits = AccessFixtures::audits('fee_offer.declined');
        expect([$offer->fresh()->status, $offer->fresh()->answer_reason])->toBe(['declined', 'Too high for this area'])
            ->and([$second->fresh()->status, $second->fresh()->answer_reason])->toBe(['declined', null])
            ->and([$audits[0]->reason, $audits[1]->reason])->toBe(['Too high for this area', null])
            ->and(Notification::query()->where('template_key', 'doctor.fee_offer_declined')->sole()->body_enc)->not->toContain('Too high');
    });

    it('happens once: whoever comes second is told', function (string $answer): void {
        $offer = feec_from_doctor($this->doctor, 900);
        app(AnswerFeeOffer::class)->byAdmin($this->admin, $offer->id, 'decline', 'No');
        $before = feec_fee_audits();

        expect(AccessFixtures::problem(fn () => match ($answer) {
            'withdraw' => app(WithdrawFeeOffer::class)->byDoctor($this->doctor->user, $offer->id),
            default => app(AnswerFeeOffer::class)->byAdmin($this->admin, $offer->id, $answer, 'Late', 700, FEEC_OFFER_DAY),
        }))->toBe('offer_already_answered')
            ->and(feec_fee_audits())->toBe($before)
            ->and(DB::table('doctor_fee_offers')->count())->toBe(1);
    })->with(['accept', 'counter', 'decline', 'withdraw']);

    it('is never by the side that made it, not even by another admin', function (): void {
        $offer = feec_from_admin($this->admin, $this->doctor);
        $second = AccessFixtures::staff(['ADM']);
        AccessFixtures::signIn($second);

        expect(AccessFixtures::problem(fn () => app(AnswerFeeOffer::class)->byAdmin($second, $offer->id, 'accept', 'Me too')))->toBe('offer_own_side')
            ->and(AccessFixtures::problem(fn () => app(WithdrawFeeOffer::class)->byDoctor($this->doctor->user, $offer->id)))->toBe('offer_other_side')
            ->and(feec_offer_row($offer)['status'])->toBe('open');

        // Any admin may take the offer of the office back.
        app(WithdrawFeeOffer::class)->byAdmin($second, $offer->id, 'Wrong doctor');
        expect([$offer->fresh()->status, $offer->fresh()->answer_reason, AccessFixtures::audits('fee_offer.withdrawn')[0]->reason])->toBe(['withdrawn', null, 'Wrong doctor'])
            ->and(feec_notices($this->doctor->user))->toBe(['doctor.fee_offer_made', 'doctor.fee_offer_withdrawn']);
    });

    it('with yes is refused when the bounds no longer allow the amount', function (): void {
        $offer = feec_from_doctor($this->doctor, 900);
        app(SettingsService::class)->asSystem()->set('payments.fee.max_taka', 800, SettingScope::global(), 'Lower ceiling');

        expect(feec_offer_errors(fn () => app(AnswerFeeOffer::class)->byAdmin($this->admin, $offer->id, 'accept', 'Yes')))->toBe(['fee_taka'])
            ->and(feec_offer_row($offer)['status'])->toBe('open')
            ->and(FeeFixtures::chain($this->speciality->id, $this->doctor->id))->toBe([]);
    });

    it('of a suspended doctor waits: no and withdraw go, another amount does not', function (): void {
        $offer = feec_from_admin($this->admin, $this->doctor);
        DB::table('doctors')->where('id', $this->doctor->id)->update(['is_bookable' => false, 'status' => 'suspended']);

        expect(fn () => app(AnswerFeeOffer::class)->byDoctor($this->doctor->user, $offer->id, 'counter', 700))->toThrow(ModelNotFoundException::class)
            ->and(feec_offer_row($offer)['status'])->toBe('open');
        app(AnswerFeeOffer::class)->byDoctor($this->doctor->user, $offer->id, 'decline', words: 'Not now');
        expect([$offer->fresh()->status, $offer->fresh()->answer_reason])->toBe(['declined', 'Not now']);
    });
});

describe('an offer and a waiting price', function (): void {
    it('an admin offers nothing on a key where a price waits; a doctor may, and the admin then clears it first', function (): void {
        $waiting = app(SetFee::class)->handle($this->admin, $this->speciality->id, 'scheduled', 'video', $this->doctor->id, 900, FEEC_OFFER_DAY, 'List');
        expect(AccessFixtures::problem(fn () => feec_from_admin($this->admin, $this->doctor)))->toBe('future_fee_exists')
            ->and(feec_from_admin($this->admin, $this->doctor, mode: 'audio')->status)->toBe('open');
        app(WithdrawFeeOffer::class)->byAdmin($this->admin, DoctorFeeOffer::query()->where('status', 'open')->sole()->id, 'Test');

        $offer = feec_from_doctor($this->doctor, 800);
        $answer = fn (string $how) => app(AnswerFeeOffer::class)->byAdmin($this->admin, $offer->id, $how, 'Why', 700, FEEC_OFFER_DAY);
        expect(AccessFixtures::problem(fn () => $answer('counter')))->toBe('future_fee_exists')
            ->and(AccessFixtures::problem(fn () => $answer('accept')))->toBe('future_fee_exists')
            ->and(feec_offer_row($offer))->toBe(['status' => 'open', 'applies_from' => null, 'fee' => false, 'withdrawn' => false])
            ->and(AccessFixtures::audits('fee_offer.accepted'))->toBe([]);

        app(WithdrawFutureFee::class)->handle($this->admin, $waiting->id, 'Make room');
        $answer('accept');
        expect(feec_offer_row($offer)['status'])->toBe('accepted');
    });

    it('a price is not set past an open offer of the office on the same key', function (): void {
        $set = fn (string $mode, string $kind = 'scheduled') => AccessFixtures::problem(fn () => app(SetFee::class)->handle($this->admin, $this->speciality->id, $kind, $mode, $this->doctor->id, 900, null, 'List'));
        $offer = feec_from_admin($this->admin, $this->doctor);

        expect([$set('video'), $set('audio'), $set('video', 'instant')])->toBe(['offer_open', null, null]);
        app(WithdrawFeeOffer::class)->byAdmin($this->admin, $offer->id, 'Set directly');
        feec_from_doctor($this->doctor, 950);
        expect($set('video'))->toBeNull(); // the doctor's own proposal blocks nothing
    });
});

it('has the first agreed price ask for free times', function (): void {
    $offer = feec_from_doctor($this->doctor, 600, mode: 'audio');
    app(AnswerFeeOffer::class)->byAdmin($this->admin, $offer->id, 'accept', 'Yes');

    expect(Queue::pushed(ReconcileDoctorSlotsJob::class)->map(fn (ReconcileDoctorSlotsJob $job): string => $job->doctorId)->all())->toBe([$this->doctor->id]);
});

it('is never about the admin\'s own fee, and asks for a fresh step-up by itself', function (): void {
    $own = FeeFixtures::doctor(speciality: $this->speciality, login: User::factory()->kind('doctor')->sample()->withPhone($this->admin->phone_enc)->create());
    $offer = feec_from_doctor($own);
    expect(AccessFixtures::problem(fn () => app(AnswerFeeOffer::class)->byAdmin($this->admin, $offer->id, 'accept', 'Mine')))->toBe('own_record')
        ->and(feec_offer_row($offer)['status'])->toBe('open');
    app(WithdrawFeeOffer::class)->byDoctor($own->user, $offer->id);
    expect(AccessFixtures::problem(fn () => feec_from_admin($this->admin, $own)))->toBe('own_record');
    $office = DoctorFeeOffer::factory()->create(['doctor_id' => $own->id, 'speciality_id' => $this->speciality->id, 'made_by_side' => 'admin', 'made_by' => AccessFixtures::staff(['ADM'])->id, 'applies_from' => FEEC_OFFER_DAY]);
    expect(AccessFixtures::problem(fn () => app(WithdrawFeeOffer::class)->byAdmin($this->admin, $office->id, 'Mine')))->toBe('own_record');

    AccessFixtures::signIn($this->admin, stepUp: false);
    expect(AccessFixtures::problem(fn () => feec_from_admin($this->admin, $this->doctor)))->toBe('step_up_required')
        ->and(AccessFixtures::problem(fn () => app(AnswerFeeOffer::class)->byAdmin($this->admin, $office->id, 'accept', 'Yes')))->toBe('step_up_required')
        ->and(AccessFixtures::problem(fn () => app(WithdrawFeeOffer::class)->byAdmin($this->admin, $office->id, 'No')))->toBe('step_up_required');
});

it('lets a login touch only the talk about its own fee', function (): void {
    $other = FeeFixtures::doctor(speciality: $this->speciality, login: FactorsFixtures::user(['DOC'], kind: 'doctor'));
    $office = feec_from_admin($this->admin, $this->doctor);
    $theirs = feec_from_doctor($other);
    $answer = fn (User $user, string $ability, DoctorFeeOffer|string $on): int => ($found = Gate::forUser($user)->inspect($ability, $on))->allowed() ? 200 : ($found->status() ?? 403);

    expect(fn () => app(AnswerFeeOffer::class)->byDoctor($other->user, $office->id, 'accept'))->toThrow(ModelNotFoundException::class)
        ->and(fn () => app(WithdrawFeeOffer::class)->byDoctor($this->doctor->user, $theirs->id))->toThrow(ModelNotFoundException::class)
        ->and([$answer($this->doctor->user, 'answer', $office), $answer($this->doctor->user, 'withdraw', $office)])->toBe([200, 404])
        ->and([$answer($other->user, 'answer', $theirs), $answer($other->user, 'withdraw', $theirs)])->toBe([404, 200])
        ->and([$answer($other->user, 'answer', $office), $answer($this->doctor->user, 'withdraw', $theirs)])->toBe([404, 404])
        ->and([$answer($this->doctor->user, 'viewOwn', DoctorFeeOffer::class), $answer($this->admin, 'viewOwn', DoctorFeeOffer::class), $answer($this->admin, 'propose', DoctorFeeOffer::class), $answer($this->admin, 'answer', $office)])
        ->toBe([200, 404, 404, 404])
        // An applicant has no role and still has a talk of the own.
        ->and($answer(FeeFixtures::doctor('draft')->user, 'viewOwn', DoctorFeeOffer::class))->toBe(200);
});

it('closes the talk of an erased application: nothing of it opens any more', function (): void {
    $doctor = FeeFixtures::doctor('draft', $this->speciality);
    DB::table('doctors')->where('id', $doctor->id)->update(['erased_at' => '2027-01-15 05:00:00+00']);

    expect(fn () => feec_from_doctor($doctor))->toThrow(ModelNotFoundException::class)
        ->and(fn () => feec_from_admin($this->admin, $doctor))->toThrow(ModelNotFoundException::class)
        ->and(Gate::forUser($doctor->user)->inspect('viewOwn', DoctorFeeOffer::class)->status())->toBe(404);
});
