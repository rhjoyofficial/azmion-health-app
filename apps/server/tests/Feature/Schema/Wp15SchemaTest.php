<?php

declare(strict_types=1);

use App\Core\Notify\Models\ScheduledNotification;
use App\Models\User;
use App\Modules\Accounts\Models\Person;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\IndexPlan;

/*
 * Messages (plan-WP-15 "Database first"), migrations 2026_12_24_015000, 015005 and 015010:
 * - 015000: a row of message_logs is the order, the state and the proof of one SMS or mail; its states move one way only;
 * - 015005: a thing that may happen once, and the parts of a day per pot;
 * - 015010: two logins may have the same reminder.
 * Everything by raw SQL: no class of ours stands in between.
 */

const WP15_MIGRATIONS = [
    '2026_12_24_015000_make_message_logs_the_way_out',
    '2026_12_24_015005_create_notice_keys_and_sms_day_pots',
    '2026_12_24_015010_extend_scheduled_notifications',
];

const WP15_STATES = ['queued', 'waiting', 'sending', 'logged', 'sent', 'delivered', 'failed', 'unknown', 'skipped'];

const WP15_POTS = ['code_staff', 'code_known', 'code_new', 'critical', 'urgent', 'night_alarm', 'normal'];

/** A row by raw SQL: a queued SMS to a login, unless told otherwise. @param array<string, mixed> $over */
function wp15Message(array $over = []): string
{
    $id = (string) Str::uuid7();
    $row = [...[
        'id' => $id, 'channel' => 'sms', 'template_key' => 'booking.confirmed', 'status' => 'queued', 'user_id' => (string) Str::uuid7(),
        'body_enc' => 'sealed',
    ], ...$over];
    DB::table('message_logs')->insert($row);

    return $row['id'];
}

/** A key as NoticeKeys makes it: the template and a hash. */
function wp15Key(string $rest): string
{
    return 'booking.confirmed:'.hash('sha256', $rest);
}

/** The hash and the masked form of a number. @return array<string, mixed> */
function wp15Address(string $letter = 'a'): array
{
    return ['to_hash' => DB::raw("decode(repeat('{$letter}{$letter}', 32), 'hex')"), 'to_masked' => '01XXXXXX099'];
}

/** @param array<string, mixed> $values */
function wp15Set(string $id, array $values): int
{
    return DB::table('message_logs')->where('id', $id)->update($values);
}

/** What a state needs besides its word. @return array<string, mixed> */
function wp15Needs(string $status): array
{
    return ['status' => $status] + match ($status) {
        'waiting' => ['due_at' => DB::raw('now()')],
        'sending' => ['claimed_at' => DB::raw('now()'), 'provider' => 'practice', ...wp15Address()],
        'sent' => ['sent_at' => DB::raw('now()')],
        'delivered' => ['delivered_at' => DB::raw('now()'), 'sent_at' => DB::raw('now()')],
        'failed' => ['reason' => 'refused'],
        'skipped' => ['reason' => 'day_limit'],
        default => [],
    };
}

/** A row that came to this state the way it may. @param array<string, mixed> $over */
function wp15At(string $status, array $over = []): string
{
    $id = wp15Message($over);
    $way = match ($status) {
        'queued' => [], 'waiting' => ['waiting'], 'sending' => ['sending'], 'skipped' => ['skipped'],
        'delivered' => ['sending', 'sent', 'delivered'],
        default => ['sending', $status],
    };
    foreach ($way as $step) {
        wp15Set($id, wp15Needs($step));
    }

    return $id;
}

function wp15Refusal(Closure $write): ?string
{
    DB::beginTransaction();
    try {
        $write();

        return null;
    } catch (QueryException $e) {
        return $e->getMessage();
    } finally {
        DB::rollBack();
    }
}

function wp15Migration(int $number): object
{
    return require database_path('migrations/'.WP15_MIGRATIONS[$number].'.php');
}

/** Everything the three migrations may touch, as text. @return array<string, list<string>> */
function wp15World(): array
{
    $names = fn (string $sql): array => array_column(DB::select($sql), 'name');
    $tables = "(%s ~ '^(message_logs|scheduled_notifications|notice_keys|sms_day_pots)')";

    return [
        'columns' => $names("SELECT table_name || '.' || column_name || ' ' || is_nullable || ' ' || coalesce(column_default, '') AS name FROM information_schema.columns
            WHERE table_schema = 'public' AND ".sprintf($tables, 'table_name').' ORDER BY 1'),
        'constraints' => $names("SELECT conrelid::regclass || '.' || conname || ' ' || pg_get_constraintdef(oid) AS name FROM pg_constraint
            WHERE ".sprintf($tables, 'conrelid::regclass::text').' ORDER BY 1'),
        'indexes' => $names("SELECT indexdef AS name FROM pg_indexes WHERE schemaname = 'public' AND ".sprintf($tables, 'tablename').' ORDER BY 1'),
        'triggers' => $names('SELECT pg_get_triggerdef(oid) AS name FROM pg_trigger WHERE '.sprintf($tables, 'tgrelid::regclass::text').' AND NOT tgisinternal ORDER BY 1'),
        'functions' => $names("SELECT md5(prosrc) || ' ' || proname AS name FROM pg_proc WHERE proname LIKE 'message_logs%' ORDER BY proname"),
    ];
}

describe('015000: one way out', function (): void {
    it('refuses what breaks one rule, by the name of that rule', function (Closure $values, string $constraint): void {
        schemaRefuses(fn () => wp15Message($values()), $constraint);
    })->with([
        'a state nobody knows' => [fn (): array => ['status' => 'lost', 'provider' => 'practice', ...wp15Address()], 'message_logs_status_check'],
        'a pot nobody knows' => [fn (): array => ['pot' => 'offers'], 'message_logs_pot_check'],
        'a circle nobody knows' => [fn (): array => ['circle' => 'friends'], 'message_logs_circle_check'],
        'the side of nobody' => [fn (): array => ['circle' => 'side'], 'message_logs_circle_person_check'],
        'the payments of nobody' => [fn (): array => ['circle' => 'side_payments'], 'message_logs_circle_person_check'],
        'a dangerous value of nobody' => [fn (): array => ['circle' => 'critical'], 'message_logs_circle_person_check'],
        'a number that is not there' => [fn (): array => ['circle' => 'number'], 'message_logs_circle_number_check'],
        'a sealed number for a login' => [fn (): array => ['to_enc' => 'sealed'], 'message_logs_to_enc_check'],
        'about something without its id' => [fn (): array => ['about_type' => 'booking'], 'message_logs_about_pair_check'],
        'about nothing with an id' => [fn (): array => ['about_id' => (string) Str::uuid7()], 'message_logs_about_pair_check'],
        'a hash without the masked number' => [fn (): array => ['to_hash' => wp15Address()['to_hash']], 'message_logs_address_pair_check'],
        'taken without a number' => [fn (): array => ['status' => 'sending', 'claimed_at' => DB::raw('now()'), 'provider' => 'practice'], 'message_logs_address_check'],
        'to nobody' => [fn (): array => ['user_id' => null], 'message_logs_receiver_check'],
        'to nobody, about somebody' => [fn (): array => ['user_id' => null, 'person_id' => (string) Str::uuid7()], 'message_logs_receiver_check'],
        'ended, to nobody and about nobody' => [fn (): array => ['user_id' => null, ...wp15Needs('skipped')], 'message_logs_receiver_check'],
        'waiting for no time' => [fn (): array => ['status' => 'waiting'], 'message_logs_waiting_check'],
        'taken at no time' => [fn (): array => ['status' => 'sending', 'provider' => 'practice', ...wp15Address()], 'message_logs_claimed_check'],
        'taken by no service' => [fn (): array => ['status' => 'sending', 'claimed_at' => DB::raw('now()'), ...wp15Address()], 'message_logs_provider_known_check'],
        'arrived without being so' => [fn (): array => ['delivered_at' => DB::raw('now()')], 'message_logs_delivered_check'],
        'skipped without a reason' => [fn (): array => ['status' => 'skipped'], 'message_logs_reason_check'],
        'a sentence as a reason' => [fn (): array => ['status' => 'skipped', 'reason' => 'The number 01711 is wrong'], 'message_logs_reason_word_check'],
        'no part' => [fn (): array => ['parts' => 0], 'message_logs_parts_check'],
        'eleven parts' => [fn (): array => ['parts' => 11], 'message_logs_parts_check'],
        'tries below zero' => [fn (): array => ['attempts' => -1], 'message_logs_attempts_check'],
        'tries without an end' => [fn (): array => ['attempts' => 21], 'message_logs_attempts_check'],
        'a third try after unknown' => [fn (): array => ['again_after_unknown' => 2], 'message_logs_again_check'],
        'a notice without its time' => [fn (): array => ['notification_id' => (string) Str::uuid7()], 'message_logs_notification_pair_check'],
        'over before it began' => [fn (): array => ['valid_until' => DB::raw("now() - interval '1 second'")], 'message_logs_valid_check'],
        'a service with a capital letter' => [fn (): array => ['provider' => 'Twilio'], 'message_logs_provider_check'],
        'a service with an address' => [fn (): array => ['provider' => 'sms.example.com'], 'message_logs_provider_check'],
        'a service of one letter' => [fn (): array => ['provider' => 'x'], 'message_logs_provider_check'],
        'an SMS by smtp' => [fn (): array => ['provider' => 'smtp'], 'message_logs_provider_fits_channel_check'],
        'an SMS by the mail catcher' => [fn (): array => ['provider' => 'mail_catcher'], 'message_logs_provider_fits_channel_check'],
        'an SMS by a mail company' => [fn (): array => ['provider' => 'mail_company'], 'message_logs_provider_fits_channel_check'],
        'a mail by an SMS company' => [fn (): array => ['channel' => 'email', 'provider' => 'any_company'], 'message_logs_provider_fits_channel_check'],
        'a mail by the practice service' => [fn (): array => ['channel' => 'email', 'provider' => 'practice'], 'message_logs_provider_fits_channel_check'],
    ]);

    it('takes the good row next to each of them', function (Closure $values): void {
        schemaAccepts(fn () => wp15Message($values()));
    })->with([
        'a queued row without number and service' => [fn (): array => []],
        'without a text' => [fn (): array => ['body_enc' => null]],
        'the side of a person' => [fn (): array => ['circle' => 'side', 'person_id' => (string) Str::uuid7()]],
        'a number that is no login' => [fn (): array => ['circle' => 'number', 'user_id' => null, 'to_enc' => 'sealed', ...wp15Address()]],
        'the login that paid' => [fn (): array => ['circle' => 'payer']],
        'about a booking' => [fn (): array => ['about_type' => 'booking', 'about_id' => (string) Str::uuid7()]],
        'waiting for a time' => [fn (): array => wp15Needs('waiting')],
        'a code is taken as it is written' => [fn (): array => ['pot' => 'code_new', 'circle' => 'number', 'body_enc' => null, 'user_id' => null, ...wp15Needs('sending')]],
        'skipped with a reason' => [fn (): array => wp15Needs('skipped')],
        'ended, its reader erased, about a held person' => [fn (): array => ['user_id' => null, 'person_id' => (string) Str::uuid7(), ...wp15Needs('skipped')]],
        'ten parts' => [fn (): array => ['parts' => 10, 'attempts' => 20]],
        'an SMS company nobody has heard of' => [fn (): array => ['provider' => 'company_2']],
        'a mail by smtp' => [fn (): array => ['channel' => 'email', 'provider' => 'smtp']],
        'a mail by a mail company' => [fn (): array => ['channel' => 'email', 'provider' => 'mail_company']],
        'the practice mail' => [fn (): array => ['channel' => 'email', 'provider' => 'log_only']],
        'of a notice' => [fn (): array => ['notification_id' => (string) Str::uuid7(), 'notification_at' => DB::raw('now()')]],
    ]);

    it('takes every pot', function (string $pot): void {
        schemaAccepts(fn () => wp15Message(['pot' => $pot]));
    })->with(WP15_POTS);

    it('never begins at an end', function (string $status): void {
        schemaRefuses(fn () => wp15Message([...wp15Needs('sending'), ...wp15Needs($status)]), "may not start as {$status}");
    })->with(['sent', 'delivered', 'failed', 'unknown']);

    it('moves only the way a message goes: every pair of states', function (string $from): void {
        $may = [
            'queued' => ['waiting', 'sending', 'skipped'],
            'waiting' => ['sending', 'skipped'],
            'sending' => ['waiting', 'logged', 'sent', 'failed', 'unknown'],
            'unknown' => ['sent', 'delivered', 'failed'],
            'sent' => ['delivered', 'failed'],
            'logged' => [], 'delivered' => [], 'failed' => [], 'skipped' => [],
        ];
        $id = wp15At($from, wp15Address());
        foreach (array_diff(WP15_STATES, [$from]) as $to) {
            $refusal = wp15Refusal(fn () => wp15Set($id, wp15Needs($to)));
            if (in_array($to, $may[$from], true)) {
                expect($refusal)->toBeNull("{$from} to {$to}");
            } else {
                expect($refusal)->toContain("may not move from {$from} to {$to}");
            }
        }
    })->with(array_values(array_diff(WP15_STATES, ['unknown'])));

    it('ends an unknown one when the answer comes, and asks a service again for nobody but the three pots, once', function (): void {
        foreach (['sent', 'delivered', 'failed'] as $to) {
            expect(wp15Refusal(fn () => wp15Set(wp15At('unknown'), wp15Needs($to))))->toBeNull($to);
        }
        foreach (['waiting', 'sending', 'logged', 'skipped'] as $to) {
            expect(wp15Refusal(fn () => wp15Set(wp15At('unknown', wp15Address()), wp15Needs($to))))->toContain("may not move from unknown to {$to}");
        }
        foreach (WP15_POTS as $pot) {
            $refusal = wp15Refusal(fn () => wp15Set(wp15At('unknown', ['pot' => $pot]), ['status' => 'queued', 'again_after_unknown' => 1]));
            in_array($pot, ['critical', 'urgent', 'night_alarm'], true)
                ? expect($refusal)->toBeNull($pot)
                : expect($refusal)->toContain('nobody knows whether it went out');
        }

        // Uncounted, and a second time.
        $urgent = wp15At('unknown', ['pot' => 'urgent']);
        schemaRefuses(fn () => wp15Set($urgent, ['status' => 'queued']), 'nobody knows whether it went out');
        wp15Set($urgent, ['status' => 'queued', 'again_after_unknown' => 1]);
        wp15Set($urgent, wp15Needs('sending'));
        wp15Set($urgent, ['status' => 'unknown']);
        schemaRefuses(fn () => wp15Set($urgent, ['status' => 'queued', 'again_after_unknown' => 1]), 'nobody knows whether it went out');
        schemaRefuses(fn () => wp15Set($urgent, ['status' => 'queued', 'again_after_unknown' => 2]), 'message_logs_again_check');
    });

    it('counts the second try only when it is taken, and never takes it back', function (): void {
        schemaRefuses(fn () => wp15Set(wp15At('sending', ['pot' => 'urgent']), ['again_after_unknown' => 1]), 'counted only when it is taken');
        $again = wp15At('unknown', ['pot' => 'urgent']);
        wp15Set($again, ['status' => 'queued', 'again_after_unknown' => 1]);
        schemaRefuses(fn () => wp15Set($again, ['again_after_unknown' => 0]), 'counted only when it is taken');
    });

    it('never changes what a message is', function (string $column, mixed $value): void {
        $id = wp15Message(['circle' => 'side', 'person_id' => (string) Str::uuid7(), 'once_key' => wp15Key('1:sms'),
            'about_type' => 'booking', 'about_id' => (string) Str::uuid7(), 'notification_id' => (string) Str::uuid7(), 'notification_at' => DB::raw('now()')]);

        schemaRefuses(fn () => wp15Set($id, [$column => $value]), 'never change');
    })->with([
        'channel' => ['channel', 'email'],
        'text key' => ['template_key', 'booking.moved'],
        'pot' => ['pot', 'urgent'],
        'circle' => ['circle', 'critical'],
        'must arrive' => ['must_arrive', true],
        'login' => ['user_id', '01900000-0000-7000-8000-000000000001'],
        'person' => ['person_id', '01900000-0000-7000-8000-000000000001'],
        'key' => ['once_key', 'booking.confirmed:'.str_repeat('ab', 32)],
        'thing' => ['about_id', '01900000-0000-7000-8000-000000000001'],
        'kind of thing' => ['about_type', 'consult'],
        'notice' => ['notification_id', '01900000-0000-7000-8000-000000000001'],
    ]);

    it('lets an erasure empty the login, the person, the thing and the text', function (): void {
        $id = wp15At('sent', ['circle' => 'login', 'person_id' => (string) Str::uuid7(), 'about_type' => 'booking', 'about_id' => (string) Str::uuid7(), 'once_key' => wp15Key('1:sms')]);

        expect(wp15Set($id, ['user_id' => null, 'person_id' => null, 'about_type' => null, 'about_id' => null, 'once_key' => null, 'body_enc' => null]))->toBe(1);
        schemaRefuses(fn () => wp15Set($id, ['user_id' => (string) Str::uuid7()]), 'never change');
        schemaRefuses(fn () => wp15Set($id, ['body_enc' => 'another text']), 'fixed once it was taken');
    });

    it('lets an erasure take the person out of a row that a worker has, which can then never wait again', function (string $circle): void {
        $id = wp15At('sending', ['circle' => $circle, 'person_id' => (string) Str::uuid7()]);

        expect(wp15Set($id, ['person_id' => null, 'body_enc' => null]))->toBe(1);
        schemaRefuses(fn () => wp15Set($id, ['status' => 'waiting', 'due_at' => DB::raw('now()')]), 'message_logs_circle_person_check');
        expect(wp15Set($id, ['status' => 'failed', 'reason' => 'erased']))->toBe(1);
    })->with(['side', 'side_payments', 'critical']);

    it('fixes number, text and service once the row was taken, also while it waits for another try', function (): void {
        $id = wp15Message();
        // Before: the number is read when it leaves.
        wp15Set($id, ['body_enc' => 'another text', ...wp15Address('b')]);
        wp15Set($id, wp15Needs('sending'));

        schemaRefuses(fn () => wp15Set($id, wp15Address('c')), 'fixed once it was taken');
        schemaRefuses(fn () => wp15Set($id, ['to_masked' => '01XXXXXX111']), 'fixed once it was taken');
        schemaRefuses(fn () => wp15Set($id, ['body_enc' => 'another text again']), 'fixed once it was taken');
        schemaRefuses(fn () => wp15Set($id, ['provider' => 'company_2']), 'the service that took it');
        schemaRefuses(fn () => wp15Set($id, ['status' => 'sent', 'sent_at' => DB::raw('now()'), 'provider' => 'company_2']), 'the service that took it');

        wp15Set($id, wp15Needs('waiting'));
        schemaRefuses(fn () => wp15Set($id, wp15Address('c')), 'fixed once it was taken');
        // The next try may go to a new company.
        expect(wp15Set($id, [...array_diff_key(wp15Needs('sending'), wp15Address()), 'provider' => 'company_2']))->toBe(1);
    });

    it('keeps a sealed number only while somebody may still need it', function (): void {
        $id = wp15Message(['circle' => 'number', 'to_enc' => 'sealed', ...wp15Address()]);
        wp15Set($id, wp15Needs('sending'));

        schemaRefuses(fn () => wp15Set($id, wp15Needs('sent')), 'message_logs_to_enc_check');
        schemaAccepts(fn () => wp15Set($id, ['to_enc' => null, ...wp15Needs('sent')]));
    });

    it('says when it was handed over', function (): void {
        $id = wp15At('sending');

        schemaRefuses(fn () => wp15Set($id, ['status' => 'sent']), 'message_logs_sent_check');
    });

    it('answers its five questions from an index', function (string $sql, string $index): void {
        expect(IndexPlan::of($sql))->toContain($index);
    })->with([
        'Q1 what must go out now, what hangs' => ["SELECT id FROM message_logs WHERE status IN ('queued','waiting','sending') AND due_at <= now() ORDER BY due_at, created_at LIMIT 500", '_due_at_created_at_idx'],
        'Q2 which message does the service mean' => ["SELECT id FROM message_logs WHERE provider = 'practice' AND provider_ref = 'P-1'", '_provider_provider_ref_idx'],
        'Q4 the messages of a notice' => ["SELECT id FROM message_logs WHERE notification_id = '01900000-0000-7000-8000-000000000001'", '_notification_id_idx'],
        'Q4 the messages of a login' => ["SELECT id FROM message_logs WHERE user_id = '01900000-0000-7000-8000-000000000001' ORDER BY created_at DESC LIMIT 20", '_user_id_created_at_idx'],
        'Q18 what must arrive and has no task' => ["SELECT id FROM message_logs WHERE must_arrive AND followed_up_at IS NULL AND status IN ('skipped','failed','unknown') ORDER BY created_at LIMIT 100", '_created_at_idx'],
    ]);
});

describe('015005: once, and so many a day', function (): void {
    it('refuses a key that says in clear whom or what it is about', function (string $key): void {
        schemaRefuses(fn () => DB::table('notice_keys')->insert(['key' => $key, 'keep_until' => DB::raw("now() + interval '40 days'")]), 'notice_keys_key_check');
        schemaRefuses(fn () => wp15Message(['once_key' => $key]), 'message_logs_once_key_check');
    })->with(['an id' => ['booking.confirmed:0193b3a0-7c4e-7a1b-9c3d-00000000c0d1:sms'], 'a number' => ['alarm.round:+8801711000099'], 'no hash' => ['booking.confirmed'], 'only a hash' => [str_repeat('ab', 32)]]);

    it('takes a key once', function (): void {
        DB::table('notice_keys')->insert(['key' => wp15Key('1:in_app'), 'keep_until' => DB::raw("now() + interval '40 days'")]);

        schemaRefuses(fn () => DB::table('notice_keys')->insert(['key' => wp15Key('1:in_app'), 'keep_until' => DB::raw("now() + interval '40 days'")]), 'notice_keys_pkey');
        schemaRefuses(fn () => DB::table('notice_keys')->insert(['key' => wp15Key('2'), 'keep_until' => DB::raw('now()')]), 'notice_keys_keep_check');
        expect(IndexPlan::of('SELECT key FROM notice_keys WHERE keep_until < now() ORDER BY keep_until LIMIT 1000'))->toContain('notice_keys_keep_until_index');
    });

    it('counts a day per pot, never below zero, never more messages than parts', function (): void {
        DB::table('sms_day_pots')->insert(['day' => '2026-12-24', 'pot' => 'normal', 'parts' => 3, 'messages' => 2]);

        schemaRefuses(fn () => DB::table('sms_day_pots')->insert(['day' => '2026-12-24', 'pot' => 'normal']), 'sms_day_pots_pkey');
        schemaRefuses(fn () => DB::table('sms_day_pots')->insert(['day' => '2026-12-24', 'pot' => 'offers']), 'sms_day_pots_pot_check');
        foreach ([['parts' => -1, 'messages' => -1], ['refused' => -1], ['parts' => 1, 'messages' => 2]] as $bad) {
            schemaRefuses(fn () => DB::table('sms_day_pots')->insert(['day' => '2026-12-25', 'pot' => 'normal', ...$bad]), 'sms_day_pots_counts_check');
        }
        foreach (WP15_POTS as $pot) {
            schemaAccepts(fn () => DB::table('sms_day_pots')->insert(['day' => '2026-12-26', 'pot' => $pot]));
        }
    });
});

describe('015010: planned notices', function (): void {
    it('gives two parents the same reminder, and one parent only one (F6)', function (): void {
        $mother = ScheduledNotification::factory()->create();
        $same = ['ref_type' => $mother->ref_type, 'ref_id' => $mother->ref_id, 'template_key' => $mother->template_key, 'fire_at' => $mother->fire_at];

        schemaAccepts(fn () => ScheduledNotification::factory()->create($same));
        schemaRefuses(fn () => ScheduledNotification::factory()->create(['user_id' => $mother->user_id] + $same), 'scheduled_notifications_ref_fire_user_unique');
    });

    it('knows whom it is about, and goes with that person', function (): void {
        $person = Person::factory()->create();
        $row = ScheduledNotification::factory()->create();
        DB::table('scheduled_notifications')->where('id', $row->id)->update(['person_id' => $person->id]);

        schemaRefuses(fn () => DB::table('scheduled_notifications')->where('id', $row->id)->update(['person_id' => (string) Str::uuid7()]), 'scheduled_notifications_person_id_foreign');
        expect(DB::selectOne("SELECT confdeltype AS rule FROM pg_constraint WHERE conname = 'scheduled_notifications_person_id_foreign'")?->rule)->toBe('c')
            ->and(IndexPlan::of("SELECT id FROM scheduled_notifications WHERE person_id = '{$person->id}'"))->toContain('scheduled_notifications_person_id_index');
    });
});

describe('there and back', function (): void {
    it('goes down, up and down again and leaves the same schema each time', function (): void {
        // 015020 lays an index of its own on the messages and takes it away again (Wp15bSchemaTest).
        DB::statement('DROP INDEX message_logs_must_arrive_about_index');
        // 017020 adds two circles to the list and takes them away again (PrescriptionPatientSideSchemaTest).
        DB::unprepared(<<<'SQL'
            ALTER TABLE message_logs
                DROP CONSTRAINT message_logs_circle_check,
                DROP CONSTRAINT message_logs_circle_person_check,
                ADD CONSTRAINT message_logs_circle_check CHECK (circle IN ('login','side','side_payments','payer','critical','number')),
                ADD CONSTRAINT message_logs_circle_person_check CHECK (
                    circle NOT IN ('side','side_payments','critical') OR person_id IS NOT NULL OR status NOT IN ('queued','waiting'));
            SQL);
        $with = wp15World();
        foreach ([2, 1, 0] as $number) {
            wp15Migration($number)->down();
        }
        $before = wp15World();
        foreach ([0, 1, 2] as $number) {
            wp15Migration($number)->up();
        }
        expect(wp15World())->toBe($with);
        foreach ([2, 1, 0] as $number) {
            wp15Migration($number)->down();
        }

        expect(wp15World())->toBe($before)
            ->and(implode("\n", $before['columns']))->toContain('message_logs.body_enc NO')->not->toContain('once_key')->not->toContain('notice_keys')
            ->and(implode("\n", $before['constraints']))->toContain('scheduled_notifications_ref_fire_unique')
            ->and($before['functions'])->toBe([]);
    });

    it('takes the rows of the old table over and brings them back', function (): void {
        foreach ([2, 1, 0] as $number) {
            wp15Migration($number)->down();
        }
        $old = fn (string $status, array $over = []): array => [...['id' => (string) Str::uuid7(), 'channel' => 'sms', 'template_key' => 'otp.code', 'body_enc' => 'sealed',
            'provider' => 'log_only', 'status' => $status, 'provider_ref' => null, ...wp15Address()], ...$over];
        $rows = [$old('logged'), $old('sent', ['provider' => 'sms_gateway', 'provider_ref' => 'GW-1']), $old('failed', ['channel' => 'email', 'provider' => 'smtp'])];
        foreach ($rows as $row) {
            DB::table('message_logs')->insert($row);
        }
        $user = User::factory()->create();
        DB::table('scheduled_notifications')->insert(['id' => (string) Str::uuid7(), 'user_id' => $user->id, 'template_key' => 'reminder.medicine', 'ref_type' => 'medication_reminder',
            'ref_id' => (string) Str::uuid7(), 'fire_at' => DB::raw('now()'), 'status' => 'pending', 'snooze_count' => 0]);
        $read = fn (): array => DB::table('message_logs')->orderBy('id')->get(['id', 'channel', 'template_key', 'body_enc', 'provider', 'status', 'provider_ref', 'to_masked', 'created_at'])->all();
        $before = $read();

        foreach ([0, 1, 2] as $number) {
            wp15Migration($number)->up();
        }
        expect($read())->toEqual($before)
            ->and(DB::table('message_logs')->where('status', 'sent')->whereColumn('sent_at', 'created_at')->count())->toBe(1)
            ->and(DB::table('message_logs')->where('pot', 'normal')->count())->toBe(3)
            // An old end had no place for its reason: the word says so, and the row can still be written.
            ->and(DB::table('message_logs')->where('status', 'failed')->value('reason'))->toBe('not_recorded')
            ->and(DB::table('message_logs')->where('status', 'failed')->update(['body_enc' => 'sealed']))->toBe(1);

        foreach ([2, 1, 0] as $number) {
            wp15Migration($number)->down();
        }
        expect($read())->toEqual($before)->and(DB::table('scheduled_notifications')->count())->toBe(1);
    });

    it('refuses the way back of 015000 while a row says what the old table could not hold, and names the number', function (Closure $row): void {
        $row();
        wp15Migration(2)->down();
        wp15Migration(1)->down();

        expect(wp15Refusal(fn () => wp15Migration(0)->down()))->toContain('1 message(s)')->toContain('messages:run --finish');
        expect(DB::table('message_logs')->count())->toBe(1);
    })->with([
        'a new state' => [fn (): string => wp15At('skipped', wp15Address())],
        'a new service' => [fn (): string => wp15At('sent')],
        'no number' => [fn (): string => wp15Message()],
        'no text' => [function (): string {
            $id = wp15Message([...wp15Needs('sending'), 'provider' => 'log_only']);
            wp15Set($id, ['status' => 'logged', 'body_enc' => null]);

            return $id;
        }],
    ]);

    it('refuses the way back of 015010 while two logins have one reminder, and drops the two small tables in every case', function (): void {
        $mother = ScheduledNotification::factory()->create();
        ScheduledNotification::factory()->create(['ref_type' => $mother->ref_type, 'ref_id' => $mother->ref_id, 'template_key' => $mother->template_key, 'fire_at' => $mother->fire_at]);
        DB::table('notice_keys')->insert(['key' => wp15Key('1:in_app'), 'keep_until' => DB::raw("now() + interval '40 days'")]);
        DB::table('sms_day_pots')->insert(['day' => '2026-12-24', 'pot' => 'normal']);

        expect(wp15Refusal(fn () => wp15Migration(2)->down()))->toContain('1 reminder(s) of more than one login');
        wp15Migration(1)->down();
        expect(DB::selectOne("SELECT to_regclass('notice_keys') AS keys, to_regclass('sms_day_pots') AS pots"))->toEqual((object) ['keys' => null, 'pots' => null]);
    });
});
