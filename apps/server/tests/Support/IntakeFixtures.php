<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Models\User;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Models\PrivacyRule;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Models\IntakeForm;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/** The form and the recording of a booking, for the tests of WP-12a group C. */
final class IntakeFixtures
{
    /** What a patient writes. No answer, log, notice, address or error may ever repeat it. */
    public const string PROBLEM = 'তিন দিন ধরে জ্বর আর কাশি';

    /** @return array{answers: array<string, string>, version: string|null} as the page sends it */
    public static function sent(array $answers = [], ?string $version = null): array
    {
        return ['answers' => ['problem' => self::PROBLEM, ...$answers], 'version' => $version];
    }

    public static function url(Booking $booking, string $what = 'intake'): string
    {
        return "/app/people/{$booking->person_id}/bookings/{$booking->id}/{$what}";
    }

    /** The page of the booking, where the form stands and where a write goes back to. */
    public static function page(Booking $booking): string
    {
        return "/app/people/{$booking->person_id}/bookings/{$booking->id}";
    }

    public static function save(User $user, Booking $booking, array $answers = [], ?string $version = null): TestResponse
    {
        PeopleFixtures::web($user);

        return PeopleFixtures::form('put', self::url($booking), self::sent($answers, $version), self::page($booking));
    }

    /** @return array<string, string>|null what is stored, read through the model */
    public static function stored(Booking $booking): ?array
    {
        return IntakeForm::query()->where('booking_id', $booking->id)->first()?->answers_enc;
    }

    /** Past the Actions: only the state matters to the form. A state that takes no time lets the slot go first. */
    public static function put(Booking $booking, string $status): Booking
    {
        if ($status === 'confirmed') {
            DB::table('slots')->where('id', $booking->slot_id)->update(['status' => 'booked', 'booking_id' => $booking->id, 'hold_expires_at' => null]);
        }
        DB::table('bookings')->where('id', $booking->id)->update(['status' => $status]);

        return $booking->refresh();
    }

    public static function hide(Booking $booking, User $from): void
    {
        PrivacyRule::factory()->create([
            'person_id' => $booking->person_id, 'item_type' => 'consult', 'hidden_from_user_id' => $from->id,
            'item_id' => DB::table('consults')->where('booking_id', $booking->id)->value('id'),
        ]);
        app()->forgetScopedInstances();
    }

    /** An adult of the family with whom the bookings are only shared. */
    public static function reader(Person $person): User
    {
        [$reader, $own] = PeopleFixtures::patient('Salma Khatun');
        PeopleFixtures::adult(PeopleFixtures::group($person), $own, manages: false);
        PeopleFixtures::share($person, $reader, ['bookings']);
        app()->forgetScopedInstances();

        return $reader;
    }

    /** What the audit log says of these actions, without the hash of the row, which is no text. */
    public static function audited(string $like): string
    {
        return DB::table('audit_logs')->where('action', 'like', $like)->orderBy('occurred_at')->orderBy('id')->get(['action', 'subject_type', 'before', 'after', 'reason'])
            ->map(fn (object $row): string => implode(' ', (array) $row))->implode("\n");
    }

    /** A no as the client gets it: everything but the id of the request and the id that was asked. @return array{int, string|null, string|null} */
    public static function asSent(TestResponse $answer, string $id): array
    {
        $body = str_replace($id, '<id>', (string) $answer->getContent());

        return [$answer->status(), $answer->headers->get('ETag'), preg_replace('/"request_id":"[^"]*"/', '"request_id":""', $body)];
    }
}
