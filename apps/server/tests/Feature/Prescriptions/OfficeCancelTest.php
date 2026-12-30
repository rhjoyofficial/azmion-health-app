<?php

declare(strict_types=1);

use App\Core\Http\PublicUrl;
use App\Models\User;
use App\Modules\Accounts\Models\Person;
use App\Modules\Payments\Models\Checkout;
use App\Modules\Prescriptions\Models\Prescription;
use App\Modules\Prescriptions\Models\PrescriptionVersion;
use Database\Factories\Prescriptions\IngredientFactory;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Page;
use Tests\Support\AccessFixtures;
use Tests\Support\BookingFixtures;
use Tests\Support\PayFixtures;
use Tests\Support\RxFixtures;

/*
 * The office cancels a prescription for a doctor who is gone (plan-WP-17 decisions 20 and 26): the medical lead alone, never for the own
 * side. Every doctor holds the key to cancel, for the own ones; that key must not open this door.
 */

beforeEach(function (): void {
    $this->withoutVite();
    $this->clock = RxFixtures::bootWithRoles();
    RxFixtures::rules(['paracetamol']);
    IngredientFactory::named('paracetamol');
    [$this->consult, $this->doctor] = RxFixtures::writing();
    $this->prescription = RxFixtures::signed($this->consult);
    $this->url = "/admin/prescriptions/{$this->prescription->id}";
    $this->why = ['reason' => 'Zqxreason, and the doctor has left us'];
    $this->lines = fn (string $action): int => DB::table('audit_logs')->where('action', $action)->count();
    // Nothing of a cancel has happened, and nothing says that it has.
    $this->untouched = function (): void {
        expect(Prescription::query()->findOrFail($this->prescription->id)->status)->toBe('signed')
            ->and(PrescriptionVersion::query()->where('prescription_id', $this->prescription->id)->sole()->only(['status', 'cancel_reason', 'cancelled_by', 'cancelled_at']))
            ->toBe(['status' => 'signed', 'cancel_reason' => null, 'cancelled_by' => null, 'cancelled_at' => null])
            ->and(($this->lines)('prescription.cancelled'))->toBe(0);
    };
});

it('is closed to a login that is a doctor and something else in the office', function (array $roles): void {
    AccessFixtures::actor($roles);
    RxFixtures::post("{$this->url}/cancel", $this->why)->assertForbidden();
    ($this->untouched)();
})->with([
    'a doctor who also runs the desk' => [['DOC', 'OPS']],
    'a doctor who is also the administrator' => [['DOC', 'ADM']],
    'a duty doctor who also does the money' => [['DUT', 'FIN']],
    'a supervisor who also runs the desk' => [['SUP', 'OPS']],
]);

it('lets the medical lead cancel, also one who is a doctor as well', function (array $roles): void {
    $lead = AccessFixtures::actor($roles);
    RxFixtures::post("{$this->url}/cancel", $this->why)->assertOk()->assertJsonPath('status', 'cancelled');
    expect(PrescriptionVersion::query()->where('prescription_id', $this->prescription->id)->sole()->cancelled_by)->toBe($lead->id)
        ->and(($this->lines)('prescription.cancelled'))->toBe(1);
})->with([[['ML']], [['ML', 'DOC']]]);

it('is not for the own side of a medical lead: another one does it, and the page does not offer it', function (Closure $tie): void {
    $near = AccessFixtures::actor(['ML']);
    $tie->call($this, $near);
    $this->get($this->url)->assertInertia(fn (Page $page) => $page->where('actions.cancel', null));
    $answer = RxFixtures::post("{$this->url}/cancel", $this->why)->assertStatus(409)->assertJsonPath('code', 'office_decides');
    ($this->untouched)();
    $line = DB::table('audit_logs')->where('action', 'prescription.cancel_refused')->sole();
    expect([$line->subject_type, $line->subject_id, $line->actor_user_id, $line->reason])->toBe(['prescriptions', $this->prescription->id, $near->id, null])
        ->and($line->before.$line->after.$answer->getContent())->not->toContain('Zqxreason', 'rx_errors.');

    $other = AccessFixtures::actor(['ML']);
    $this->get($this->url)->assertInertia(fn (Page $page) => $page->where('actions.cancel', PublicUrl::to("{$this->url}/cancel")));
    RxFixtures::post("{$this->url}/cancel", $this->why)->assertOk();
    expect(PrescriptionVersion::query()->where('prescription_id', $this->prescription->id)->sole()->cancelled_by)->toBe($other->id);
})->with([
    'they are the patient, with another login' => [function (User $lead): void {
        DB::update('UPDATE users SET (phone_enc, phone_hash) = (SELECT me.phone_enc, me.phone_hash FROM users me WHERE me.id = ?) WHERE id = ?',
            [$lead->id, Person::query()->findOrFail($this->consult->person_id)->user_id]);
    }],
    'they care for the patient' => [function (User $lead): void {
        PayFixtures::samePhone($lead, BookingFixtures::caregiver(Person::query()->findOrFail($this->consult->person_id), ['bookings']));
    }],
    'they are married to the patient' => [function (User $lead): void {
        RxFixtures::marry($lead, Person::query()->findOrFail($this->consult->person_id));
    }],
    'they paid' => [function (User $lead): void {
        $payer = User::factory()->withPhone()->create();
        Checkout::factory()->paid()->create(['person_id' => $this->consult->person_id, 'payer_user_id' => $payer->id, 'purpose_type' => 'booking', 'purpose_id' => $this->consult->booking_id]);
        PayFixtures::samePhone($lead, $payer);
    }],
    'they are the doctor who signed' => [function (User $lead): void {
        PayFixtures::samePhone($lead, $this->doctor);
    }],
]);
