<?php

declare(strict_types=1);

use App\Core\Crypto\BlindIndex;
use App\Core\Database\Casts\Bytea;
use App\Core\Ids\SystemActor;
use App\Core\Notify\Models\MessageLog;
use App\Core\Notify\Models\ScheduledNotification;
use App\Models\User;
use App\Modules\Accounts\Models\Person;
use App\Modules\Admin\Models\Area;
use App\Modules\Booking\Models\Booking;
use App\Modules\Calls\Models\Consult;
use App\Modules\Services\Models\Partner;
use App\Modules\Support\Models\Complaint;
use App\Modules\Support\Models\ComplaintEvent;
use App\Modules\Support\Models\DangerSign;
use App\Modules\Support\Models\Helpline;
use App\Modules\Support\Models\Hospital;
use App\Modules\Support\Models\Review;
use App\Modules\Support\Models\SupportMessage;
use App\Modules\Support\Models\SupportTask;
use App\Modules\Support\Models\SupportThread;
use Carbon\CarbonImmutable;
use Database\Factories\Support\SupportRuleSets;
use Database\Seeders\Foundation\PermissionCatalogueSeeder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AccessFixtures;

/*
 * M09 Notifications, trust and support (spec/02 section 10, plan-WP-04 group D): what the database itself refuses.
 * notification_templates and notifications are WP-02 kit tables with their own tests.
 */

/** A uuid that matches no row. */
function supportMissingId(): string
{
    return (string) Str::uuid7();
}

/** Moves a rule set out of draft the way publishing does (sample mode, so one person may publish). */
function supportRuleSetTo(string $ruleSetId, string $status): void
{
    $values = ['status' => $status];
    if ($status === 'active') {
        $values += ['published_by' => SystemActor::ID, 'published_at' => CarbonImmutable::now()];
    }
    DB::table('rule_sets')->where('id', $ruleSetId)->update($values);
}

describe('scheduled_notifications', function (): void {
    it('refuses values outside the spec rules', function (array $values, string $constraint): void {
        schemaRefuses(fn () => ScheduledNotification::factory()->create($values), $constraint);
    })->with([
        'status' => [['status' => 'queued'], 'scheduled_notifications_status_check'],
        'more than 10 snoozes' => [['snooze_count' => 11], 'scheduled_notifications_snooze_count_check'],
        'negative snoozes' => [['snooze_count' => -1], 'scheduled_notifications_snooze_count_check'],
        'missing user' => [['user_id' => supportMissingId()], 'scheduled_notifications_user_id_foreign'],
        'missing snoozed row' => [['snooze_count' => 1, 'snoozed_from_id' => supportMissingId()], 'scheduled_notifications_snoozed_from_id_foreign'],
    ]);

    it('accepts the edges: 10 snoozes, any notification uuid (no FK, notifications is partitioned)', function (): void {
        schemaAccepts(fn () => ScheduledNotification::factory()->create(['snooze_count' => 10]));
        schemaAccepts(fn () => ScheduledNotification::factory()->create(['status' => 'sent', 'notification_id' => supportMissingId()]));
    });

    it('refuses a row that is its own snooze, and a snooze that counts no snooze', function (): void {
        $id = supportMissingId();
        $first = ScheduledNotification::factory()->create();

        schemaRefuses(fn () => ScheduledNotification::factory()->create(['id' => $id, 'snooze_count' => 1, 'snoozed_from_id' => $id]), 'scheduled_notifications_snooze_self_check');
        schemaRefuses(fn () => ScheduledNotification::factory()->snoozeOf($first)->create(['snooze_count' => 0]), 'scheduled_notifications_snooze_chain_check');
    });

    it('schedules one reminder per thing, template, moment and login', function (): void {
        $first = ScheduledNotification::factory()->create();
        $same = ['user_id' => $first->user_id, 'ref_type' => $first->ref_type, 'ref_id' => $first->ref_id, 'template_key' => $first->template_key, 'fire_at' => $first->fire_at];

        schemaRefuses(fn () => ScheduledNotification::factory()->create($same), 'scheduled_notifications_ref_fire_user_unique');
        schemaAccepts(fn () => ScheduledNotification::factory()->create(['fire_at' => $first->fire_at->addMinute()] + $same));
        schemaAccepts(fn () => ScheduledNotification::factory()->create(['template_key' => 'booking.confirmed'] + $same));
    });

    it('snoozes one row at most once, and forgets the snoozed row when the retention job removes it (SET NULL)', function (): void {
        $first = ScheduledNotification::factory()->create(['status' => 'snoozed']);
        $second = ScheduledNotification::factory()->snoozeOf($first)->create();

        schemaRefuses(fn () => ScheduledNotification::factory()->snoozeOf($first)->create(['fire_at' => $first->fire_at->addHour()]), 'scheduled_notifications_snoozed_from_unique');

        $first->delete();

        expect($second->fresh()?->snoozed_from_id)->toBeNull()
            ->and($second->fresh()?->snooze_count)->toBe(1);
    });

    it('goes with its user (CASCADE, spec/02)', function (): void {
        $row = ScheduledNotification::factory()->create();

        User::query()->whereKey($row->user_id)->delete();

        expect(ScheduledNotification::query()->whereKey($row->id)->exists())->toBeFalse();
    });
});

describe('message_logs', function (): void {
    it('refuses values outside the spec rules', function (array $values, string $constraint): void {
        schemaRefuses(fn () => MessageLog::factory()->create($values), $constraint);
    })->with([
        'channel' => [['channel' => 'push'], 'message_logs_channel_check'],
        'a service that is no plain word' => [['provider' => 'Any Company Ltd.'], 'message_logs_provider_check'],
        'status' => [['status' => 'on its way'], 'message_logs_status_check'],
        'short blind index' => [['to_hash' => random_bytes(16)], 'message_logs_to_hash_check'],
        'sms through smtp' => [['provider' => 'smtp'], 'message_logs_provider_fits_channel_check'],
        'email through the sms gateway' => [['channel' => 'email', 'provider' => 'sms_gateway'], 'message_logs_provider_fits_channel_check'],
    ]);

    it('accepts every provider that fits its channel', function (): void {
        schemaAccepts(function (): void {
            MessageLog::factory()->create(['provider' => 'any_sms_company', 'provider_ref' => 'GW-1']);
            foreach (['log_only', 'mail_catcher', 'smtp'] as $provider) {
                MessageLog::factory()->create(['channel' => 'email', 'provider' => $provider, 'to_masked' => 'r***@example.com']);
            }
        });
    });

    it('puts each row in the partition of its month, and has no partition for a month not made yet', function (): void {
        $january = MessageLog::factory()->create(['created_at' => CarbonImmutable::parse('2027-01-15 10:00:00', 'UTC')]);
        $december = MessageLog::factory()->create(['created_at' => CarbonImmutable::parse('2026-12-31 23:59:59.999999', 'UTC')]);

        $partitionOf = fn (MessageLog $log): string => (string) DB::selectOne(
            'SELECT tableoid::regclass::text AS part FROM message_logs WHERE id = ?', [$log->id])->part;

        expect($partitionOf($january))->toBe('message_logs_2027_01')
            ->and($partitionOf($december))->toBe('message_logs_2026_12');
        schemaRefuses(fn () => MessageLog::factory()->create(['created_at' => CarbonImmutable::parse('2031-01-01', 'UTC')]), 'no partition of relation "message_logs"');
    });

    it('keeps the body encrypted and the number only as a 32-byte bytea blind index', function (): void {
        $log = MessageLog::factory()->to('+8801711000099')->create(['body_enc' => 'Your Dorodi code is 482913']);
        $raw = DB::selectOne('SELECT body_enc, pg_typeof(to_hash)::text AS hash_type, octet_length(to_hash) AS hash_len FROM message_logs WHERE id = ?', [$log->id]);

        expect($raw->body_enc)->not->toContain('482913')
            ->and($raw->hash_type)->toBe('bytea')
            ->and($raw->hash_len)->toBe(32)
            ->and($log->fresh()?->body_enc)->toBe('Your Dorodi code is 482913')
            ->and(MessageLog::query()->where('to_hash', Bytea::literal(BlindIndex::of(BlindIndex::PHONE, '+8801711000099')))->value('id'))
            ->toBe($log->id);
    });

    it('is never emptied at once: TRUNCATE is refused on the table and on a month', function (): void {
        MessageLog::factory()->create();

        schemaRefuses(fn () => DB::statement('TRUNCATE message_logs'), 'append-only table message_logs');
        schemaRefuses(fn () => DB::statement('TRUNCATE message_logs_2026_12'), 'append-only table message_logs_2026_12');
    });
});

describe('complaints', function (): void {
    it('refuses values outside the spec rules', function (array $values, string $constraint): void {
        schemaRefuses(fn () => Complaint::factory()->create($values), $constraint);
    })->with([
        'category' => [['category' => 'rudeness'], 'complaints_category_check'],
        'status' => [['status' => 'reopened'], 'a new one starts as open'],
        'closed at once' => [['status' => 'closed'], 'a new one starts as open'],
        'missing person' => [['person_id' => supportMissingId()], 'complaints_person_id_foreign'],
        'missing raiser' => [['raised_by' => supportMissingId()], 'complaints_raised_by_foreign'],
        'missing booking' => [['booking_id' => supportMissingId()], 'complaints_booking_id_foreign'],
        'missing assignee' => [['assigned_to' => supportMissingId()], 'complaints_assigned_to_foreign'],
    ]);

    it('accepts a closed complaint about a real booking, and any consult uuid until 001100', function (): void {
        schemaAccepts(fn () => Complaint::factory()->closed()->create(['booking_id' => Booking::factory(), 'consult_id' => Consult::factory()]));
        schemaAccepts(fn () => Complaint::factory()->create(['person_id' => null, 'category' => 'privacy']));
    });

    it('keeps complaint numbers unique', function (): void {
        $complaint = Complaint::factory()->create();

        schemaRefuses(fn () => Complaint::factory()->create(['number' => $complaint->number]), 'complaints_number_unique');
    });

    it('keeps the description and resolution encrypted', function (): void {
        $complaint = Complaint::factory()->closed('Refund issued')->create(['description_enc' => 'Doctor never joined']);
        $raw = DB::table('complaints')->where('id', $complaint->id)->first();

        expect($raw->description_enc)->not->toContain('Doctor never joined')
            ->and($raw->resolution_enc)->not->toContain('Refund issued')
            ->and($complaint->fresh()?->description_enc)->toBe('Doctor never joined')
            ->and($complaint->fresh()?->resolution_enc)->toBe('Refund issued');
    });

    it('keeps the person, raiser and booking (RESTRICT) and forgets a removed assignee (SET NULL)', function (): void {
        $staff = User::factory()->kind('staff')->create();
        // A caregiver raised it: the person's own login is also held by persons.user_id.
        $complaint = Complaint::factory()->create([
            'raised_by' => User::factory(), 'booking_id' => Booking::factory()->create(['status' => 'cancelled'])->id, 'assigned_to' => $staff->id,
        ]);

        schemaRefuses(fn () => Person::query()->whereKey($complaint->person_id)->delete(), 'complaints_person_id_foreign');
        schemaRefuses(fn () => User::query()->whereKey($complaint->raised_by)->delete(), 'complaints_raised_by_foreign');
        schemaRefuses(fn () => Booking::query()->whereKey($complaint->booking_id)->delete(), 'complaints_booking_id_foreign');

        $staff->delete();

        expect($complaint->fresh()?->assigned_to)->toBeNull();
    });
});

describe('complaint_events', function (): void {
    it('refuses values outside the complaints status list and a user that does not exist', function (array $values, string $constraint): void {
        schemaRefuses(fn () => ComplaintEvent::factory()->create($values), $constraint);
    })->with([
        'from_status' => [['from_status' => 'reopened'], 'complaint_events_from_status_check'],
        'to_status' => [['to_status' => 'done'], 'complaint_events_to_status_check'],
        'no to_status' => [['to_status' => null], 'null value in column "to_status"'],
        'missing user' => [['by_user_id' => supportMissingId()], 'complaint_events_by_user_id_foreign'],
        'missing complaint' => [['complaint_id' => supportMissingId()], 'complaint_events_complaint_id_foreign'],
    ]);

    it('accepts a first event without from_status and a move with an encrypted note', function (): void {
        $event = ComplaintEvent::factory()->create(['from_status' => 'open', 'to_status' => 'escalated', 'note_enc' => 'Sent to medical lead', 'visible_to_patient' => false]);

        expect(DB::table('complaint_events')->where('id', $event->id)->value('note_enc'))->not->toContain('medical lead')
            ->and($event->fresh()?->note_enc)->toBe('Sent to medical lead');
        schemaAccepts(fn () => ComplaintEvent::factory()->create());
    });

    it('is append-only: UPDATE, DELETE and TRUNCATE are refused by the database', function (): void {
        $row = ComplaintEvent::factory()->create();

        schemaRefuses(fn () => DB::table('complaint_events')->where('id', $row->id)->update(['to_status' => 'closed']), 'append-only table complaint_events');
        schemaRefuses(fn () => DB::table('complaint_events')->where('id', $row->id)->delete(), 'append-only table complaint_events');
        // The question at the commit, now: nothing may wait on the table when it is emptied at once.
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        schemaRefuses(fn () => DB::statement('TRUNCATE complaint_events'), 'append-only table complaint_events');
    });

    it('lets a complaint with its history leave only by retention', function (): void {
        $row = ComplaintEvent::factory()->create();

        schemaRefuses(fn () => Complaint::query()->whereKey($row->complaint_id)->delete(), 'complaints: rows leave only by retention');
    });

    it('keeps the user who wrote an event (RESTRICT)', function (): void {
        $row = ComplaintEvent::factory()->create();

        schemaRefuses(fn () => User::query()->whereKey($row->by_user_id)->delete(), 'complaint_events_by_user_id_foreign');
    });
});

describe('support_threads', function (): void {
    it('refuses values outside the spec rules', function (array $values, string $constraint): void {
        schemaRefuses(fn () => SupportThread::factory()->create($values), $constraint);
    })->with([
        'kind' => [['kind' => 'email'], 'support_threads_kind_check'],
        'status' => [['status' => 'resolved'], 'support_threads_status_check'],
        'closed without a time' => [['status' => 'closed'], 'support_threads_closed_check'],
        'missing user' => [['user_id' => supportMissingId()], 'support_threads_user_id_foreign'],
        'missing person' => [['person_id' => supportMissingId()], 'support_threads_person_id_foreign'],
        'missing assignee' => [['assigned_to' => supportMissingId()], 'support_threads_assigned_to_foreign'],
    ]);

    it('accepts a call-back about a profile and a closed chat', function (): void {
        schemaAccepts(fn () => SupportThread::factory()->create([
            'kind' => 'call_back', 'person_id' => Person::factory(), 'preferred_call_at' => CarbonImmutable::now()->addHour(), 'status' => 'waiting_user',
        ]));
        schemaAccepts(fn () => SupportThread::factory()->create(['status' => 'closed', 'closed_at' => CarbonImmutable::now()]));
    });

    it('keeps the user (RESTRICT) and forgets a removed assignee (SET NULL)', function (): void {
        $staff = User::factory()->kind('staff')->create();
        $thread = SupportThread::factory()->create(['assigned_to' => $staff->id]);

        schemaRefuses(fn () => User::query()->whereKey($thread->user_id)->delete(), 'support_threads_user_id_foreign');
        $staff->delete();

        expect($thread->fresh()?->assigned_to)->toBeNull();
    });
});

describe('support_messages', function (): void {
    it('refuses values outside the spec rules', function (array $values, string $constraint): void {
        schemaRefuses(fn () => SupportMessage::factory()->create($values), $constraint);
    })->with([
        'sender_side' => [['sender_side' => 'bot'], 'support_messages_sender_side_check'],
        'neither text nor file' => [['body_enc' => null], 'support_messages_content_check'],
        'missing sender' => [['sender_user_id' => supportMissingId()], 'support_messages_sender_user_id_foreign'],
        'missing file' => [['file_id' => supportMissingId()], 'support_messages_file_id_foreign'],
        'missing thread' => [['thread_id' => supportMissingId(), 'sender_user_id' => User::factory()], 'support_messages_thread_id_foreign'],
    ]);

    it('accepts a file without text and a staff reply', function (): void {
        $message = SupportMessage::factory()->withFile()->create();

        schemaAccepts(fn () => SupportMessage::factory()->create([
            'thread_id' => $message->thread_id, 'sender_user_id' => User::factory()->kind('staff'), 'sender_side' => 'staff',
        ]));
        schemaRefuses(fn () => DB::table('files')->where('id', $message->file_id)->delete(), 'support_messages_file_id_foreign');
    });

    it('keeps the text encrypted', function (): void {
        $message = SupportMessage::factory()->create(['body_enc' => 'My NID is on the photo']);

        expect(DB::table('support_messages')->where('id', $message->id)->value('body_enc'))->not->toContain('NID')
            ->and($message->fresh()?->body_enc)->toBe('My NID is on the photo');
    });

    it('is append-only: UPDATE, DELETE and TRUNCATE are refused by the database', function (): void {
        $row = SupportMessage::factory()->create();

        schemaRefuses(fn () => DB::table('support_messages')->where('id', $row->id)->update(['sender_side' => 'staff']), 'append-only table support_messages');
        schemaRefuses(fn () => DB::table('support_messages')->where('id', $row->id)->delete(), 'append-only table support_messages');
        schemaRefuses(fn () => DB::statement('TRUNCATE support_messages'), 'append-only table support_messages');
    });

    it('lets a thread with its messages leave only by retention', function (): void {
        $row = SupportMessage::factory()->create();

        schemaRefuses(fn () => SupportThread::query()->whereKey($row->thread_id)->delete(), 'support_threads: rows leave only by retention');
    });
});

describe('support_tasks', function (): void {
    it('refuses values outside the spec rules', function (array $values, string $constraint): void {
        schemaRefuses(fn () => SupportTask::factory()->create($values), $constraint);
    })->with([
        'kind' => [['kind' => 'survey'], 'support_tasks_kind_check'],
        'status' => [['status' => 'closed'], 'support_tasks_status_check'],
        'missing person' => [['person_id' => supportMissingId()], 'support_tasks_person_id_foreign'],
        'missing booking' => [['booking_id' => supportMissingId()], 'support_tasks_booking_id_foreign'],
        'missing assignee' => [['assigned_to' => supportMissingId()], 'support_tasks_assigned_to_foreign'],
    ]);

    it('accepts a call-back about a real booking, any consult uuid until 001100, and an encrypted outcome', function (): void {
        $task = SupportTask::factory()->done('Patient rebooked')->create([
            'kind' => 'call_back', 'booking_id' => Booking::factory(), 'consult_id' => Consult::factory(), 'assigned_to' => User::factory()->kind('staff'),
        ]);

        expect(DB::table('support_tasks')->where('id', $task->id)->value('outcome_note_enc'))->not->toContain('rebooked')
            ->and($task->fresh()?->outcome_note_enc)->toBe('Patient rebooked');
    });

    it('keeps the person (RESTRICT) and forgets a removed assignee (SET NULL)', function (): void {
        $staff = User::factory()->kind('staff')->create();
        $task = SupportTask::factory()->create(['assigned_to' => $staff->id]);

        schemaRefuses(fn () => Person::query()->whereKey($task->person_id)->delete(), 'support_tasks_person_id_foreign');
        $staff->delete();

        expect($task->fresh()?->assigned_to)->toBeNull();
    });
});

// What the guard of 015030 adds (a consult held to its end, who decides, what never changes): ReviewGuardTest.
describe('reviews', function (): void {
    it('refuses a new one outside the spec rules', function (array $values, string $constraint): void {
        schemaRefuses(fn () => Review::factory()->create($values), $constraint);
    })->with([
        'author_side' => [['author_side' => 'staff'], 'reviews_author_side_check'],
        'rating 0' => [['rating' => 0], 'reviews_rating_check'],
        'rating 6' => [['rating' => 6], 'reviews_rating_check'],
        'missing author' => [['author_user_id' => supportMissingId()], 'reviews_author_user_id_foreign'],
    ]);

    it('refuses a decision outside the spec rules', function (array $values, string $constraint): void {
        $review = Review::factory()->create();
        $this->seed(PermissionCatalogueSeeder::class);
        $by = AccessFixtures::staff(['OPS'])->id;
        schemaRefuses(fn () => $review->forceFill(['moderated_by' => $by, ...$values])->save(), $constraint);
    })->with([
        'rejected without a reason' => [['status' => 'rejected', 'moderated_at' => CarbonImmutable::now()], 'reviews_rejected_check'],
        'approved without a moderation time' => [['status' => 'approved', 'words_left_out' => 'insult'], 'reviews_moderated_check'],
        'approved without its words, and without saying why' => [['status' => 'approved', 'moderated_at' => CarbonImmutable::now()], 'reviews_words_left_out_check'],
    ]);

    it('takes stars from the patient side, and only from there', function (): void {
        schemaRefuses(fn () => Review::factory()->byDoctor()->create(['rating' => 4]), 'reviews_rating_side_check');
        schemaAccepts(fn () => Review::factory()->byDoctor()->create());
        schemaAccepts(fn () => Review::factory()->create(['rating' => 1]));
        schemaAccepts(fn () => Review::factory()->create(['rating' => 5, 'comment_enc' => null]));
        schemaRefuses(fn () => Review::factory()->create(['rating' => null]), 'reviews_stars_check');
    });

    it('takes one review per side per consult', function (): void {
        $first = Review::factory()->create();

        schemaRefuses(fn () => Review::factory()->create(['consult_id' => $first->consult_id]), 'reviews_consult_side_unique');
        schemaAccepts(fn () => Review::factory()->byDoctor()->create(['consult_id' => $first->consult_id]));
    });

    it('forgets a removed moderator (SET NULL)', function (): void {
        $this->seed(PermissionCatalogueSeeder::class);
        $moderator = AccessFixtures::staff(['OPS'], null);
        $approved = Review::factory()->approvedBy($moderator)->create();
        DB::table('user_roles')->where('user_id', $moderator->id)->delete();
        $moderator->delete();

        expect($approved->fresh()?->moderated_by)->toBeNull();
        schemaRefuses(fn () => User::query()->whereKey($approved->author_user_id)->delete(), 'reviews_author_user_id_foreign');
    });
});

describe('helplines, hospitals and danger_signs', function (): void {
    it('refuses values outside the spec rules', function (string $model, array $values, string $constraint): void {
        schemaRefuses(fn () => $model::factory()->create($values), $constraint);
    })->with([
        'helpline scope' => [Helpline::class, ['scope' => 'city', 'area_id' => supportMissingId()], 'helplines_scope_check'],
        'national helpline with an area' => [Helpline::class, ['area_id' => supportMissingId()], 'helplines_scope_area_check'],
        'district helpline without an area' => [Helpline::class, ['scope' => 'district'], 'helplines_scope_area_check'],
        'hospital kind' => [Hospital::class, ['kind' => 'pharmacy'], 'hospitals_kind_check'],
        'latitude past the pole' => [Hospital::class, ['lat' => '90.500000'], 'hospitals_lat_check'],
        'longitude past the date line' => [Hospital::class, ['lng' => '-180.500000'], 'hospitals_lng_check'],
        'latitude without longitude' => [Hospital::class, ['lng' => null], 'hospitals_position_check'],
        'danger sign applies_to' => [DangerSign::class, ['applies_to' => 'teen'], 'danger_signs_applies_to_check'],
        'danger sign action' => [DangerSign::class, ['action' => 'book_later'], 'danger_signs_action_check'],
        'missing helpline rule set' => [Helpline::class, ['rule_set_id' => supportMissingId()], 'helplines_rule_set_id_foreign'],
        'missing hospital rule set' => [Hospital::class, ['rule_set_id' => supportMissingId()], 'hospitals_rule_set_id_foreign'],
        'missing danger sign rule set' => [DangerSign::class, ['rule_set_id' => supportMissingId()], 'danger_signs_rule_set_id_foreign'],
    ]);

    // The area columns were joined to areas in 2026_12_14_001200 (AreasSchemaTest proves the FKs and the level rule).
    // The partner column was joined to partners in 2026_12_14_001900.
    it('accepts the edges, and refuses a made-up partner', function (): void {
        schemaAccepts(fn () => Helpline::factory()->create(['scope' => 'upazila', 'area_id' => Area::factory()->create()->id, 'available' => null]));
        schemaAccepts(fn () => Hospital::factory()->create(['lat' => null, 'lng' => null, 'partner_id' => Partner::factory(), 'phone' => null, 'address' => null]));
        schemaRefuses(fn () => Hospital::factory()->create(['partner_id' => supportMissingId()]), 'hospitals_partner_id_foreign');
        schemaAccepts(fn () => Hospital::factory()->create(['lat' => '-90.000000', 'lng' => '180.000000']));
    });

    it('keeps coordinates as numeric(9,6) and phrase lists as text arrays', function (): void {
        $hospital = Hospital::factory()->create(['lat' => '22.701234', 'lng' => '90.353456']);
        $sign = DangerSign::factory()->create(['ai_trigger_phrases_en' => ['chest pain, "crushing"', 'NULL']]);

        expect($hospital->fresh()?->lat)->toBe('22.701234')
            ->and(DB::selectOne("SELECT format_type(atttypid, atttypmod) AS t FROM pg_attribute WHERE attrelid = 'hospitals'::regclass AND attname = 'lat'")->t)
            ->toBe('numeric(9,6)')
            ->and($sign->fresh()?->ai_trigger_phrases_en)->toBe(['chest pain, "crushing"', 'NULL']);
    });

    it('takes one code per danger sign rule set', function (): void {
        $first = DangerSign::factory()->create();

        schemaRefuses(fn () => DangerSign::factory()->create(['rule_set_id' => $first->rule_set_id, 'code' => $first->code]), 'danger_signs_rule_set_code_unique');
        schemaAccepts(fn () => DangerSign::factory()->create(['rule_set_id' => $first->rule_set_id, 'code' => 'chest_pain']));
        schemaAccepts(fn () => DangerSign::factory()->create(['code' => $first->code]));
    });

    it('lets a draft rule set take, change and lose entries', function (string $model): void {
        /** @var class-string<Model> $model */
        $entry = $model::factory()->create();

        schemaAccepts(function () use ($model, $entry): void {
            $model::factory()->create(['rule_set_id' => $entry->getAttribute('rule_set_id'), 'sort' => 2]);
            $entry->update(['sort' => 5]);
            $entry->delete();
        });
    })->with([Helpline::class, Hospital::class, DangerSign::class]);

    it('freezes the entries once their rule set leaves draft', function (string $model, string $status): void {
        /** @var class-string<Model> $model */
        $entry = $model::factory()->create();
        $ruleSetId = (string) $entry->getAttribute('rule_set_id');
        supportRuleSetTo($ruleSetId, $status);

        schemaRefuses(fn () => $model::factory()->create(['rule_set_id' => $ruleSetId]), 'its entries are frozen');
        schemaRefuses(fn () => $entry->update(['sort' => 9]), 'its entries are frozen');
        schemaRefuses(fn () => $entry->delete(), 'its entries are frozen');
    })->with([Helpline::class, Hospital::class, DangerSign::class])->with(['in_review', 'active']);

    it('refuses moving an entry into or out of a frozen rule set', function (string $model, string $kind): void {
        /** @var class-string<Model> $model */
        $draftEntry = $model::factory()->create();
        $frozenEntry = $model::factory()->create();
        $frozenSet = (string) $frozenEntry->getAttribute('rule_set_id');
        supportRuleSetTo($frozenSet, 'in_review');

        schemaRefuses(fn () => $draftEntry->update(['rule_set_id' => $frozenSet]), 'its entries are frozen');
        schemaRefuses(fn () => $frozenEntry->update(['rule_set_id' => SupportRuleSets::draft($kind)]), 'its entries are frozen');
    })->with([
        [Helpline::class, 'helplines'],
        [Hospital::class, 'hospitals'],
        [DangerSign::class, 'danger_signs'],
    ]);

    it('refuses an entry inside a rule set of another kind', function (string $model, string $otherKind): void {
        /** @var class-string<Model> $model */
        schemaRefuses(fn () => $model::factory()->create(['rule_set_id' => SupportRuleSets::draft($otherKind)]), "is of kind {$otherKind}");
    })->with([
        [Helpline::class, 'hospitals'],
        [Hospital::class, 'danger_signs'],
        [DangerSign::class, 'medicine_rules'],
    ]);

    it('refuses TRUNCATE and keeps a rule set while it has entries (RESTRICT)', function (string $model, string $table): void {
        /** @var class-string<Model> $model */
        $entry = $model::factory()->create();

        schemaRefuses(fn () => DB::statement("TRUNCATE {$table}"), "append-only table {$table}");
        schemaRefuses(fn () => DB::table('rule_sets')->where('id', $entry->getAttribute('rule_set_id'))->delete(), "{$table}_rule_set_id_foreign");
    })->with([
        [Helpline::class, 'helplines'],
        [Hospital::class, 'hospitals'],
        [DangerSign::class, 'danger_signs'],
    ]);
});
