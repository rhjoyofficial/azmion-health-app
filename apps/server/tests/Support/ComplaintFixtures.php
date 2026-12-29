<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Models\User;
use App\Modules\Accounts\Models\Person;
use App\Modules\Booking\Models\Booking;
use App\Modules\Support\Actions\Complaints\FileComplaint;
use App\Modules\Support\Actions\Complaints\MoveComplaint;
use App\Modules\Support\Actions\Complaints\ReplyToComplaint;
use App\Modules\Support\Models\Complaint;
use App\Modules\Support\Models\ContactMessage;
use App\Modules\Support\Support\CaseNumber;
use Database\Factories\Support\ComplaintFactory;
use Illuminate\Support\Facades\DB;

/** What the tests of complaints share (plan-WP-15, 15b): a visit with its doctor, a case that was filed, and the steps to its answer. */
final class ComplaintFixtures
{
    public const string WORDS = 'The doctor laughed at my question.';

    /** @return array{0: Booking, 1: User} a visit that is over, and the login of its doctor */
    public static function visit(User $patient, string $start = '2027-01-14 11:00'): array
    {
        $doctorId = CalendarFixtures::doctor();
        $booking = OfficeFixtures::row(self::person($patient)->id, $patient->id, $doctorId, 'completed', $start);

        $login = FlowsFixtures::login(['DOC']);
        DB::table('doctors')->where('id', $doctorId)->update(['user_id' => $login->id]);

        return [$booking, $login];
    }

    public static function person(User $patient): Person
    {
        return Person::query()->where('user_id', $patient->id)->sole();
    }

    public static function filed(User $filer, string $topic = 'technical', bool $clinical = false, ?string $visit = null, string $words = self::WORDS): Complaint
    {
        app()->forgetScopedInstances();
        $complaint = app(FileComplaint::class)->handle($filer, $topic, $words, $clinical, $visit);
        self::settle();

        return $complaint;
    }

    public static function taken(User $staff, Complaint $complaint): Complaint
    {
        app()->forgetScopedInstances();
        app(MoveComplaint::class)->take($staff, $complaint->id);
        self::settle();

        return $complaint->refresh();
    }

    /** Taken and answered by $staff. */
    public static function answered(User $staff, Complaint $complaint, string $answer = 'We have spoken with everybody.'): Complaint
    {
        self::taken($staff, $complaint);
        app(ReplyToComplaint::class)->resolve($staff, $complaint->id, $answer, null, true);
        self::settle();

        return $complaint->refresh();
    }

    /** One of the contact page, opened by $staff. */
    public static function fromContactPage(User $staff): Complaint
    {
        $message = ContactMessage::factory()->complaint()->create();
        // Letter for letter means the same sealed text (015025), so it goes past the model.
        $now = DB::table('contact_messages')->where('id', $message->id)->value('created_at');
        $id = (string) DB::table('complaints')->insertGetId([
            'number' => app(CaseNumber::class)->forComplaint(), 'raised_by' => $staff->id, 'contact_message_id' => $message->id, 'category' => 'doctor_conduct',
            'description_enc' => DB::table('contact_messages')->where('id', $message->id)->value('body_enc'), 'status' => 'open', 'due_at' => '2027-01-22 17:59:59+00', 'created_at' => $now,
        ]);
        $complaint = Complaint::query()->findOrFail($id);
        ComplaintFactory::line($complaint, null, 'open', $staff->id);
        self::settle();

        return $complaint;
    }

    /** What the database asks at the commit is asked now: the test transaction never commits. */
    public static function settle(): void
    {
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        DB::statement('SET CONSTRAINTS ALL DEFERRED');
    }

    /** The notices of $key, by login. @return list<string> */
    public static function told(string $key): array
    {
        return DB::table('notifications')->where('template_key', $key)->orderBy('user_id')->pluck('user_id')->all();
    }
}
