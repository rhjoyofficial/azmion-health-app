<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Files\FileStore;
use App\Core\Files\ObjectPath;
use App\Models\User;
use App\Modules\Accounts\Models\Person;
use App\Modules\Booking\Models\QueueEntry;
use App\Modules\Calls\Models\Consult;
use App\Modules\Foundation\Models\DeviceSession;
use App\Modules\Foundation\Models\UserRole;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Payments\Models\Checkout;
use App\Modules\Payments\Models\Payment;
use App\Modules\Services\Actions\Partner\AnswerOrder;
use App\Modules\Services\Actions\Partner\WorkOnOrder;
use Carbon\CarbonImmutable;
use Database\Factories;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/**
 * Two houses, two doctors and two laboratories (plan-WP-26 part 6). One of everything belongs to the first of each; the second one has the
 * same roles and the PIN, and knocks with the ids of the first. What a knock changes is taken back, so the next one finds the same world.
 */
final class Strangers
{
    /** What being signed in and sending a form once writes, whoever it is. */
    private const array OF_EVERY_REQUEST = ['device_sessions', 'personal_access_tokens', 'sessions', 'idempotency_keys'];

    /** Where the same word of an address means another thing: part of the address => which of the ids it is there. */
    private const array MEANS = [
        '~^console/chats/~' => ['chat' => 'talk'],
        '~^console/complaints/~' => ['complaint' => 'filed'],
        '~^console/shift-complaints/~' => ['complaint' => 'ofShift'],
        '~^console/settings/devices/~' => ['device' => 'desk'],
        '~^console/files/credential/~' => ['file' => 'scan'],
        '~voice-notes/~' => ['file' => 'voice'],
        '~^console/shifts/\{shift\}/members/~' => ['member' => 'seat'],
        '~^admin/partner/orders/\{order\}/report~' => ['order' => 'sampled', 'upload' => 'scans', 'item' => 'report'],
        '~/duty/(offers|patients)/~' => ['entry' => 'offered'],
    ];

    /** @var array<string, array<string, string>> login => the headers of the app */
    private array $apps = [];

    /**
     * @param  array<string, string>  $ids  name of a part of an address => what belongs to the first of the two
     * @param  array<string, array{0: User, 1: User}>  $pairs  side => whose it is, and the stranger
     * @param  string  $ownPerson  the person of the strange house
     */
    private function __construct(public readonly array $ids, private readonly array $pairs, public readonly string $ownPerson) {}

    public static function world(): self
    {
        $scene = CallScene::booked();
        PayFixtures::books();
        // Who is let in is asked here, not what is done afterwards.
        Queue::fake();
        test()->withoutVite();
        [$patient, $person, $doctor, $login] = [$scene->patient, $scene->person, $scene->doctor, $scene->doctorLogin];
        foreach (['DUT', 'SUP'] as $role) {
            if (! DB::table('user_roles')->join('roles', 'roles.id', '=', 'user_roles.role_id')->where(['user_id' => $login->id, 'code' => $role])->exists()) {
                UserRole::factory()->code($role)->create(['user_id' => $login->id]);
            }
        }
        $group = PeopleFixtures::group($person);
        [$neighbour, $own] = BookingFixtures::signedUp();
        PeopleFixtures::group($own);
        $lab = ServiceFixtures::lab();
        $of = ['person_id' => $person->id];

        $order = ServiceFixtures::sent($patient, $person->id, $lab)->id;
        $checkout = Checkout::factory()->paid()->create([...$of, 'payer_user_id' => $patient->id, 'purpose_id' => $scene->bookingId]);
        $payment = Payment::factory()->paid()->create(['checkout_id' => $checkout->id]);
        $item = VaultPapers::paper($person, withBytes: true);
        $second = RosterFixtures::doctor(['DUT'], 'Second Doctor');
        $shift = RosterFixtures::live($doctor, [$second]);
        $seat = (string) RosterFixtures::seat($shift, $second)?->id;
        // This one runs now, until the call begins.
        $now = RosterFixtures::live($doctor, [$second], '2027-01-15 09:00', CallScene::AT);
        $chat = Factories\DoctorPortal\DoctorChatFactory::new()->create([...$of, 'consult_id' => $scene->consultId, 'origin' => 'report_followup'])->id;
        DB::table('doctor_chats')->where('id', $chat)->update(['assigned_doctor_id' => $doctor->id, 'assigned_at' => now(), 'status' => 'assigned']);
        $talk = Factories\DoctorPortal\DoctorChatFactory::new()->create($of)->id;
        DB::table('doctor_chats')->where('id', $talk)->update(['claimed_shift_id' => $now->id, 'assigned_doctor_id' => $doctor->id, 'assigned_at' => now(), 'status' => 'assigned']);
        $waiting = QueueEntry::factory()->create(['duty_shift_id' => $now->id]);
        // The call is over, and this doctor writes.
        $consult = Consult::query()->findOrFail($scene->consultId);
        $consult->update(['status' => 'in_progress', 'started_at' => now()]);
        $consult->update(['status' => 'ended', 'ended_at' => now(), 'service_outcome' => 'enough', 'video_seconds' => 600]);
        RxFixtures::callOver($consult);
        $sampled = ServiceFixtures::sent($patient, $person->id, $lab)->id;
        ServiceFixtures::setting('services.lab_reports_open', true);
        $clerk = ServiceFixtures::partnerLogin($lab);
        app(AnswerOrder::class)->accept($clerk, $sampled);
        app(WorkOnOrder::class)->sampleTaken($clerk, $sampled);
        $version = RxFixtures::draft($consult->refresh());
        [$line, $hidden] = [RxFixtures::line($version, 'paracetamol'), RxFixtures::line($version, 'ibuprofen')];
        Factories\Prescriptions\PrescriptionVersionFactory::sign($version);
        $file = app(FileStore::class)->storeGenerated(ObjectPath::doctorCredential($doctor->id), '%PDF-1.4', 'application/pdf', createdBy: $login->id);
        $paper = Factories\Doctors\DoctorCredentialFactory::new()->create(['doctor_id' => $doctor->id, 'file_id' => $file->id]);
        $voice = VisitAiFixtures::speaks($scene->bookingRow());
        $danger = Factories\Vault\ObservationFactory::new()->critical()->create($of);

        return new self([
            'person' => $person->id, 'dependant' => PeopleFixtures::dependant($group)->id, 'group' => $group->id,
            'member' => PeopleFixtures::adult($group, BookingFixtures::signedUp()[1])->id,
            'invitation' => Factories\Accounts\AccountInvitationFactory::new()->create(['family_group_id' => $group->id, 'invited_by' => $patient->id])->id,
            'link' => Factories\Accounts\CaregiverLinkFactory::new()->active()->create([...$of, 'invited_by' => $patient->id])->id,
            'req' => Factories\Accounts\DataRightsRequestFactory::new()->create([...$of, 'requested_by' => $patient->id, 'type' => 'correction', 'assigned_to' => $login->id])->id,
            'consent' => Factories\Accounts\ConsentRecordFactory::new()->create([...$of, 'given_by_user_id' => $patient->id])->id,
            'rule' => Factories\Accounts\PrivacyRuleFactory::new()->create($of)->id,
            'allergy' => Factories\Accounts\PersonAllergyFactory::new()->create($of)->id,
            'condition' => Factories\Accounts\PersonConditionFactory::new()->create($of)->id,
            'change' => Factories\Accounts\PhoneChangeRequestFactory::new()->create(['user_id' => $patient->id])->id,
            'move' => Factories\Accounts\PhoneChangeRequestFactory::new()->support()->create(['user_id' => $patient->id])->id,
            'device' => Factories\Foundation\DeviceSessionFactory::new()->create(['user_id' => $patient->id])->id,
            'desk' => Factories\Foundation\DeviceSessionFactory::new()->create(['user_id' => $login->id])->id,

            'booking' => $scene->bookingId, 'consult' => $scene->consultId, 'doctor' => $doctor->id, 'chat' => $chat, 'talk' => $talk,
            'entry' => $waiting->id,
            'offered' => QueueEntry::factory()->create(['duty_shift_id' => $now->id, 'status' => 'offered', 'offered_doctor_id' => $second->id, 'offer_expires_at' => now()->addMinute()])->id,
            'template' => Factories\DoctorPortal\DoctorTemplateFactory::new()->create(['doctor_id' => $doctor->id])->id,
            'favourite' => Factories\DoctorPortal\DoctorFavouriteFactory::new()->create(['doctor_id' => $doctor->id])->id,
            'access' => Factories\Foundation\EmergencyAccessFactory::new()->create([...$of, 'user_id' => $login->id, 'context_id' => $scene->consultId])->id,

            'checkout' => $checkout->id, 'payment' => $payment->id,
            'invoice' => Factories\Payments\InvoiceFactory::new()->create(['checkout_id' => $checkout->id])->id,
            'refund' => Factories\Payments\RefundFactory::new()->create(['checkout_id' => $checkout->id, 'payment_id' => $payment->id])->id,
            'payout' => Factories\Payments\WalletPayoutFactory::new()->create(['user_id' => $patient->id])->id,
            'due' => Factories\Payments\PatientDueFactory::new()->create([...$of, 'booking_id' => $scene->bookingId])->id,
            'withdrawal' => Factories\Payments\WithdrawalRequestFactory::new()->create(['doctor_id' => $doctor->id])->id,
            'offer' => Factories\Payments\DoctorFeeOfferFactory::new()->create(['doctor_id' => $doctor->id, 'made_by_side' => 'admin'])->id,
            'order' => $order, 'sampled' => $sampled,

            'prescription' => $version->prescription_id,
            'conflict' => Factories\Prescriptions\PrescriptionPrivateConflictFactory::new()->create(['item_id' => $line->id, 'hidden_item_id' => $hidden->id])->getKey(),
            'reminder' => Factories\Prescriptions\MedicationReminderFactory::new()->create([...$of, 'prescription_item_id' => $line->id])->getKey(),
            'complaint' => Factories\Support\ComplaintFactory::new()->create([...$of, 'raised_by' => $patient->id])->id,
            'filed' => Factories\Support\ComplaintFactory::new()->create(['person_id' => null, 'raised_by' => $login->id])->id,
            'ofShift' => Factories\Support\ComplaintFactory::new()->create([
                'person_id' => DB::table('bookings')->where('id', $waiting->booking_id)->value('person_id'), 'booking_id' => $waiting->booking_id,
            ])->id,
            'statement' => Factories\Support\ComplaintStatementFactory::new()->create(['complaint_id' => Factories\Support\ComplaintFactory::new()->create([...$of, 'raised_by' => $patient->id, 'about_doctor_id' => $doctor->id])->id])->id,
            'thread' => Factories\Support\SupportThreadFactory::new()->create([...$of, 'user_id' => $patient->id])->id,
            'incident' => Factories\Admin\IncidentFactory::new()->create(['duty_shift_id' => $now->id])->id,

            'item' => $item->id, 'file' => (string) $item->file_id,
            'type' => (string) DB::table('observation_types')->where('code', 'potassium')->value('id'),
            'grant' => VaultFixtures::shareWithDoctor($item, $doctor->id),
            'upload' => Factories\Vault\UploadSessionFactory::new()->create([...$of, 'user_id' => $patient->id])->id,
            'scans' => Factories\Vault\UploadSessionFactory::new()->create([...$of, 'user_id' => $clerk->id, 'service_order_id' => $sampled])->id,
            'report' => VaultFixtures::item($person, ['service_order_id' => $sampled, 'source' => 'partner_lab'])->id,
            'value' => Factories\Vault\ObservationFactory::new()->create($of)->id,
            'alert' => Factories\Vault\CriticalAlertFactory::new()->taken($doctor->id)->create(['observation_id' => $danger->id, 'duty_shift_id' => $now->id, 'escalated_at' => now(), 'escalation' => 'no_outcome'])->id,

            'shift' => $shift->id, 'seat' => $seat,
            'request' => Factories\Doctors\DutyShiftSwapRequestFactory::new()->create(['duty_shift_member_id' => $seat, 'to_doctor_id' => $doctor->id, 'kind' => 'swap', 'colleague_answer' => 'waiting'])->id,
            'exception' => Factories\Doctors\ScheduleExceptionFactory::new()->create(['doctor_id' => $doctor->id])->id,
            'credential' => $paper->id, 'scan' => (string) $paper->file_id, 'voice' => (string) $voice->file_id,

            // No ids: a part of an address that is a word.
            'part' => 'papers', 'kind' => 'summary', 'version' => '1', 'key' => 'ai_listening',
        ], [
            'patient' => [$patient, $neighbour],
            'doctor' => [$login, RosterFixtures::login(RosterFixtures::doctor(['DUT', 'SUP'], 'Nasrin Akter'))],
            'line' => [RosterFixtures::login($second), RosterFixtures::login(RosterFixtures::doctor(['DUT', 'SUP'], 'Other Shift'))],
            // A supervisor stands before every alert, with a shift or without (plan-WP-18 decision 32): the stranger there is off duty.
            'alerts' => [$login, RosterFixtures::login(RosterFixtures::doctor(['DUT'], 'Off Duty'))],
            'partner' => [$clerk, ServiceFixtures::partnerLogin(ServiceFixtures::lab())],
        ], $own->id);
    }

    /** @return array{0: User, 1: User} whose things stand behind this address, and the stranger with the same role */
    public function pair(RoutingRoute $route): array
    {
        $uri = $route->uri();

        return $this->pairs[match (true) {
            str_contains($uri, 'critical-alerts') => 'alerts',
            str_contains($uri, 'duty/offers') || str_contains($uri, 'duty/patients') || str_ends_with($uri, 'swap-requests/{request}') => 'line',
            str_starts_with($uri, 'admin/partner/') => 'partner',
            str_starts_with($uri, 'console/') || str_contains($uri, '/doctor/') || str_contains($uri, '/duty/') => 'doctor',
            default => 'patient',
        }];
    }

    /** The same words, and ids that nobody has. @return array<string, string> */
    public function nowhere(): array
    {
        return array_map(static fn (string $id): string => Str::isUuid($id) ? (string) Str::uuid7() : $id, $this->ids);
    }

    /**
     * What somebody hears there, without the ids that were asked and what is new at every request, and what the knock has written.
     *
     * @param  array<string, string>  $ids
     * @return array{status: int, where: string, says: string, asks: list<string>, wrote: list<string>} `asks`: the boxes of the form that were filled in wrong
     */
    public function hear(User $user, RoutingRoute $route, array $ids): array
    {
        $uuids = array_values(array_filter($ids, Str::isUuid(...)));
        $plain = static fn (?string $text): string => (string) preg_replace(['/"request_id":"[^"]*"/', '/"active_role":("[A-Z]+"|null)/', '/signature=[0-9a-f]+/', '/expires=\d+/', '/nonce="[^"]*"/'], '', str_replace($uuids, '<id>', (string) $text));
        [$answer, $wrote] = $this->knock($user, $route, $ids);
        $errors = PeopleFixtures::errors($answer);
        $boxes = $answer->getStatusCode() === 422 ? array_keys((array) $answer->json('errors')) : array_keys(array_diff_key($errors, ['form' => true]));

        return ['status' => $answer->getStatusCode(), 'where' => $plain($answer->headers->get('Location')), 'says' => $plain((string) $answer->baseResponse->getContent().json_encode($errors)),
            'asks' => array_map(strval(...), $boxes), 'wrote' => $wrote];
    }

    /**
     * @param  array<string, string>  $ids
     * @return array{0: TestResponse, 1: list<string>}
     */
    private function knock(User $user, RoutingRoute $route, array $ids): array
    {
        foreach (self::MEANS as $of => $names) {
            $ids = preg_match($of, $route->uri()) === 1 ? [...$ids, ...array_map(static fn (string $name): string => $ids[$name], $names)] : $ids;
        }
        // The limits have their own tests; here one login knocks some hundred times.
        Cache::flush();
        [$method, $name, $parts] = [$route->methods()[0], (string) $route->getName(), array_intersect_key($ids, array_flip($route->parameterNames()))];
        $isSigned = isset($parts['file']) || str_contains(implode(' ', $route->gatherMiddleware()), 'signed');
        $path = $isSigned ? URL::temporarySignedRoute($name, now()->addMinutes(5), $parts) : route($name, $parts, false);
        $sent = $method === 'GET' ? [] : self::sent($ids, $route->uri());
        $isApp = str_starts_with($route->uri(), 'api/');
        $headers = $isApp ? $this->app($user) : ['X-Inertia' => 'true', 'X-Requested-With' => 'XMLHttpRequest', 'referer' => url('/app/account'), 'Idempotency-Key' => (string) Str::uuid7()];
        app('auth')->forgetGuards();
        app()->forgetScopedInstances();
        $test = test()->flushSession()->flushHeaders();
        if (! $isApp) {
            $session = FlowsFixtures::webSession($user, match (true) {
                str_starts_with($route->uri(), 'console/') => Surface::Console,
                str_starts_with($route->uri(), 'admin/') => Surface::Admin,
                default => Surface::PatientWeb,
            });
            DeviceSession::query()->where('user_id', $user->id)->update(['step_up_at' => CarbonImmutable::now()]);
            $test->actingAs($user)->withSession($session);
        }
        $before = self::written();
        DB::beginTransaction();
        try {
            $answer = match (true) {
                $isApp => $test->json($method, $path, $sent, $headers),
                $method === 'GET' => $test->get($path),
                default => $test->{strtolower($method)}($path, $sent, $headers),
            };
        } finally {
            [$wrote, $seen] = self::changed($before);
            DB::rollBack();
        }
        foreach ($seen as $table => $rows) {
            if ($rows !== self::rows($table)) {
                $wrote[] = $table;
            }
        }

        return [$answer, $wrote];
    }

    /** @return array<string, string> */
    private function app(User $user): array
    {
        $this->apps[$user->id] ??= (static function () use ($user): array {
            [$token, $device] = FlowsFixtures::appToken($user, $user->account_kind === 'doctor' ? Surface::DoctorApp : Surface::PatientApp);
            DeviceSession::query()->whereKey($device)->update(['step_up_at' => CarbonImmutable::now()]);

            return ['Authorization' => 'Bearer '.$token, 'Accept-Language' => 'en'];
        })();

        return [...$this->apps[$user->id], 'Idempotency-Key' => (string) Str::uuid7(), 'If-Match' => 'W/"'.str_repeat('0', 32).'"'];
    }

    /** @return array<string, array{0: int, 1: int}> table => rows put in or taken out, and rows changed, since the test began */
    private static function written(): array
    {
        return DB::table('pg_stat_xact_user_tables')->whereNotIn('relname', self::OF_EVERY_REQUEST)->whereRaw('n_tup_ins + n_tup_upd + n_tup_del > 0')
            ->selectRaw('relname, n_tup_ins + n_tup_del AS moved, n_tup_upd AS changed')->get()
            ->mapWithKeys(static fn (object $row): array => [(string) $row->relname => [(int) $row->moved, (int) $row->changed]])->all();
    }

    /**
     * A lock of ours writes a row as it was (`updated_at = updated_at`), so the rows of a changed table are read: they are compared with what
     * stands there when the knock has been taken back.
     *
     * @param  array<string, array{0: int, 1: int}>  $before
     * @return array{0: list<string>, 1: array<string, string>} tables with a new row or one less; table => its rows, where one was changed
     */
    private static function changed(array $before): array
    {
        [$wrote, $seen] = [[], []];
        foreach (self::written() as $table => [$moved, $changed]) {
            [$movedBefore, $changedBefore] = $before[$table] ?? [0, 0];
            if ($moved !== $movedBefore) {
                $wrote[] = $table;
            } elseif ($changed !== $changedBefore) {
                $seen[$table] = self::rows($table);
            }
        }

        return [$wrote, $seen];
    }

    private static function rows(string $table): string
    {
        return (string) DB::table($table)->selectRaw("string_agg(md5(row_to_json({$table})::text), ',' ORDER BY row_to_json({$table})::text) AS rows")->value('rows');
    }

    /** What every form is sent: the boxes of all of them together. @param array<string, string> $ids @return array<string, mixed> */
    private static function sent(array $ids, string $uri): array
    {
        $own = match (true) {
            str_ends_with($uri, '/dependants') => ['birth_date' => str_starts_with($uri, 'api/') ? '2020-01-01' : '01/01/2020', 'ticks' => ['guardian'], 'versions' => ['guardian' => 1], 'shownLocale' => 'bn'],
            str_ends_with($uri, '/dependants/{dependant}') => ['reason' => 'other'],
            str_contains($uri, '/allergies/') => ['substance' => 'Penicillin', 'severity' => 'mild'],
            str_contains($uri, '/conditions/') => ['condition' => 'Asthma', 'status' => 'active'],
            str_ends_with($uri, '/vault/items/{item}'), str_ends_with($uri, '/vault-items/{item}') => ['kind' => 'report', 'title' => 'Blood', 'occurred_on' => '2027-01-10'],
            str_ends_with($uri, '/extend') => ['ends_at' => '2027-01-20T12:00:00Z'],
            str_ends_with($uri, '{consult}/prescription') => RxFixtures::draftInput([]),
            str_contains($uri, 'corrections/') => ['answer' => 'refused'],
            str_contains($uri, '/work/ai/items/') => ['decision' => null],
            str_ends_with($uri, '{consult}/close') => ['kind' => 'no_prescription'],
            str_contains($uri, 'medicine-reminders/') => ['isOn' => true, 'times' => ['08:00']],
            str_ends_with($uri, '{consult}/report') => ['papers' => [$ids['item']]],
            str_ends_with($uri, '/pharmacy') => ['version_id' => $ids['prescription'], 'partner_id' => $ids['order'], 'item_ids' => [$ids['item']], 'agree' => true, 'text_version' => 1, 'text_locale' => 'bn'],
            str_ends_with($uri, '{order}/decline') => ['reason' => 'no_time'],
            str_ends_with($uri, '{order}/offer') => ['lines' => [['id' => $ids['item'], 'has' => true, 'pieces' => 1, 'taka' => 10]]],
            str_ends_with($uri, 'report/{item}/withdraw') => ['reason' => 'wrong_file'],
            str_ends_with($uri, '/escalate') => ['kind' => 'medication'],
            default => [],
        };
        $words = 'A plain sentence that is long enough for every box.';

        return [...array_fill_keys(['reason', 'note', 'words', 'answer', 'cause', 'actions', 'body', 'text', 'question', 'subjective', 'objective', 'assessment', 'plan', 'address'], $words),
            'old_code' => '123456', 'new_code' => '123456', 'phone' => '01712345678', 'confirmed' => true, 'relationship' => 'daughter', 'member_id' => $ids['member'],
            'name' => 'Rahim Mia', 'sex' => 'male', 'upazila_id' => BookingFixtures::upazila(), 'preferred_language' => 'bn', 'scopes' => ['bookings'],
            'severity' => 'low', 'kind' => 'referral', 'action' => 'cancel', 'once_key' => (string) Str::uuid7(), 'to_doctor_id' => $ids['doctor'], 'doctor_id' => $ids['doctor'],
            'use_wallet' => false, 'total' => 500, 'button' => 'paid', 'offersVisit' => false, 'wordsHash' => str_repeat('a', 64), 'day' => '2027-01-15', 'version' => 'W/"'.str_repeat('0', 32).'"',
            'stars' => 5, 'topic' => 'technical', 'visit' => $ids['booking'], 'clinical' => true, 'names_visit' => false, 'upload_id' => $ids['upload'], 'page_count' => 1, 'from_pdf' => false,
            'original_bytes' => 1000, 'page_no' => 1, 'file' => UploadedFile::fake()->image('page.jpg', 1414, 2000), 'seen_doctor_id' => $ids['doctor'], 'outcome' => 'contacted_patient', ...$own];
    }
}
