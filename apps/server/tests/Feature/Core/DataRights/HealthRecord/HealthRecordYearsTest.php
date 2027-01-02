<?php

declare(strict_types=1);

use App\Core\Database\Partitions;
use App\Core\DataRights\HealthRecord\HealthRecordYears;
use App\Modules\Accounts\Models\DataRightsRequest;
use App\Modules\Accounts\Models\Person;
use App\Modules\Booking\Models\AssistSession;
use App\Modules\Booking\Models\Booking;
use App\Modules\Calls\Models\Consult;
use App\Modules\DoctorPortal\Models\ConsultNote;
use App\Modules\DoctorPortal\Models\DoctorChat;
use App\Modules\DoctorPortal\Models\DoctorChatMessage;
use App\Modules\Doctors\Models\Slot;
use App\Modules\Payments\Models\Checkout;
use App\Modules\Payments\Models\PatientDue;
use App\Modules\Payments\Models\Payment;
use App\Modules\Services\Models\ServiceOrder;
use App\Modules\Support\Models\Complaint;
use App\Modules\Support\Models\SupportTask;
use App\Modules\Support\Models\SupportThread;
use App\Modules\Vault\Models\VaultItem;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;
use Tests\Support\DeletionFixtures;
use Tests\Support\ErasureFixtures;
use Tests\Support\IncidentFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\SignUpFixtures;

/*
 * When the years of a health record are over (plan-WP-25 decision 7): one clock for the whole record. It starts at the last thing the
 * person, the family or a doctor did with it, never before the 18th birthday, and it does not run out while something is open.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot('2027-01-15 06:00:00');
    [$this->user, $this->person] = PeopleFixtures::patient('Rahima Begum');
    $this->person->forceFill(['birth_date' => '1980-03-01'])->save();
    $this->paper = VaultItem::factory()->create(['person_id' => $this->person->id, 'created_at' => $this->clock->now()]);
    $this->booking = Booking::factory()->create(['person_id' => $this->person->id, 'status' => 'completed',
        'slot_id' => Slot::factory()->create(['starts_at' => $this->clock->now(), 'ends_at' => $this->clock->now()->addMinutes(15)])->id,
        'created_at' => $this->clock->now()]);
    $this->consult = Consult::factory()->closed()->create(['booking_id' => $this->booking->id, 'person_id' => $this->person->id, 'service_outcome' => 'enough',
        'created_at' => $this->clock->now()]);
});

function w25y_at(string $moment): void
{
    test()->clock->set(CarbonImmutable::parse($moment, 'UTC'));
    app(Partitions::class)->ensureAll();
}

/** Whether the record is over at this moment (UTC). */
function w25y_isOver(string $moment, ?Person $person = null): bool
{
    w25y_at($moment);
    app()->forgetScopedInstances();

    return app(HealthRecordYears::class)->isOver(($person ?? test()->person)->id);
}

it('is over five years after the last entry, to the second, and by the years of the setting', function (): void {
    expect(w25y_isOver('2032-01-15 05:59:59'))->toBeFalse()->and(w25y_isOver('2032-01-15 06:00:01'))->toBeTrue()
        ->and(app(HealthRecordYears::class)->endFor($this->person->id)?->toIso8601String())->toBe('2032-01-15T06:00:00+00:00');
    SignUpFixtures::setting('retention.access_logs.years', 9);
    SignUpFixtures::setting('retention.health_records.years_after_last_activity', 7);
    expect(w25y_isOver('2032-01-16 06:00:00'))->toBeFalse()->and(w25y_isOver('2034-01-16 06:00:00'))->toBeTrue();
});

it('starts again with everything the person, the family or a doctor does', function (Closure $use): void {
    w25y_at('2030-06-01 04:00:00');
    $use->call($this);

    expect(w25y_isOver('2032-02-01 06:00:00'))->toBeFalse()->and(w25y_isOver('2035-06-01 04:00:01'))->toBeTrue();
})->with([
    'the patient looks at a paper' => [fn () => w25y_look('PAT')],
    'the family looks' => [fn () => w25y_look('FAD')],
    'a doctor looks' => [fn () => w25y_look('DOC')],
    'a health worker looks, at the side of the patient' => [fn () => w25y_look('HW')],
    'a health worker helps with the phone' => [fn () => AssistSession::factory()->registeredHere()->closed()->create(['person_id' => $this->person->id, 'created_at' => now()])],
    'a note is changed by a new version' => [fn () => ConsultNote::factory()->create(['consult_id' => $this->consult->id, 'version_no' => 2, 'amend_reason' => 'A word was wrong', 'created_at' => now()])],
    'a doctor writes in a chat' => [function (): void {
        $chat = DoctorChat::factory()->create(['person_id' => $this->person->id, 'created_at' => '2027-01-15 06:00:00']);
        DoctorChatMessage::factory()->create(['chat_id' => $chat->id, 'sender_side' => 'doctor', 'sender_user_id' => ErasureFixtures::doctor()->id, 'doctor_name_snapshot' => 'Dr. Karim', 'bmdc_snapshot' => 'A-1234', 'sent_at' => now(), 'created_at' => now()]);
        DB::table('doctor_chats')->where('id', $chat->id)->update(['status' => 'closed']);
    }],
    'an order that is over' => [function (): void {
        $order = ServiceOrder::factory()->create(['person_id' => $this->person->id, 'created_at' => now()]);
        DB::table('service_orders')->where('id', $order->id)->update(['status' => 'cancelled']);
    }],
    'a complaint that is closed' => [fn () => Complaint::factory()->closed()->create(['person_id' => $this->person->id, 'created_at' => now()])],
    'a request about the data that is done' => [fn () => DataRightsRequest::factory()->create(['person_id' => $this->person->id, 'requested_by' => $this->user->id, 'type' => 'correction', 'status' => 'refused',
        'closed_at' => now(), 'created_at' => now()])],
    'a payment' => [fn () => Checkout::factory()->create(['person_id' => $this->person->id, 'payer_user_id' => $this->user->id, 'status' => 'cancelled', 'created_at' => now()])],
]);

it('does not start again with a look of the office, a sign-in, or what happens to somebody else', function (Closure $use): void {
    w25y_at('2030-06-01 04:00:00');
    $use->call($this);

    expect(w25y_isOver('2032-02-01 06:00:00'))->toBeTrue();
})->with([
    'the office looks' => [fn () => w25y_look('OPS')],
    'an admin looks' => [fn () => w25y_look('ADM')],
    'the medical lead looks' => [fn () => w25y_look('ML')],
    'a sign-in' => [fn () => DB::table('users')->where('id', $this->user->id)->update(['last_login_at' => now()])],
    'a job of ours touches the rows' => [fn () => DB::table('vault_items')->where('id', $this->paper->id)->update(['updated_at' => now()])],
    'somebody else has a paper' => [fn () => VaultItem::factory()->create(['created_at' => now()])],
]);

function w25y_look(string $role): void
{
    DB::table('access_logs')->insert(['occurred_at' => now(), 'user_id' => test()->user->id, 'role' => $role, 'person_id' => test()->person->id, 'subject_type' => 'vault_items',
        'subject_id' => test()->paper->id, 'basis' => 'own']);
}

it('is never over while something is open, and is when that has ended', function (Closure $open): void {
    $end = $open->call($this);
    expect(w25y_isOver('2045-01-01 06:00:00'))->toBeFalse();
    $end();
    expect(w25y_isOver('2045-01-01 06:00:00'))->toBeTrue();
})->with([
    'an order at a partner' => [fn () => w25y_open(ServiceOrder::factory()->create(['person_id' => $this->person->id]), 'cancelled')],
    'a consult that runs' => [fn () => w25y_open(Consult::factory()->inProgress()->create(['person_id' => $this->person->id,
        'booking_id' => Booking::factory()->create(['person_id' => $this->person->id, 'status' => 'completed'])->id]), 'ended', ['ended_at' => '2027-01-15 07:00:00', 'service_outcome' => 'enough'])],
    'a booking that waits for a doctor' => [fn () => w25y_open(Booking::factory()->create(['person_id' => $this->person->id, 'status' => 'pending_payment']), 'expired')],
    'a complaint' => [fn () => w25y_open(Complaint::factory()->create(['person_id' => $this->person->id, 'status' => 'open']), 'closed', ['closed_at' => '2027-01-15 07:00:00',
        'resolved_at' => '2027-01-15 07:00:00', 'resolution_enc' => 'x'])],
    'something that went wrong and is looked into' => [fn () => w25y_open(IncidentFixtures::reported(['person_id' => $this->person->id]), 'closed',
        ['closed_at' => '2027-01-15 07:00:00', 'root_cause_enc' => 'x', 'actions_enc' => 'x'])],
    'the same, about a consult only' => [fn () => w25y_open(IncidentFixtures::reported(['consult_id' => $this->consult->id]), 'closed',
        ['closed_at' => '2027-01-15 07:00:00', 'root_cause_enc' => 'x', 'actions_enc' => 'x'])],
    'a talk with support' => [fn () => w25y_open(SupportThread::factory()->create(['person_id' => $this->person->id, 'user_id' => $this->user->id, 'status' => 'open']), 'closed', ['closed_at' => '2027-01-15 07:00:00'])],
    'a task of the office' => [fn () => w25y_open(SupportTask::factory()->create(['person_id' => $this->person->id, 'status' => 'open']), 'cancelled')],
    'a chat a doctor has not answered' => [fn () => w25y_open(DoctorChat::factory()->create(['person_id' => $this->person->id]), 'expired')],
    'a request about the data' => [fn () => w25y_open(DataRightsRequest::factory()->create(['person_id' => $this->person->id, 'requested_by' => $this->user->id, 'type' => 'correction',
        'status' => 'received']), 'refused', ['closed_at' => '2027-01-15 07:00:00'])],
    'a payment on its way' => [fn () => w25y_open(Payment::factory()->create(['status' => 'pending',
        'checkout_id' => Checkout::factory()->create(['person_id' => $this->person->id, 'payer_user_id' => $this->user->id])->id]), 'expired')],
    'money the patient owes' => [function (): Closure {
        $due = PatientDue::factory()->create(['person_id' => $this->person->id, 'payer_user_id' => $this->user->id, 'booking_id' => $this->booking->id, 'status' => 'open']);
        // The office has called the patient about the visit; that task is not asked here.
        DB::table('support_tasks')->update(['status' => 'cancelled']);

        return w25y_open($due, 'waived', ['waived_by' => $this->user->id, 'waive_reason' => 'Paid at the desk']);
    }],
]);

/** @param  array<string, string>  $more */
function w25y_open(object $row, string $status, array $more = []): Closure
{
    // What happened long ago: only its state is asked here, so its end goes past the state machines of the modules.
    return function () use ($row, $status, $more): void {
        DB::statement("SET LOCAL session_replication_role = 'replica'");
        DB::table($row->getTable())->where('id', $row->getKey())->update(['status' => $status] + $more);
        DB::statement("SET LOCAL session_replication_role = 'origin'");
    };
}

it('counts for a child from the 18th birthday, in Dhaka', function (): void {
    $child = Person::factory()->create(['birth_date' => '2020-05-10', 'user_id' => null]);
    VaultItem::factory()->create(['person_id' => $child->id, 'created_at' => $this->clock->now()]);

    expect(w25y_isOver('2032-02-01 06:00:00', $child))->toBeFalse()
        ->and(w25y_isOver('2043-05-09 17:59:59', $child))->toBeFalse()->and(w25y_isOver('2043-05-09 18:00:01', $child))->toBeTrue()
        ->and(app(HealthRecordYears::class)->endFor($child->id)?->toIso8601String())->toBe('2043-05-09T18:00:00+00:00');
});

it('keeps the time of an erased person: an adult five years, a child to five years after 18', function (?string $birth, string $before, string $after): void {
    DeletionFixtures::everythingIsBuilt();
    $this->person->forceFill(['birth_date' => $birth])->save();
    ErasureFixtures::run(ErasureFixtures::due($this->clock, $this->person));

    expect($this->person->refresh()->erased_at)->not->toBeNull()->and($this->person->birth_date)->toBeNull()
        ->and(w25y_isOver($before))->toBeFalse()->and(w25y_isOver($after))->toBeTrue();
})->with(['an adult' => ['1980-03-01', '2032-01-01 06:00:00', '2032-07-01 06:00:00'], 'a child' => ['2020-05-10', '2042-01-01 06:00:00', '2043-06-01 06:00:00']]);

it('is not asked for somebody with an empty record', function (): void {
    $nobody = Person::factory()->create(['birth_date' => '1980-01-01', 'user_id' => null]);

    expect(app(HealthRecordYears::class)->endFor($nobody->id))->toBeNull();
});
