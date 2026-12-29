<?php

declare(strict_types=1);

use App\Core\Ui\Words;
use App\Modules\Booking\Contracts\Presence;
use App\Modules\Booking\Models\NoShowRecord;
use App\Modules\Booking\Support\BookingProblem;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Support\AccessFixtures;
use Tests\Support\BookingFixtures;
use Tests\Support\BookingPagesContract;
use Tests\Support\CalendarFixtures;
use Tests\Support\NoShowFixtures as N;
use Tests\Support\OfficeFixtures;
use Tests\Support\PayFixtures as Pay;
use Tests\Support\PeopleFixtures;

uses(RefreshDatabase::class);

/*
 * A person overrules a no-show (plan-WP-12 decision 42): the office or finance, with a reason, never for the own side, and only while the
 * money is not settled. Then it is a refund like any other.
 */

beforeEach(function (): void {
    Queue::fake();
    $this->clock = Pay::boot();
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->booking = Pay::booked($this->user, $this->person->id, BookingFixtures::slot(CalendarFixtures::doctor(), '2027-01-17 09:00'));
    Pay::paid($this->user, $this->booking->id);
    $this->clock->set($this->booking->refresh()->scheduled_start->addMinutes(10));
    N::presence(Presence::PatientMissing);
    N::check();
    $this->office = OfficeFixtures::office();
    $this->url = "/admin/bookings/{$this->booking->id}";
});

function wp12b_h_refused(Closure $do): string
{
    try {
        $do();
    } catch (BookingProblem $problem) {
        return $problem->problem;
    }

    return 'nothing was refused';
}

it('writes who, when, why and the new share, and keeps what the rule found', function (string $role): void {
    $staff = OfficeFixtures::office([$role], 'Rafiq Hasan');
    $found = NoShowRecord::query()->sole();
    $this->clock->advance('1 minute');
    N::overrule($staff, $this->booking, 'patient', 5000);

    $record = NoShowRecord::query()->sole();
    expect(N::state($this->booking))->toBe(['no_show_patient', 'patient_no_show 5000'])
        ->and($record->only(['overridden_by', 'override_reason', 'rule_snapshot', 'fee_taka']))
        ->toBe(['overridden_by' => $staff->id, 'override_reason' => N::REASON, 'rule_snapshot' => $found->rule_snapshot, 'fee_taka' => 500])
        ->and($record->overridden_at?->equalTo(now()))->toBeTrue()->and($record->detected_at->equalTo($found->detected_at))->toBeTrue();
    $log = AccessFixtures::audits('booking.no_show_overridden');
    expect($log)->toHaveCount(1)->and($log[0]->reason)->toBe(N::REASON)->and($log[0]->subject_id)->toBe($this->booking->id)
        ->and(json_decode((string) $log[0]->before, true))->toMatchArray(['refund_bp' => 0])
        ->and(json_decode((string) $log[0]->after, true))->toMatchArray(['refund_bp' => 5000]);
})->with(['the office' => 'OPS', 'finance' => 'FIN']);

it('may be put right once more while the money waits, and the log keeps both', function (): void {
    N::overrule($this->office, $this->booking, 'patient', 5000);
    $second = OfficeFixtures::office(['FIN'], 'Fahim Finance');
    N::overrule($second, $this->booking, 'patient', 0, 'The first look was wrong.');
    expect(N::state($this->booking)[1])->toBe('patient_no_show 0')->and(NoShowRecord::query()->sole()->overridden_by)->toBe($second->id)
        ->and(AccessFixtures::audits('booking.no_show_overridden'))->toHaveCount(2);
});

it('writes only the record when the consult cost nothing', function (): void {
    DB::table('bookings')->where('id', $this->booking->id)->update(['fee_taka' => 0, 'refund_bp' => null, 'refund_reason' => null, 'refund_decided_at' => null]);
    N::overrule($this->office, $this->booking, 'patient', 10000);
    expect(N::state($this->booking))->toBe(['no_show_patient', null])->and(NoShowRecord::query()->sole()->overridden_by)->toBe($this->office->id);
});

describe('it is refused', function (): void {
    afterEach(function (): void {
        expect(NoShowRecord::query()->sole()->overridden_at)->toBeNull()->and($this->booking->refresh()->refund_bp)->toBe(0)
            ->and(AccessFixtures::audits('booking.no_show_overridden'))->toBe([]);
    });

    it('when the money is settled', function (): void {
        DB::table('bookings')->where('id', $this->booking->id)->update(['refund_settled_at' => now()]);
        expect(wp12b_h_refused(fn () => N::overrule($this->office, $this->booking, 'patient', 5000)))->toBe('no_show_settled');
    });

    it('for the own side, also for less than everything', function (string $tie): void {
        Pay::samePhone($this->office, $tie === 'the payer' ? $this->user : BookingFixtures::caregiver($this->person, ['bookings']));
        expect(wp12b_h_refused(fn () => N::overrule($this->office, $this->booking, 'patient', 1)))->toBe('own_money');
    })->with(['the payer', 'a caregiver']);

    it('without the key, and with the key alone when the role does not read the office pages', function (string $role, bool $withKey): void {
        $staff = OfficeFixtures::office([$role], 'Other Staff');
        if ($withKey) {
            DB::insert('INSERT INTO role_permissions (role_id, permission_id) SELECT r.id, p.id FROM roles r, permissions p WHERE r.code = ? AND p.key = ? ON CONFLICT DO NOTHING', [$role, 'booking.no_shows.override']);
        }
        expect(fn () => N::overrule($staff, $this->booking, 'patient', 5000))->toThrow(AuthorizationException::class);
    })->with(['no key' => ['CE', false], 'the key alone' => ['CE', true]]);

    it('for a no-show that nobody found, and for a booking that is not there', function (): void {
        expect(fn () => N::overrule($this->office, $this->booking, 'doctor', 5000))->toThrow(NotFoundHttpException::class)
            ->and(fn () => N::overrule($this->office, (clone $this->booking)->forceFill(['id' => (string) Str::uuid7()]), 'patient', 5000))->toThrow(NotFoundHttpException::class);
    });
});

describe('the page of the office', function (): void {
    beforeEach(function (): void {
        OfficeFixtures::signIn($this->office);
        $this->block = fn (): ?array => OfficeFixtures::props($this->url)['noShow'];
    });

    it('shows what the rule found and where it is overruled, and then who did it', function (): void {
        $props = OfficeFixtures::props($this->url);
        expect(BookingPagesContract::mismatchesFor('admin/bookings/show', $props))->toBe([])
            ->and($props['noShow'])->toBe(['party' => 'patient', 'detectedAt' => now()->toIso8601ZuluString(), 'overriddenAt' => null, 'overriddenBy' => null, 'overrideReason' => null, 'overrideUrl' => "{$this->url}/no-show", 'isSettled' => false, 'refundUrl' => null]);

        $answer = OfficeFixtures::post("{$this->url}/no-show", ['party' => 'patient', 'refund_bp' => 5000, 'reason' => N::REASON], $this->url);
        $answer->assertStatus(303)->assertRedirect(url($this->url))->assertSessionHasNoErrors();
        expect(($this->block)())->toMatchArray(['overriddenAt' => now()->toIso8601ZuluString(), 'overriddenBy' => 'Nadia Office', 'overrideReason' => N::REASON, 'overrideUrl' => "{$this->url}/no-show"]);
    });

    it('has no button once the money is settled, without the key, and for the own side', function (Closure $given): void {
        $given->call($this);
        expect(($this->block)())->toMatchArray(['party' => 'patient', 'overrideUrl' => null]);
    })->with([
        'settled' => [fn () => DB::table('bookings')->where('id', $this->booking->id)->update(['refund_settled_at' => now()])],
        'no key' => [fn () => DB::delete("DELETE FROM role_permissions WHERE permission_id = (SELECT id FROM permissions WHERE key = 'booking.no_shows.override')")],
        'the own side' => [fn () => Pay::samePhone($this->office, $this->user)],
    ]);

    it('leads to the refund once the money is settled: support asks for it, finance gives it by hand', function (): void {
        DB::table('bookings')->where('id', $this->booking->id)->update(['refund_settled_at' => now()]);
        $props = OfficeFixtures::props($this->url);
        expect($props['noShow'])->toMatchArray(['isSettled' => true, 'refundUrl' => null])->and($props['askRefundUrl'])->not->toBeNull();

        OfficeFixtures::signIn(OfficeFixtures::office(['FIN'], 'Fahim Finance'));
        $props = OfficeFixtures::props($this->url);
        $payment = DB::table('payments')->where('status', 'paid')->value('id');
        expect($props['noShow'])->toMatchArray(['isSettled' => true, 'refundUrl' => "/admin/money/payments/{$payment}"])->and($props['askRefundUrl'])->toBeNull();
        OfficeFixtures::visit($props['noShow']['refundUrl'])->assertOk();
    });

    it('says a refusal in words, where the reader stands', function (): void {
        DB::table('bookings')->where('id', $this->booking->id)->update(['refund_settled_at' => now()]);
        $answer = OfficeFixtures::post("{$this->url}/no-show", ['party' => 'patient', 'refund_bp' => 5000, 'reason' => N::REASON], $this->url);
        $answer->assertRedirect(url($this->url));
        expect(PeopleFixtures::errors($answer))->toBe(['form' => Words::get('booking_errors.no_show_settled')]);
    });

    it('takes no share it cannot read, and no short reason', function (string $field, mixed $value): void {
        $answer = OfficeFixtures::post("{$this->url}/no-show", ['party' => 'patient', 'refund_bp' => 5000, 'reason' => N::REASON, $field => $value], $this->url);
        expect(array_keys(PeopleFixtures::errors($answer)))->toBe([$field])->and(NoShowRecord::query()->sole()->overridden_at)->toBeNull();
    })->with(['nobody' => ['party', 'both'], 'below nothing' => ['refund_bp', -1], 'above all' => ['refund_bp', 10001], 'half a point' => ['refund_bp', '50.5'], 'no share' => ['refund_bp', null], 'nine letters' => ['reason', ' ninechar ']]);

    it('has no block for a booking that had no no-show', function (): void {
        $other = OfficeFixtures::row($this->person->id, $this->user->id, CalendarFixtures::doctor(), 'completed', '2027-01-14 09:00');
        expect(OfficeFixtures::props("/admin/bookings/{$other->id}")['noShow'])->toBeNull();
    });
});
