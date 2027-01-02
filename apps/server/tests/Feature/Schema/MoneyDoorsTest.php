<?php

declare(strict_types=1);

use App\Core\Ledger\EntryKind;
use App\Models\User;
use App\Modules\Accounts\Models\Person;
use App\Modules\Booking\Models\Booking;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Payments\Models\Checkout;
use App\Modules\Payments\Models\PatientDue;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\Refund;
use Database\Factories\Payments\PatientDueFactory;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Support\DatabaseHardening;
use Tests\Support\PayFixtures;

/*
 * Migration 2026_12_24_013016: which words of the office may vanish, which money rows of a sample person a reset may delete, and what
 * stays shut (plan-WP-13 decision 48, and the way of ConsentSampleDoorTest).
 */

const MONEY_DOORS = '2026_12_24_013016_add_doors_to_money_guards';

/** A paid basket of this person: at the practice bank or not, sample or not. @return array{0: Checkout, 1: Payment} */
function mdoor_paid(bool $isSample = true, string $gateway = 'practice'): array
{
    $user = User::factory()->create(['is_sample' => $isSample]);
    $person = Person::factory()->create(['user_id' => $user->id, 'is_sample' => $isSample]);
    $checkout = Checkout::factory()->paid()->create(['person_id' => $person->id, 'payer_user_id' => $user->id]);
    $payment = Payment::factory()->paid()->create(['checkout_id' => $checkout->id, 'amount_taka' => $checkout->total_taka, 'gateway' => $gateway]);

    return [$checkout, $payment];
}

/** One row of this table that hangs on the basket. */
function mdoor_row(string $table, Checkout $checkout, Payment $payment): string
{
    return match ($table) {
        'payments' => $payment->id,
        'payment_events' => (string) DB::table('payment_events')->insertGetId(['payment_id' => $payment->id, 'source' => 'status_query', 'payload' => '{}', 'received_at' => now()]),
        'refunds' => Refund::factory()->walkedTo('initiated')->create(['checkout_id' => $checkout->id, 'payment_id' => $payment->id])->id,
        'patient_dues' => PatientDue::factory()->create(['person_id' => $checkout->person_id, 'payer_user_id' => $checkout->payer_user_id])->id,
        'doctor_earnings' => mdoor_earning($checkout->person_id),
        'money_approvals' => mdoor_approval($checkout->payer_user_id),
    };
}

function mdoor_earning(string $personId): string
{
    $bookingId = Booking::factory()->create(['person_id' => $personId])->id;

    return (string) DB::table('doctor_earnings')->insertGetId(['doctor_id' => Doctor::factory()->create()->id, 'kind' => 'consult', 'booking_id' => $bookingId, 'share_taka' => 400,
        'earned_at' => now(), 'posted_entry_id' => PatientDueFactory::sampleEntryId(EntryKind::FeeSplit)]);
}

/** A request about money of this payer. $end null: it still waits. */
function mdoor_approval(?string $payerId, ?string $end = 'refused', array $values = []): string
{
    $staff = User::factory()->kind('staff')->count(2)->create();
    $id = (string) DB::table('money_approvals')->insertGetId(['kind' => 'held_payment', 'subject_id' => (string) Str::uuid7(), 'amount_taka' => 2000, 'beneficiary_user_id' => $payerId,
        'reason' => 'She rang and was upset', 'payload_hash' => DB::raw("decode(repeat('ab', 32), 'hex')"), 'requested_by' => $staff[0]->id, 'expires_at' => now()->addDays(7), ...$values]);
    if ($end !== null) {
        DB::table('money_approvals')->where('id', $id)->update(['status' => $end, 'decided_by' => $staff[1]->id]);
    }

    return $id;
}

/** Runs $write with the flag the reset sets; what is refused is rolled back, and the flag with it. */
function mdoor_open(Closure $write, string $value = 'on'): mixed
{
    return DB::transaction(function () use ($write, $value): mixed {
        DB::select("SELECT set_config('dorodi.sample_reset', ?, true)", [$value]);
        $answer = $write();
        DB::select("SELECT set_config('dorodi.sample_reset', '', true)");

        return $answer;
    });
}

beforeEach(fn () => PayFixtures::books());

const MDOOR_REFUSED = [
    'payments' => 'never deleted', 'payment_events' => 'append-only table payment_events', 'refunds' => 'never deleted',
    'patient_dues' => 'never deleted', 'doctor_earnings' => 'never removed', 'money_approvals' => 'never deleted',
];

const MDOOR_CHANGE = [
    'payments' => ['tran_id' => 'PXXXXXXXXXXXXXXXXXXXXXXXXX'], 'payment_events' => ['source' => 'ipn'], 'refunds' => ['gateway_refund_no' => 'RXXXXXXXXXXXXXXXXXXXXXXXXX'],
    'patient_dues' => ['amount_taka' => 1], 'doctor_earnings' => ['share_taka' => 1], 'money_approvals' => ['amount_taka' => 1],
];

describe('the reset of sample data', function (): void {
    it('may delete a money row of a sample person', function (string $table): void {
        $id = mdoor_row($table, ...mdoor_paid());

        expect(mdoor_open(fn (): int => DB::table($table)->where('id', $id)->delete()))->toBe(1)->and(DB::table($table)->where('id', $id)->exists())->toBeFalse();
    })->with(array_keys(MDOOR_REFUSED));

    it('may not without the flag, with another word in it, or for a real person', function (string $table): void {
        $id = mdoor_row($table, ...mdoor_paid());
        $real = mdoor_row($table, ...mdoor_paid(isSample: false));
        $delete = fn (string $row): Closure => fn (): int => DB::table($table)->where('id', $row)->delete();

        schemaRefuses($delete($id), MDOOR_REFUSED[$table]);
        schemaRefuses(fn () => mdoor_open($delete($id), 'yes'), MDOOR_REFUSED[$table]);
        schemaRefuses(fn () => mdoor_open($delete($real)), MDOOR_REFUSED[$table]);
    })->with(array_keys(MDOOR_REFUSED));

    it('may not touch money of the real bank, or a refund beside such money', function (string $table): void {
        $id = mdoor_row($table, ...mdoor_paid(gateway: 'sslcommerz'));

        schemaRefuses(fn () => mdoor_open(fn (): int => DB::table($table)->where('id', $id)->delete()), MDOOR_REFUSED[$table]);
    })->with(['payments', 'payment_events', 'refunds']);

    it('may not touch a practice payment when the same basket has a real one', function (): void {
        [$checkout, $payment] = mdoor_paid();
        Payment::factory()->create(['checkout_id' => $checkout->id, 'status' => 'failed', 'gateway' => 'sslcommerz']);
        $refund = mdoor_row('refunds', $checkout, $payment);

        schemaRefuses(fn () => mdoor_open(fn (): int => DB::table('refunds')->where('id', $refund)->delete()), 'never deleted');
        schemaRefuses(fn () => mdoor_open(fn (): int => DB::table('payments')->where('id', $payment->id)->delete()), 'never deleted');
    });

    it('counts the patient, never a sample doctor alone', function (): void {
        [$checkout] = mdoor_paid(isSample: false);
        $id = mdoor_earning($checkout->person_id);
        DB::table('doctors')->update(['is_sample' => true]);

        schemaRefuses(fn () => mdoor_open(fn (): int => DB::table('doctor_earnings')->where('id', $id)->delete()), 'never removed');
    });

    it('needs a parent: a notice of no payment and a request without a payer stay', function (): void {
        $event = (string) DB::table('payment_events')->insertGetId(['payment_id' => null, 'source' => 'ipn', 'payload' => '{}', 'received_at' => now()]);
        $approval = mdoor_approval(null, 'refused', ['kind' => 'setting_value', 'payload' => '{"key": "x", "value": 1}']);

        schemaRefuses(fn () => mdoor_open(fn (): int => DB::table('payment_events')->where('id', $event)->delete()), 'append-only');
        schemaRefuses(fn () => mdoor_open(fn (): int => DB::table('money_approvals')->where('id', $approval)->delete()), 'never deleted');
    });

    it('changes no row and empties no table', function (string $table): void {
        $paid = mdoor_paid();
        // The basket is judged now: the due of the next line comes after it was paid.
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        DB::statement('SET CONSTRAINTS ALL DEFERRED');
        $id = mdoor_row($table, ...$paid);

        schemaRefuses(fn () => mdoor_open(fn (): int => DB::table($table)->where('id', $id)->update(MDOOR_CHANGE[$table])), '');
        // A table with a check that still waits cannot be emptied at all, and that is not the answer asked for here.
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        // Of the tables that hang on it one may speak first.
        try {
            mdoor_open(fn (): bool => DB::statement("TRUNCATE {$table} CASCADE"));
            $answer = 'emptied';
        } catch (QueryException $e) {
            $answer = $e->getMessage();
        }
        expect($answer)->toMatch('/TRUNCATE refused|never removed|never deleted/');
    })->with(array_keys(MDOOR_REFUSED));
});

describe('the words of the office about a payer', function (): void {
    beforeEach(function (): void {
        $this->payer = User::factory()->create()->id;
        $this->write = fn (string $id, array $values): Closure => fn (): int => DB::table('money_approvals')->where('id', $id)->update($values);
        $this->words = fn (string $id): string => (string) DB::table('money_approvals')->where('id', $id)->value('reason');
    });

    it('may vanish from a request that is over', function (string $end): void {
        $id = mdoor_approval($this->payer, $end);

        expect(($this->write)($id, ['reason' => '(erased text)', 'updated_at' => now()])())->toBe(1)->and(($this->words)($id))->toBe('(erased text)');
    })->with(['approved', 'refused']);

    it('may not become other words, and nothing else may change with them', function (array $values): void {
        $id = mdoor_approval($this->payer);

        schemaRefuses(($this->write)($id, $values), 'never changes again');
        expect(($this->words)($id))->toBe('She rang and was upset');
    })->with([
        'other words' => [['reason' => 'Somebody writes something else']],
        'almost the same' => [['reason' => '(erased text) and more']],
        'the sum too' => [['reason' => '(erased text)', 'amount_taka' => 1]],
        'the state too' => [['reason' => '(erased text)', 'status' => 'approved']],
        'the payer too' => [['reason' => '(erased text)', 'beneficiary_user_id' => null]],
        'the day too' => [['reason' => '(erased text)', 'expires_at' => '2030-01-01 00:00:00+00']],
    ]);

    it('protects a column that comes later', function (): void {
        DB::statement('ALTER TABLE money_approvals ADD COLUMN of_tomorrow text NULL');
        $id = mdoor_approval($this->payer);

        schemaRefuses(($this->write)($id, ['reason' => '(erased text)', 'of_tomorrow' => 'x']), 'never changes again');
    });

    it('stay while the request waits', function (): void {
        $id = mdoor_approval($this->payer, null);

        schemaRefuses(($this->write)($id, ['reason' => '(erased text)']), 'is set once');
    });

    it('stay where no payer is named: why a limit was changed is evidence about the office', function (): void {
        $id = mdoor_approval(null, 'approved', ['kind' => 'setting_value', 'payload' => '{"key": "x", "value": 1}']);

        schemaRefuses(($this->write)($id, ['reason' => '(erased text)']), 'never changes again');
    });

    it('on a held payment are written once, and can only go', function (): void {
        [, $payment] = mdoor_paid();
        $write = fn (?string $words): Closure => fn (): int => DB::table('payments')->where('id', $payment->id)->update(['hold_note' => $words]);

        schemaRefuses($write('too short'), 'payments_hold_note_check');
        schemaRefuses($write(str_repeat('x', 501)), 'payments_hold_note_check');
        schemaAccepts($write('The bank said it is their card'));
        schemaAccepts($write('The bank said it is their card'));
        schemaRefuses($write('It was somebody else, I think'), 'is written once');
        schemaAccepts($write(null));
    });
});

it('puts the guards back word for word on the way down, and the doors on the way up', function (): void {
    $names = ['payments_delete_guard', 'refunds_delete_guard', 'patient_dues_delete_guard', 'doctor_earnings_guard', 'money_approvals_guard'];
    $bodies = fn (): array => DB::table('pg_proc')->whereIn('proname', $names)->whereRaw('pronamespace = current_schema()::regnamespace')->orderBy('proname')->pluck('prosrc', 'proname')->all();
    $squeeze = fn (string $text): string => (string) preg_replace('/\s+/', ' ', $text);
    $built = $squeeze(implode("\n", array_map(static fn (string $name): string => (string) file_get_contents(database_path("migrations/{$name}.php")), [
        '2026_12_13_000910_create_payment_tables', '2026_12_24_013005_extend_payments', '2026_12_24_013010_extend_refunds_dues_and_papers', '2026_12_24_013015_create_earnings_and_differences'])));
    $events = fn (): string => (string) DB::table('pg_trigger')->join('pg_proc', 'pg_proc.oid', '=', 'pg_trigger.tgfoid')->where('tgname', 'payment_events_append_only')->value('proname');
    $migration = require database_path('migrations/'.MONEY_DOORS.'.php');
    $withDoors = $bodies();

    DatabaseHardening::off();
    $migration->down();
    expect($bodies())->toHaveCount(5)->and($events())->toBe('core_refuse_change')->and(Schema::hasColumn('payments', 'hold_note'))->toBeFalse()
        ->and(DB::table('pg_proc')->whereIn('proname', ['payment_events_guard', 'payments_hold_note_guard'])->count())->toBe(0);
    foreach ($bodies() as $body) {
        expect($built)->toContain($squeeze($body))->and($body)->not->toContain('sample_reset');
    }
    $migration->up();
    DatabaseHardening::on();
    expect($bodies())->toBe($withDoors)->and($events())->toBe('payment_events_guard');
});

it('does not go back over words that stand nowhere else', function (): void {
    [, $payment] = mdoor_paid();
    DB::table('payments')->where('id', $payment->id)->update(['hold_note' => 'The bank said it is their card']);

    expect(fn () => (require database_path('migrations/'.MONEY_DOORS.'.php'))->down())->toThrow(RuntimeException::class, '1 payments with the words');
});
