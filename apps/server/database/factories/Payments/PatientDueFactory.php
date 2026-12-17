<?php

declare(strict_types=1);

namespace Database\Factories\Payments;

use App\Core\Ledger\Book;
use App\Core\Ledger\EntryKind;
use App\Core\Ledger\JournalLine;
use App\Core\Ledger\LedgerAccounts;
use App\Core\Ledger\LedgerPoster;
use App\Modules\Accounts\Models\Person;
use App\Modules\Booking\Models\Booking;
use App\Modules\DoctorPortal\Models\BookingIntervention;
use App\Modules\Payments\Models\PatientDue;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Default: an open 100 taka due of a fresh patient, raised on that patient's own booking, with its raising entry
 * (posted through LedgerPoster, so it balances at commit).
 *
 * @extends Factory<PatientDue>
 */
final class PatientDueFactory extends Factory
{
    protected $model = PatientDue::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'person_id' => Person::factory(),
            'payer_user_id' => fn (array $attributes) => Person::query()->whereKey($attributes['person_id'])->value('user_id'),
            'booking_id' => fn (array $attributes) => Booking::factory()->create(['person_id' => $attributes['person_id']])->id,
            // The intervention the due was raised for, on the same booking (composite FK, plan-WP-05 decision 3).
            'booking_intervention_id' => fn (array $attributes): string => (string) BookingIntervention::factory()
                ->create(['booking_id' => $attributes['booking_id']])->getKey(),
            'amount_taka' => 100,
            'status' => 'open',
            'raised_entry_id' => fn (): string => self::sampleEntryId(EntryKind::FeeDifference),
        ];
    }

    /**
     * A real, balanced 1 taka money entry for a column that links to journal_entries. It moves 1 taka between the
     * available earnings of two made-up doctors (the one account type that may go negative), so it needs no chart.
     */
    public static function sampleEntryId(EntryKind $kind): string
    {
        $accounts = app(LedgerAccounts::class);
        $from = $accounts->forOwner('2110-doctor-payable-available', 'doctor', (string) Str::uuid7());
        $to = $accounts->forOwner('2110-doctor-payable-available', 'doctor', (string) Str::uuid7());

        return app(LedgerPoster::class)->post(
            Book::MoneyBdt,
            $kind,
            'sample',
            (string) Str::uuid7(),
            [JournalLine::debit($from, 1), JournalLine::credit($to, 1)],
        )->id;
    }
}
