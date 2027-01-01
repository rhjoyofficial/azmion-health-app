<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\DataRights\Retention\Models\RetentionRun;
use App\Core\DataRights\Retention\RetentionNight;
use App\Core\Time\TestClock;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Models\PersonAllergy;
use App\Modules\Accounts\Models\PersonCondition;
use App\Modules\Accounts\Models\User;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Models\DangerSignCheck;
use App\Modules\Booking\Models\IntakeForm;
use App\Modules\Booking\Models\Referral;
use App\Modules\Booking\Models\VoiceNote;
use App\Modules\Calls\Models\CallMessage;
use App\Modules\Calls\Models\Consult;
use App\Modules\DoctorPortal\Models\ConsultNote;
use App\Modules\DoctorPortal\Models\DoctorChat;
use App\Modules\DoctorPortal\Models\DoctorChatMessage;
use App\Modules\Prescriptions\Models\FollowUpPlan;
use App\Modules\Prescriptions\Models\MedicationReminder;
use App\Modules\Prescriptions\Models\Prescription;
use App\Modules\Prescriptions\Models\PrescriptionStart;
use App\Modules\Vault\Models\CriticalAlert;
use App\Modules\Vault\Models\Observation;
use App\Modules\Vault\Models\TimelineEntry;
use App\Modules\Vault\Models\UploadSession;
use App\Modules\Vault\Models\VaultItem;
use App\Modules\Vault\Models\VaultItemPage;
use Database\Factories\DoctorPortal\ConsultNoteFactory;
use Illuminate\Support\Facades\DB;

/** One whole health record with something in every table of it, and the way to make it years old. */
final class HealthRecordFixtures
{
    public const string RULE = 'core.health_record';

    /** What a record that is over leaves nothing in, with the way from a row to its person. */
    public const array GONE = [
        'person_allergies' => 'person_id = ?', 'person_conditions' => 'person_id = ?', 'danger_sign_checks' => 'person_id = ?',
        'intake_forms' => 'booking_id IN (SELECT id FROM bookings WHERE person_id = ?)', 'voice_notes' => 'booking_id IN (SELECT id FROM bookings WHERE person_id = ?)',
        'referrals' => 'from_consult_id IN (SELECT id FROM consults WHERE person_id = ?)', 'call_messages' => 'consult_id IN (SELECT id FROM consults WHERE person_id = ?)',
        'consult_notes' => 'consult_id IN (SELECT id FROM consults WHERE person_id = ?)', 'doctor_chats' => 'person_id = ?',
        'vault_items' => 'person_id = ?', 'upload_sessions' => 'person_id = ?', 'observations' => 'person_id = ?', 'timeline_entries' => 'person_id = ?',
        'prescriptions' => 'person_id = ?', 'medication_reminders' => 'person_id = ?',
    ];

    /** Tables with moments that make up the age of a record; the rows of everybody, so make somebody young after this. */
    private const array AGED = ['persons', 'bookings', 'consults', 'checkouts', 'service_orders', 'prescription_versions', 'prescription_items', 'prescription_shares', 'prescription_starts',
        'follow_up_plans', 'doctor_chat_messages', 'vault_item_pages', 'critical_alerts', 'reviews', 'consent_records'];

    /** The clock stands at the real time: the doors in the database look at their own one. */
    public static function boot(): TestClock
    {
        VaultFixtures::boot();

        return PharmacyFixtures::boot();
    }

    /**
     * A record with a paper of every kind, of an adult.
     *
     * @return array{user: User, person: Person, booking: Booking, consult: Consult, prescription: Prescription, files: list<string>}
     */
    public static function whole(string $name = 'Rahima Begum'): array
    {
        [$user, $person] = PeopleFixtures::patient($name);
        $person->forceFill(['birth_date' => '1980-03-01', 'upazila_id' => $person->upazila_id ?? BookingFixtures::upazila()])->save();
        $sign = DangerSignCheck::factory()->create(['person_id' => $person->id]);
        $booking = Booking::factory()->create(['person_id' => $person->id, 'booked_by_user_id' => $user->id, 'danger_check_id' => $sign->id]);
        $consult = Consult::factory()->closed()->create(['booking_id' => $booking->id, 'person_id' => $person->id, 'service_outcome' => 'enough']);
        DB::table('bookings')->where('id', $booking->id)->update(['status' => 'completed']);
        $note = ConsultNote::factory()->create(['consult_id' => $consult->id]);
        $note->update(ConsultNoteFactory::signature($note));
        CallMessage::factory()->create(['consult_id' => $consult->id, 'sender_user_id' => $user->id]);
        IntakeForm::factory()->create(['booking_id' => $booking->id]);
        $voice = VoiceNote::factory()->create(['booking_id' => $booking->id]);
        Referral::factory()->create(['from_consult_id' => $consult->id, 'from_doctor_id' => $consult->doctor_id, 'status' => 'expired']);
        PersonAllergy::factory()->create(['person_id' => $person->id, 'recorded_by' => $user->id]);
        PersonCondition::factory()->create(['person_id' => $person->id, 'recorded_by' => $user->id]);

        $files = [ErasureFixtures::file($person, 'vault'), ErasureFixtures::file($person, 'vault'), (string) $voice->file_id];
        $upload = UploadSession::factory()->create(['person_id' => $person->id, 'user_id' => $user->id, 'status' => 'reduced']);
        $paper = VaultItem::factory()->create(['person_id' => $person->id, 'uploaded_by' => $user->id, 'file_id' => $files[0]]);
        VaultItemPage::factory()->create(['vault_item_id' => $paper->id, 'upload_session_id' => $upload->id, 'file_id' => $files[1]]);
        $upload->update(['vault_item_id' => $paper->id, 'status' => 'confirmed']);
        $prescription = RxFixtures::signedFor($person->id, 'paracetamol', ['prior_evidence_vault_item_id' => $paper->id, 'prior_evidence_confirmed' => true]);
        $version = (string) $prescription->current_version_id;
        $files[] = $pdf = ErasureFixtures::file($person, 'clinical-docs');
        DB::table('prescription_versions')->where('id', $version)->update(['pdf_file_id' => $pdf]);
        DB::table('consults')->where('id', $prescription->consult_id)->update(['status' => 'ended', 'ended_at' => now(), 'service_outcome' => 'enough']);
        DB::table('bookings')->where('person_id', $person->id)->update(['status' => 'completed']);
        VaultItem::factory()->create(['person_id' => $person->id, 'uploaded_by' => $user->id, 'kind' => 'prescription', 'source' => 'system', 'file_id' => $pdf, 'prescription_version_id' => $version]);
        MedicationReminder::factory()->create(['prescription_item_id' => PharmacyFixtures::items($version)[0], 'person_id' => $person->id]);
        PrescriptionStart::factory()->create(['version_id' => $version, 'said_by' => $user->id]);
        FollowUpPlan::factory()->create(['version_id' => $version]);

        $chat = DoctorChat::factory()->create(['person_id' => $person->id]);
        DoctorChatMessage::factory()->create(['chat_id' => $chat->id, 'sender_user_id' => $user->id]);
        DB::table('doctor_chats')->where('id', $chat->id)->update(['status' => 'closed']);
        $value = Observation::factory()->critical()->create(['person_id' => $person->id, 'vault_item_id' => $paper->id]);
        $alert = CriticalAlert::factory()->handled()->create(['observation_id' => $value->id, 'doctor_chat_id' => $chat->id]);
        Observation::factory()->critical()->create(['person_id' => $person->id, 'folded_into_alert_id' => $alert->id]);
        $followUp = Booking::factory()->create(['person_id' => $person->id, 'booked_by_user_id' => $user->id, 'kind' => 'alert_followup', 'critical_alert_id' => $alert->id]);
        DB::table('bookings')->where('id', $followUp->id)->update(['status' => 'expired']);
        DB::table('critical_alerts')->where('id', $alert->id)->update(['followup_booking_id' => $followUp->id]);
        TimelineEntry::factory()->create(['person_id' => $person->id, 'ref_id' => $paper->id]);

        self::pastGuards(static fn () => DB::update('UPDATE bookings SET scheduled_start = created_at WHERE person_id = ?', [$person->id]));

        return ['user' => $user, 'person' => $person->refresh(), 'booking' => $booking->refresh(), 'consult' => $consult->refresh(), 'prescription' => $prescription->refresh(), 'files' => $files];
    }

    /** A paper that a doctor really signed on the console, with a seal that holds: one that a pharmacy and the nightly check believe. */
    public static function signedPaper(Person $person): Prescription
    {
        [$paper] = PharmacyFixtures::paper($person, true);
        self::pastGuards(static fn () => DB::update("UPDATE bookings SET status = 'completed', scheduled_start = created_at WHERE person_id = ? AND status = 'pending_payment'", [$person->id]));
        auth()->logout();

        return $paper;
    }

    /**
     * Everything that is there happened this much earlier: `5 years 1 hour`. Past the guards, because no guard lets a signed moment move.
     *
     * @param  literal-string  $time
     */
    public static function older(string $time): void
    {
        self::pastGuards(static function () use ($time): void {
            foreach ([...self::AGED, ...array_keys(self::GONE)] as $table) {
                $moments = array_column(DB::select("SELECT column_name AS name FROM information_schema.columns WHERE table_schema = 'public' AND table_name = ? AND data_type LIKE 'timestamp%'", [$table]), 'name');
                DB::update("UPDATE {$table} SET ".implode(', ', array_map(static fn (string $moment): string => "{$moment} = {$moment} - ?::interval", $moments)), array_fill(0, count($moments), $time));
            }
        });
    }

    public static function pastGuards(callable $change): void
    {
        DB::statement("SET LOCAL session_replication_role = 'replica'");
        $change();
        DB::statement("SET LOCAL session_replication_role = 'origin'");
    }

    /** @return array<string, int> table => rows that lead to this person, only where there are some */
    public static function left(Person $person): array
    {
        $left = [];
        foreach (self::GONE as $table => $whose) {
            $left[$table] = DB::table($table)->whereRaw($whose, [$person->id])->count();
        }

        return array_filter($left);
    }

    /** Two nights, because the first one only counts; the second one's run. */
    public static function nights(): RetentionRun
    {
        self::night();
        test()->clock->advance('24 hours');

        return self::night();
    }

    public static function night(): RetentionRun
    {
        app()->forgetScopedInstances();

        return app(RetentionNight::class)->run(self::RULE)[0]->refresh();
    }
}
