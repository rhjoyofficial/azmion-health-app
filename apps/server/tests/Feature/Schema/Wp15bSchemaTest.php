<?php

declare(strict_types=1);

use App\Core\Database\Casts\Bytea;
use App\Models\User;
use App\Modules\Accounts\Models\Person;
use App\Modules\Calls\Models\Consult;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Foundation\Models\Role;
use Database\Seeders\Foundation\PermissionCatalogueSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\DatabaseHardening;
use Tests\Support\IndexPlan;

/*
 * What people tell us (plan-WP-15 "Database first"), migrations 2026_12_24_015020 and 015025: chats, tasks, the contact page and
 * complaints. By raw SQL: no class of ours stands in between. The end of a transaction is played by SET CONSTRAINTS (nothing commits here).
 */

const WP15B_MIGRATIONS = ['2026_12_24_015020_create_what_people_tell_us', '2026_12_24_015025_guard_complaints'];

const WP15B_STATES = ['open', 'acknowledged', 'investigating', 'escalated', 'resolved', 'closed'];

/** @param  array<string, mixed>  $over */
function wp15bRow(string $table, array $row, array $over = []): string
{
    $row = ['id' => (string) Str::uuid7(), ...$row, ...$over];
    DB::table($table)->insert($row);

    return $row['id'];
}

/** @param  array<string, mixed>  $over */
function wp15bThread(array $over = []): string
{
    return wp15bRow('support_threads', ['user_id' => $over['user_id'] ?? User::factory()->create()->id, 'kind' => 'chat', 'status' => 'open'], $over);
}

/** @param  array<string, mixed>  $over */
function wp15bTask(array $over = []): string
{
    return wp15bRow('support_tasks', ['kind' => 'care_call', 'status' => 'open', 'due_at' => DB::raw('now()'), 'user_id' => $over['user_id'] ?? User::factory()->create()->id], $over);
}

/** A number of the contact page. @return array<string, mixed> */
function wp15bPhone(string $letter = 'a'): array
{
    return ['phone_enc' => 'sealed', 'phone_hash' => Bytea::literal(str_repeat($letter, 32))];
}

/** @param  array<string, mixed>  $over */
function wp15bContact(array $over = []): string
{
    static $n = 0;

    return wp15bRow('contact_messages', ['number' => 'MSG-2026-'.sprintf('%06d', ++$n), 'topic' => 'question', 'name_enc' => 'sealed', 'body_enc' => 'sealed words',
        'locale' => 'bn', 'due_at' => DB::raw('now()'), ...wp15bPhone()], $over);
}

/** A login of our people with this role. */
function wp15bStaff(string $role, ?string $phone = null): string
{
    if (Role::query()->where('code', $role)->doesntExist()) {
        test()->seed(PermissionCatalogueSeeder::class);
    }
    $factory = User::factory()->kind(in_array($role, ['DOC', 'DUT', 'SUP'], true) ? 'doctor' : 'staff');
    $user = ($phone === null ? $factory : $factory->withPhone($phone))->create();
    DB::table('user_roles')->insert(['user_id' => $user->id, 'role_id' => Role::query()->where('code', $role)->value('id')]);

    return $user->id;
}

/** A complaint and its first line, as filing writes them. @param array<string, mixed> $over */
function wp15bCase(array $over = []): string
{
    static $n = 0;
    $by = $over['raised_by'] ?? User::factory()->create()->id;
    $id = wp15bRow('complaints', ['number' => 'CMP-2026-'.sprintf('%06d', ++$n), 'raised_by' => $by, 'category' => 'technical', 'description_enc' => 'sealed words',
        'status' => 'open', 'due_at' => DB::raw("now() + interval '7 days'")], $over);
    wp15bLine($id, $by, 'open', true);

    return $id;
}

/** @param  list<string>  $changed */
function wp15bLine(string $case, string $by, string $to, bool $forPerson = false, array $changed = [], ?string $note = null): void
{
    DB::table('complaint_events')->insert(['complaint_id' => $case, 'to_status' => $to, 'by_user_id' => $by, 'visible_to_patient' => $forPerson,
        'at' => DB::raw('now()'), 'changed' => '{'.implode(',', $changed).'}', 'note_enc' => $note]);
}

/** A question to a doctor. @param array<string, mixed> $over */
function wp15bAsk(string $case, string $doctor, string $by, array $over = []): string
{
    return wp15bRow('complaint_statements', ['complaint_id' => $case, 'doctor_id' => $doctor, 'question_enc' => 'sealed',
        'asked_by' => $by, 'asked_at' => DB::raw('now()'), 'answer_by' => DB::raw("now() + interval '3 days'")], $over);
}

/** @param  array<string, mixed>  $values */
function wp15bSet(string $table, string $id, array $values): int
{
    return DB::table($table)->where('id', $id)->update($values);
}

/** What the end of the transaction asks, now. */
function wp15bCommit(): void
{
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
    DB::statement('SET CONSTRAINTS ALL DEFERRED');
}

/** Runs $write with a door open; what is refused is rolled back, and the flag with it. */
function wp15bDoor(Closure $write, string $flag = 'dorodi.support_retention'): mixed
{
    return DB::transaction(function () use ($write, $flag): mixed {
        DB::select('SELECT set_config(?, ?, true)', [$flag, 'on']);
        $answer = $write();
        DB::select('SELECT set_config(?, ?, true)', [$flag, '']);

        return $answer;
    });
}

/** Moves a case to a state the way it may go. */
function wp15bAt(string $status, array $over = []): string
{
    $id = wp15bCase($over);
    $handler = User::factory()->kind('staff')->create()->id;
    foreach (match ($status) {
        'open' => [], 'closed' => ['resolved', 'closed'], default => [$status]
    } as $step) {
        wp15bSet('complaints', $id, wp15bNeeds($step));
        wp15bLine($id, $handler, $step, changed: $step === 'resolved' ? ['answer'] : [], note: $step === 'resolved' ? 'sealed answer' : null);
    }
    wp15bCommit();

    return $id;
}

/** @return array<string, mixed> what a state needs besides its word */
function wp15bNeeds(string $status): array
{
    return ['status' => $status] + match ($status) {
        'resolved' => ['resolution_enc' => 'sealed answer', 'resolved_at' => DB::raw('now()')],
        'closed' => ['closed_at' => DB::raw('now()')],
        default => [],
    };
}

/** A visit. @return array{consult: string, booking: string, person: string, doctor: string, doctorLogin: string} */
function wp15bVisit(): array
{
    $consult = Consult::factory()->create();

    return ['consult' => $consult->id, 'booking' => $consult->booking_id, 'person' => $consult->person_id, 'doctor' => $consult->doctor_id,
        'doctorLogin' => (string) Doctor::query()->whereKey($consult->doctor_id)->value('user_id')];
}

/** Everything the two migrations may touch, as text. @return array<string, list<string>> */
function wp15bWorld(): array
{
    $names = fn (string $sql): array => array_column(DB::select($sql), 'name');
    $tables = "(%s ~ '^(support_|complaint|contact_messages|otp_codes)')";

    return [
        'columns' => $names("SELECT table_name || '.' || column_name || ' ' || is_nullable || ' ' || coalesce(column_default, '') AS name FROM information_schema.columns WHERE table_schema = 'public' AND ".sprintf($tables, 'table_name').' ORDER BY 1'),
        'constraints' => $names("SELECT conrelid::regclass || '.' || conname || ' ' || pg_get_constraintdef(oid) AS name FROM pg_constraint WHERE ".sprintf($tables, 'conrelid::regclass::text').' ORDER BY 1'),
        'indexes' => $names("SELECT indexdef AS name FROM pg_indexes WHERE schemaname = 'public' AND ".sprintf($tables, 'tablename').' ORDER BY 1'),
        'triggers' => $names('SELECT pg_get_triggerdef(oid) AS name FROM pg_trigger WHERE '.sprintf($tables, 'tgrelid::regclass::text').' AND NOT tgisinternal ORDER BY 1'),
        'functions' => $names("SELECT md5(prosrc) || ' ' || proname AS name FROM pg_proc WHERE proname ~ '^(support_|complaint|contact_messages)' ORDER BY proname"),
        'sequences' => $names("SELECT sequencename AS name FROM pg_sequences WHERE sequencename ~ '(contact|complaint)' ORDER BY 1"),
    ];
}

describe('015020: chats', function (): void {
    it('keeps one open conversation of each kind for a login, and lets a new one follow a closed one (N10)', function (): void {
        $user = User::factory()->create()->id;
        $first = wp15bThread(['user_id' => $user]);

        schemaRefuses(fn () => wp15bThread(['user_id' => $user, 'status' => 'waiting_user']), 'support_threads_one_open_unique');
        schemaAccepts(fn () => wp15bThread(['user_id' => $user, 'kind' => 'call_back']));
        wp15bSet('support_threads', $first, ['status' => 'closed', 'closed_at' => DB::raw('now()')]);
        schemaAccepts(fn () => wp15bThread(['user_id' => $user]));
    });

    it('never lets the old "seen" stand beside a new danger word', function (string $table, Closure $make): void {
        $id = $make();
        schemaRefuses(fn () => wp15bSet($table, $id, ['urgent_seen_at' => DB::raw('now()')]), $table.'_urgent_seen_check');
        wp15bSet($table, $id, ['urgent_at' => DB::raw("now() - interval '1 hour'")]);
        wp15bSet($table, $id, ['urgent_seen_at' => DB::raw("now() - interval '30 minutes'")]);

        schemaRefuses(fn () => wp15bSet($table, $id, ['urgent_at' => DB::raw('now()')]), $table.'_urgent_seen_check');
        schemaAccepts(fn () => wp15bSet($table, $id, ['urgent_at' => DB::raw('now()'), 'urgent_seen_at' => null]));
    })->with([
        'chat' => ['support_threads', fn (): string => wp15bThread()],
        'contact page' => ['contact_messages', fn (): string => wp15bContact()],
        'complaint' => ['complaints', fn (): string => wp15bCase()],
    ]);

    it('refuses a side nobody has and an open conversation with an end', function (): void {
        schemaRefuses(fn () => wp15bThread(['last_side' => 'bot']), 'support_threads_last_side_check');
        schemaRefuses(fn () => wp15bThread(['closed_at' => DB::raw('now()')]), 'support_threads_reopened_check');
    });
});

describe('015020: the work list (F14)', function (): void {
    it('takes a task for a login without a person, and for a message of the contact page, but not for nobody', function (): void {
        schemaAccepts(fn () => wp15bTask(['kind' => 'locked_out']));
        schemaAccepts(fn () => wp15bTask(['user_id' => null, 'person_id' => Person::factory()->create()->id]));
        schemaAccepts(fn () => wp15bRow('support_tasks', ['kind' => 'danger_message', 'status' => 'open', 'due_at' => DB::raw('now()'), 'source_type' => 'contact_message', 'source_id' => wp15bContact()]));
        schemaRefuses(fn () => wp15bRow('support_tasks', ['kind' => 'care_call', 'status' => 'open', 'due_at' => DB::raw('now()')]), 'support_tasks_whom_check');
    });

    it('makes one task of the same thing told twice', function (): void {
        $source = ['kind' => 'critical_alert', 'source_type' => 'critical_alert', 'source_id' => (string) Str::uuid7()];
        wp15bTask($source);

        schemaRefuses(fn () => wp15bTask($source), 'support_tasks_source_unique');
        schemaAccepts(fn () => wp15bTask(['kind' => 'call_back'] + $source));
        schemaRefuses(fn () => wp15bTask(['source_type' => 'booking']), 'support_tasks_source_pair_check');
    });

    it('does not end without a word about what happened', function (string $status): void {
        $task = wp15bTask();
        schemaRefuses(fn () => wp15bSet('support_tasks', $task, ['status' => $status, 'done_at' => DB::raw('now()')]), 'support_tasks_done_check');
        schemaRefuses(fn () => wp15bSet('support_tasks', $task, ['status' => $status, 'outcome_note_enc' => 'sealed']), 'support_tasks_done_check');
        schemaAccepts(fn () => wp15bSet('support_tasks', $task, ['status' => $status, 'done_at' => DB::raw('now()'), 'outcome_note_enc' => 'sealed']));
    })->with(['done', 'unreachable']);

    it('takes every kind of the plan', function (string $kind): void {
        schemaAccepts(fn () => wp15bTask(['kind' => $kind]));
    })->with(['care_call', 'call_back', 'refund_follow_up', 'data_request_follow_up', 'critical_alert', 'locked_out', 'undelivered', 'danger_message']);
});

describe('015020 and 015025: the contact page', function (): void {
    it('refuses what breaks one rule, by the name of that rule', function (array $values, string $constraint): void {
        schemaRefuses(fn () => wp15bContact($values), $constraint);
    })->with([
        'topic' => [['topic' => 'offer'], 'contact_messages_topic_check'],
        'language' => [['locale' => 'hi'], 'contact_messages_locale_check'],
        'state' => [['status' => 'lost'], 'contact_messages_status_check'],
        'no way back' => [['phone_enc' => null, 'phone_hash' => null], 'contact_messages_way_back_check'],
        'a number without its hash' => [['phone_hash' => null], 'contact_messages_phone_pair_check'],
        'done without a time' => [['status' => 'done', 'outcome_note_enc' => 'sealed'], 'contact_messages_done_check'],
        'done without a word' => [['status' => 'done', 'done_at' => '2027-01-15 06:00+00'], 'contact_messages_note_check'],
    ]);

    it('takes a mail address in place of a number, and puts who is shown in a video first', function (): void {
        schemaAccepts(fn () => wp15bContact(['phone_enc' => null, 'phone_hash' => null, 'email_enc' => 'sealed']));
        $question = wp15bContact(['due_at' => '2027-01-01 06:00+00']);
        $shown = wp15bContact(['topic' => 'shown_in_video', 'due_at' => '2027-01-02 06:00+00']);

        expect(DB::table('contact_messages')->whereIn('id', [$question, $shown])->orderBy('place')->orderBy('due_at')->pluck('id')->all())->toBe([$shown, $question]);
    });

    it('never changes what was written', function (string $column, mixed $value): void {
        $id = wp15bContact();
        schemaRefuses(fn () => wp15bSet('contact_messages', $id, [$column => $value]), 'what was written never changes');
    })->with([['topic', 'other'], ['body_enc', 'other'], ['name_enc', 'other'], ['phone_enc', 'other'], ['email_enc', 'other'], ['number', 'MSG-9999-000001'], ['locale', 'en']]);

    it('gives a complaint to an admin or the medical lead alone, and ends it only as a real complaint or as spam by an admin (T14)', function (): void {
        [$admin, $lead, $office] = [wp15bStaff('ADM'), wp15bStaff('ML'), wp15bStaff('OPS')];
        $id = wp15bContact(['topic' => 'complaint']);
        $end = fn (string $status, string $by): array => ['status' => $status, 'done_at' => DB::raw('now()'), 'done_by' => $by, 'outcome_note_enc' => 'sealed'];

        schemaRefuses(fn () => wp15bSet('contact_messages', $id, ['assigned_to' => $office]), 'only an admin or the medical lead takes a complaint');
        schemaAccepts(fn () => wp15bSet('contact_messages', $id, ['assigned_to' => $lead]));
        schemaRefuses(fn () => wp15bSet('contact_messages', $id, $end('done', $admin)), 'ends only as a real complaint');
        schemaRefuses(fn () => wp15bSet('contact_messages', $id, $end('spam', $lead)), 'only an admin calls a complaint spam');
        schemaRefuses(fn () => wp15bCase(['raised_by' => $office, 'contact_message_id' => $id]), 'only an admin or the medical lead opens it');
        schemaRefuses(fn () => wp15bCase(['raised_by' => $lead, 'contact_message_id' => $id, 'description_enc' => 'other words']), 'taken over as they are');

        wp15bCase(['raised_by' => $lead, 'contact_message_id' => $id]);
        schemaRefuses(fn () => wp15bCase(['raised_by' => $admin, 'contact_message_id' => $id]), 'complaints_contact_message_id_unique');
        expect(wp15bSet('contact_messages', $id, $end('done', $lead)))->toBe(1);
        schemaRefuses(fn () => wp15bSet('contact_messages', $id, $end('spam', $admin)), 'it has ended');
        expect(wp15bSet('contact_messages', wp15bContact(['topic' => 'complaint']), $end('spam', $admin)))->toBe(1);
    });

    it('treats what the office handed over like a complaint, for good, except that an admin may say that it was none', function (): void {
        [$admin, $office] = [wp15bStaff('ADM'), wp15bStaff('OPS')];
        $id = wp15bContact(['assigned_to' => $office]);
        $done = fn (string $by): array => ['status' => 'done', 'done_at' => DB::raw('now()'), 'done_by' => $by, 'outcome_note_enc' => 'sealed'];

        schemaRefuses(fn () => wp15bSet('contact_messages', $id, ['handed_over_at' => DB::raw('now()')]), 'only an admin or the medical lead takes a complaint');
        wp15bSet('contact_messages', $id, ['handed_over_at' => DB::raw('now()'), 'assigned_to' => null]);
        schemaRefuses(fn () => wp15bSet('contact_messages', $id, ['handed_over_at' => null]), 'it was handed over, that stays');
        schemaRefuses(fn () => wp15bSet('contact_messages', $id, $done($office)), 'ends only as a real complaint');
        expect(wp15bSet('contact_messages', $id, $done($admin)))->toBe(1);
    });
});

describe('015025: a complaint (F11)', function (): void {
    it('starts as open, and what was filed never changes', function (): void {
        schemaRefuses(fn () => wp15bCase(['status' => 'investigating']), 'a new one starts as open');
        schemaRefuses(fn () => wp15bCase(['category' => 'rudeness']), 'complaints_category_check');
        schemaAccepts(fn () => wp15bCase(['category' => 'staff_conduct']));
        $id = wp15bCase();
        foreach (['number' => 'CMP-1', 'raised_by' => User::factory()->create()->id, 'person_id' => Person::factory()->create()->id, 'description_enc' => 'other', 'created_at' => '2020-01-01 00:00+00'] as $column => $value) {
            schemaRefuses(fn () => wp15bSet('complaints', $id, [$column => $value]), 'what was filed never changes');
        }
    });

    it('moves only the way a complaint goes: every pair of states', function (string $from): void {
        $may = [
            'open' => ['acknowledged', 'investigating', 'escalated', 'resolved'], 'acknowledged' => ['investigating', 'escalated', 'resolved'],
            'investigating' => ['escalated', 'resolved'], 'escalated' => ['investigating', 'resolved'], 'resolved' => ['investigating', 'closed'], 'closed' => ['investigating'],
        ];
        $id = wp15bAt($from);
        foreach (array_diff(WP15B_STATES, [$from]) as $to) {
            $values = wp15bNeeds($to) + (in_array($from, ['resolved', 'closed'], true) && $to === 'investigating' ? ['reopened_count' => 1, 'closed_at' => null] : ($from === 'closed' ? ['closed_at' => null] : []));
            $write = fn () => DB::transaction(function () use ($id, $values): void {
                wp15bSet('complaints', $id, $values);
                throw new LogicException('allowed');
            });
            in_array($to, $may[$from], true)
                ? expect($write)->toThrow(LogicException::class, 'allowed')
                : schemaRefuses(fn () => wp15bSet('complaints', $id, $values), "may not move from {$from} to {$to}");
        }
    })->with(WP15B_STATES);

    it('needs an answer to end, counts each reopening, and moves the date only then', function (): void {
        $id = wp15bAt('investigating');
        schemaRefuses(fn () => wp15bSet('complaints', $id, ['status' => 'resolved', 'resolved_at' => DB::raw('now()')]), 'complaints_answer_check');
        schemaRefuses(fn () => wp15bSet('complaints', $id, ['due_at' => '2030-01-01 00:00+00']), 'the date changes only when it is reopened');
        schemaRefuses(fn () => wp15bSet('complaints', $id, ['reopened_count' => 1]), 'the date changes only when it is reopened');

        $ended = wp15bAt('closed');
        schemaRefuses(fn () => wp15bSet('complaints', $ended, ['status' => 'investigating', 'closed_at' => null]), 'a reopening is counted');
        schemaRefuses(fn () => wp15bSet('complaints', $ended, ['status' => 'investigating', 'reopened_count' => 1]), 'complaints_reopened_check');
        schemaAccepts(fn () => wp15bSet('complaints', $ended, ['status' => 'investigating', 'reopened_count' => 1, 'closed_at' => null, 'due_at' => '2030-01-01 00:00+00']));
    });

    it('asks at the commit that every step has its line, and every field that decides something is named in one', function (): void {
        $handler = User::factory()->kind('staff')->create()->id;
        $id = wp15bAt('acknowledged');
        $try = fn (Closure $write) => fn () => DB::transaction(function () use ($write): void {
            $write();
            wp15bCommit();
        });

        schemaRefuses($try(fn () => wp15bSet('complaints', $id, ['status' => 'investigating'])), 'is not what the last line of its history says');
        schemaRefuses($try(fn () => wp15bLine($id, $handler, 'investigating')), 'is not what the last line of its history says');
        foreach (['category' => 'payment', 'clinical' => true, 'assigned_to' => $handler, 'about_user_id' => User::factory()->create()->id] as $field => $value) {
            schemaRefuses($try(fn () => wp15bSet('complaints', $id, [$field => $value])), 'changed without its line');
            schemaRefuses($try(function () use ($id, $field, $value, $handler): void {
                wp15bSet('complaints', $id, [$field => $value]);
                wp15bLine($id, $handler, 'acknowledged', changed: ['due_at']);
            }), 'changed without its line');
            schemaAccepts($try(function () use ($id, $field, $value, $handler): void {
                wp15bSet('complaints', $id, [$field => $value]);
                wp15bLine($id, $handler, 'acknowledged', changed: [$field]);
            }));
        }
    });

    it('keeps an answer in its line, and lets only the medical lead or an admin say that it is not clinical after all', function (): void {
        [$office, $lead] = [wp15bStaff('OPS'), wp15bStaff('ML')];
        $id = wp15bAt('acknowledged', ['clinical' => true]);
        $try = fn (Closure $write) => fn () => DB::transaction(function () use ($write): void {
            $write();
            wp15bCommit();
        });
        $answer = fn (?string $note) => function () use ($id, $office, $note): void {
            wp15bSet('complaints', $id, wp15bNeeds('resolved'));
            wp15bLine($id, $office, 'resolved', true, ['answer'], $note);
        };
        $notClinical = fn (string $by) => function () use ($id, $by): void {
            wp15bSet('complaints', $id, ['clinical' => false]);
            wp15bLine($id, $by, DB::table('complaints')->where('id', $id)->value('status'), changed: ['clinical']);
        };

        schemaRefuses($try($answer(null)), 'changed without its line');
        schemaRefuses($try($notClinical($office)), 'changed without its line');
        schemaAccepts($try($answer('sealed answer')));
        schemaAccepts($try($notClinical($lead)));
    });

    it('writes the doctor of the visit by itself, unless this doctor files', function (): void {
        $visit = wp15bVisit();
        $about = fn (string $id): ?string => DB::table('complaints')->where('id', $id)->value('about_doctor_id');

        expect($about(wp15bCase(['consult_id' => $visit['consult'], 'person_id' => $visit['person']])))->toBe($visit['doctor'])
            ->and($about(wp15bCase(['booking_id' => $visit['booking'], 'person_id' => $visit['person']])))->toBe($visit['doctor'])
            ->and($about(wp15bCase(['consult_id' => $visit['consult'], 'raised_by' => $visit['doctorLogin']])))->toBeNull()
            ->and($about(wp15bCase()))->toBeNull();
    });

    it('lets nobody handle their own case, by login and by number (T13)', function (Closure $who): void {
        [$id, $handler] = $who();
        schemaRefuses(fn () => wp15bSet('complaints', $id, ['assigned_to' => $handler]), 'nobody handles their own case');
        schemaRefuses(fn () => wp15bLine($id, $handler, 'open'), 'a party writes no line of ours');
        schemaAccepts(fn () => wp15bSet('complaints', $id, ['assigned_to' => User::factory()->kind('staff')->create()->id]));
    })->with([
        'the one it is about' => [function (): array {
            $about = User::factory()->kind('staff')->create()->id;

            return [wp15bCase(['about_user_id' => $about]), $about];
        }],
        'the doctor of the consult' => [function (): array {
            $visit = wp15bVisit();

            return [wp15bCase(['consult_id' => $visit['consult']]), $visit['doctorLogin']];
        }],
        'the doctor of the booking' => [function (): array {
            $visit = wp15bVisit();

            return [wp15bCase(['booking_id' => $visit['booking']]), $visit['doctorLogin']];
        }],
        'the one who filed' => [function (): array {
            $by = User::factory()->create()->id;

            return [wp15bCase(['raised_by' => $by]), $by];
        }],
        'another login on the number of the one who filed' => [fn (): array => [
            wp15bCase(['raised_by' => User::factory()->withPhone('+8801711000041')->create()->id]), User::factory()->kind('staff')->withPhone('+8801711000041')->create()->id,
        ]],
        'the medical lead with a doctor login on the same number' => [function (): array {
            $doctor = Doctor::factory()->create(['user_id' => User::factory()->kind('doctor')->withPhone('+8801711000042')->create()->id]);

            return [wp15bCase(['about_doctor_id' => $doctor->id]), User::factory()->kind('staff')->withPhone('+8801711000042')->create()->id];
        }],
        'whoever has the number of the writer on the contact page' => [function (): array {
            $me = User::factory()->kind('staff')->withPhone('+8801711000043')->create();
            $message = wp15bContact(['topic' => 'complaint', 'phone_enc' => 'sealed', 'phone_hash' => DB::raw("(SELECT phone_hash FROM users WHERE id = '{$me->id}')")]);

            return [wp15bCase(['raised_by' => wp15bStaff('ADM'), 'contact_message_id' => $message]), $me->id];
        }],
    ]);

    it('lets the admin who opened one from the contact page handle it', function (): void {
        $admin = wp15bStaff('ADM');
        $id = wp15bCase(['raised_by' => $admin, 'contact_message_id' => wp15bContact(['topic' => 'complaint'])]);

        schemaAccepts(fn () => wp15bSet('complaints', $id, ['assigned_to' => $admin]));
    });

    it('lets whoever filed write only lines they see, about the state and the date', function (): void {
        $by = User::factory()->create()->id;
        $id = wp15bAt('resolved', ['raised_by' => $by]);

        schemaRefuses(fn () => wp15bLine($id, $by, 'closed'), 'a party writes no line of ours');
        schemaRefuses(fn () => wp15bLine($id, $by, 'resolved', true, ['category']), 'a party writes no line of ours');
        schemaAccepts(fn () => wp15bLine($id, $by, 'investigating', true, ['due_at']));
    });

    it('takes a visit that was found out later once, of the same person, by the medical lead or an admin, and asks the handler again', function (): void {
        [$office, $lead, $visit, $other] = [wp15bStaff('OPS'), wp15bStaff('ML'), wp15bVisit(), wp15bVisit()];
        $id = wp15bAt('acknowledged', ['person_id' => $visit['person']]);
        $add = fn (string $consult, string $by) => fn () => DB::transaction(function () use ($id, $consult, $by): void {
            wp15bSet('complaints', $id, ['consult_id' => $consult]);
            wp15bLine($id, $by, 'acknowledged', changed: ['consult_id', 'about_doctor_id']);
            wp15bCommit();
        });

        schemaRefuses($add($other['consult'], $lead), 'not one of the person the complaint is for');
        schemaRefuses($add($visit['consult'], $office), 'changed without its line');
        wp15bSet('complaints', $id, ['assigned_to' => $visit['doctorLogin']]);
        schemaRefuses($add($visit['consult'], $lead), 'nobody handles their own case');
        wp15bSet('complaints', $id, ['assigned_to' => null]);
        wp15bLine($id, $lead, 'acknowledged', changed: ['assigned_to']);
        schemaAccepts($add($visit['consult'], $lead));
        expect(DB::table('complaints')->where('id', $id)->value('about_doctor_id'))->toBe($visit['doctor']);
        schemaRefuses(fn () => wp15bSet('complaints', $id, ['consult_id' => null]), 'what was filed never changes');
    });

    it('freezes a question to a doctor with its answer', function (): void {
        $doctor = Doctor::factory()->create()->id;
        $id = wp15bAsk(wp15bCase(['about_doctor_id' => $doctor]), $doctor, wp15bStaff('OPS'));

        schemaRefuses(fn () => wp15bSet('complaint_statements', $id, ['question_enc' => 'other', 'answer_enc' => 'sealed', 'answered_at' => DB::raw('now()')]), 'one question, one answer');
        schemaRefuses(fn () => wp15bSet('complaint_statements', $id, ['answer_enc' => 'sealed']), 'one question, one answer');
        expect(wp15bSet('complaint_statements', $id, ['answer_enc' => 'sealed', 'answered_at' => DB::raw('now()')]))->toBe(1);
        schemaRefuses(fn () => wp15bSet('complaint_statements', $id, ['answer_enc' => 'other']), 'one question, one answer');
    });

    // A question tells its reader that there is a complaint.
    it('asks nobody but the doctor the complaint is about', function (): void {
        [$doctor, $other] = [Doctor::factory()->create()->id, Doctor::factory()->create()->id];
        $ops = wp15bStaff('OPS');

        schemaRefuses(fn () => wp15bAsk(wp15bCase(['about_doctor_id' => $doctor]), $other, $ops), 'only the doctor it is about');
        schemaRefuses(fn () => wp15bAsk(wp15bCase(), $other, $ops), 'only the doctor it is about');
    });

    it('lets no party ask, also not with another login on the same number', function (): void {
        $doctor = Doctor::factory()->create();
        $phone = '+8801711000077';
        $filer = User::factory()->withPhone($phone)->create()->id;
        $case = wp15bCase(['about_doctor_id' => $doctor->id, 'raised_by' => $filer]);

        schemaRefuses(fn () => wp15bAsk($case, $doctor->id, wp15bStaff('OPS', $phone)), 'a party asks nothing');
    });

    it('lets only those ask who read the words', function (array $case, bool $namesVisit, array $may): void {
        $doctor = Doctor::factory()->create()->id;
        $id = wp15bCase(['about_doctor_id' => $doctor, ...$case]);
        foreach (['ADM', 'ML', 'OPS', 'SUP', 'FIN', 'CE'] as $role) {
            $ask = fn (): string => wp15bAsk($id, $doctor, wp15bStaff($role), ['names_visit' => $namesVisit]);
            in_array($role, $may, true) ? expect($ask())->toBeString() : schemaRefuses($ask, 'may not ask');
        }
    })->with([
        'any other' => [[], false, ['ADM', 'OPS', 'SUP']],
        'it names the visit' => [[], true, ['ADM']],
        'about the treatment' => [['clinical' => true], false, ['ADM', 'ML', 'SUP']],
        'about the treatment, it names the visit' => [['clinical' => true], true, ['ADM', 'ML']],
        'privacy' => [['category' => 'privacy', 'clinical' => true], false, ['ADM']],
        'our own people' => [['category' => 'staff_conduct'], false, ['ADM']],
    ]);

    it('asks nothing once our answer is out, and takes no answer with the question', function (): void {
        $doctor = Doctor::factory()->create()->id;
        $ops = wp15bStaff('OPS');
        foreach (['resolved', 'closed'] as $status) {
            schemaRefuses(fn () => wp15bAsk(wp15bAt($status, ['about_doctor_id' => $doctor]), $doctor, $ops), 'has its answer');
        }
        schemaRefuses(fn () => wp15bAsk(wp15bCase(['about_doctor_id' => $doctor]), $doctor, $ops, ['answer_enc' => 'sealed', 'answered_at' => DB::raw('now()')]), 'starts without an answer');
        expect(wp15bAsk(wp15bAt('investigating', ['about_doctor_id' => $doctor]), $doctor, $ops))->toBeString();
    });
});

describe('what ends (F10, T14)', function (): void {
    /** @return array<string, array{Closure(): array{0: string, 1: string, 2: string|null}}> table, id, the login that filed */
    $ended = [
        'a chat' => [function (string $ago, ?string $user = null): array {
            $user ??= User::factory()->create()->id;
            $id = wp15bThread(['user_id' => $user, 'status' => 'closed', 'closed_at' => DB::raw("now() - interval '{$ago}'")]);
            wp15bRow('support_messages', ['thread_id' => $id, 'sender_user_id' => $user, 'sender_side' => 'user', 'body_enc' => 'sealed', 'sent_at' => DB::raw('now()')]);

            return ['support_threads', $id, 'support_messages'];
        }],
        'a complaint' => [function (string $ago, ?string $user = null): array {
            $id = wp15bAt('resolved', ['raised_by' => $user ?? User::factory()->create()->id]);
            wp15bSet('complaints', $id, ['status' => 'closed', 'closed_at' => DB::raw("now() - interval '{$ago}'")]);
            wp15bLine($id, User::factory()->kind('staff')->create()->id, 'closed');
            wp15bCommit();

            return ['complaints', $id, 'complaint_events'];
        }],
    ];

    it('goes only through the door of the retention, only a year after its end, and its lines with it', function (Closure $make): void {
        [$table, $id, $lines] = $make('2 years');
        $delete = fn (string $case) => fn () => DB::table($table)->where('id', $case)->delete();

        schemaRefuses($delete($id), 'rows leave only by retention');
        schemaRefuses(fn () => DB::table($lines)->delete(), 'rows leave only by retention');
        [, $young] = $make('11 months');
        schemaRefuses(fn () => wp15bDoor($delete($young)), 'closed less than a year ago');
        schemaRefuses(fn () => wp15bDoor(fn () => DB::table($lines)->update(['created_at' => DB::raw('now()')])), 'append-only table '.$lines);

        expect(wp15bDoor($delete($id)))->toBe(1)->and(DB::table($lines)->where($table === 'complaints' ? 'complaint_id' : 'thread_id', $id)->count())->toBe(0);
    })->with($ended);

    it('stays while a legal hold stands on the person of the login that filed it', function (Closure $make): void {
        $person = Person::factory()->create();
        [$table, $id] = $make('6 years', $person->user_id);
        DB::table('legal_holds')->insert(['person_id' => $person->id, 'reason' => str_repeat('a court asks ', 3), 'placed_by' => User::factory()->kind('staff')->create()->id]);

        schemaRefuses(fn () => wp15bDoor(fn () => DB::table($table)->where('id', $id)->delete()), 'a legal hold stands on it');
    })->with($ended);

    it('goes with the reset of the sample data for a sample login only', function (Closure $make): void {
        $user = User::factory()->create()->id;
        [$table, $id] = $make('1 minute', $user);
        $reset = fn () => wp15bDoor(fn () => DB::table($table)->where('id', $id)->delete(), 'dorodi.sample_reset');

        schemaRefuses($reset, 'rows leave only by retention');
        DB::table('users')->where('id', $user)->update(['is_sample' => true]);
        expect($reset())->toBe(1);
    })->with($ended);

    it('lets a message of the contact page go when it has ended, a complaint there only through the door, and none under a hold', function (): void {
        $admin = wp15bStaff('ADM');
        $over = ['status' => 'spam', 'done_by' => $admin, 'outcome_note_enc' => 'sealed', 'done_at' => DB::raw("now() - interval '2 years'")];
        $delete = fn (string $id) => fn () => DB::table('contact_messages')->where('id', $id)->delete();

        schemaRefuses($delete(wp15bContact()), 'nobody has ended it');
        expect($delete(wp15bContact($over))())->toBe(1);
        $complaint = wp15bContact(['topic' => 'complaint'] + $over);
        schemaRefuses($delete($complaint), 'rows leave only by retention');
        expect(wp15bDoor($delete($complaint)))->toBe(1);

        $person = Person::factory()->create(['user_id' => User::factory()->withPhone('+8801711000044')->create()->id]);
        DB::table('legal_holds')->insert(['person_id' => $person->id, 'reason' => str_repeat('a court asks ', 3), 'placed_by' => $admin]);
        $held = wp15bContact(['phone_hash' => DB::raw("(SELECT phone_hash FROM users WHERE id = '{$person->user_id}')")] + $over);
        schemaRefuses($delete($held), 'a legal hold stands on it');
    });
});

it('answers its questions from an index', function (string $sql, array $indexes): void {
    $plan = IndexPlan::of($sql);

    expect(array_filter($indexes, fn (string $index): bool => str_contains($plan, $index)))->not->toBe([], $plan);
})->with([
    'Q9 chats' => ['SELECT id FROM support_threads WHERE urgent_at IS NOT NULL AND urgent_seen_at IS NULL ORDER BY urgent_at LIMIT 50', ['support_threads_urgent_index']],
    'Q9 complaints' => ['SELECT id FROM complaints WHERE urgent_at IS NOT NULL AND urgent_seen_at IS NULL ORDER BY urgent_at LIMIT 50', ['complaints_urgent_index']],
    'Q9 contact page' => ['SELECT id FROM contact_messages WHERE urgent_at IS NOT NULL AND urgent_seen_at IS NULL ORDER BY urgent_at LIMIT 50', ['contact_messages_urgent_index']],
    'Q10 my open one' => ["SELECT id FROM support_threads WHERE user_id = '01900000-0000-7000-8000-000000000001' AND kind = 'chat' AND status <> 'closed'", ['support_threads_one_open_unique', 'support_threads_user_created_index']],
    'Q10 the inbox' => ["SELECT id FROM support_threads WHERE status = 'open' ORDER BY created_at LIMIT 21", ['support_threads_status_created_at_index']],
    'quiet ones' => ["SELECT id FROM support_threads WHERE status = 'waiting_user' AND last_message_at < now() ORDER BY last_message_at LIMIT 500", ['support_threads_quiet_index']],
    'Q18 the other messages about one booking' => ["SELECT id FROM message_logs WHERE must_arrive AND about_type = 'booking' AND about_id = '01900000-0000-7000-8000-000000000001' AND status = 'sent'", ['message_logs_must_arrive_about_index', '_about_id_created_at_idx']],
    'Q11 tasks' => ["SELECT id FROM support_tasks WHERE status = 'open' ORDER BY due_at LIMIT 21", ['support_tasks_status_due_at_index']],
    'Q11 complaints' => ["SELECT id FROM complaints WHERE status = 'open' ORDER BY due_at LIMIT 21", ['complaints_status_due_at_index']],
    'Q12 about a doctor' => ["SELECT id FROM complaints WHERE about_doctor_id = '01900000-0000-7000-8000-000000000001' ORDER BY created_at DESC LIMIT 21", ['complaints_about_doctor_index']],
    'Q16 the contact list' => ["SELECT id FROM contact_messages WHERE status = 'open' ORDER BY place, due_at, id LIMIT 21", ['contact_messages_status_due_index']],
    'Q16 from this phone today' => ["SELECT count(*) FROM contact_messages WHERE phone_hash = decode(repeat('aa', 32), 'hex') AND created_at > now() - interval '1 day'", ['contact_messages_phone_hash_index']],
    'whose time is over' => ["SELECT id FROM contact_messages WHERE done_at < now() - interval '365 days' ORDER BY done_at LIMIT 1000", ['contact_messages_done_at_index']],
    'the newest line' => ["SELECT to_status FROM complaint_events WHERE complaint_id = '01900000-0000-7000-8000-000000000001' ORDER BY seq DESC LIMIT 1", ['complaint_events_complaint_seq_index']],
    'my questions' => ["SELECT id FROM complaint_statements WHERE doctor_id = '01900000-0000-7000-8000-000000000001' ORDER BY asked_at DESC, id DESC LIMIT 21", ['complaint_statements_doctor_index']],
]);

describe('there and back', function (): void {
    $of = fn (int $n): object => require database_path('migrations/'.WP15B_MIGRATIONS[$n].'.php');

    it('goes up, down and up again to the same schema', function () use ($of): void {
        $before = wp15bWorld();
        DatabaseHardening::off();
        $of(1)->down();
        $of(0)->down();
        expect(DB::scalar("SELECT to_regclass('contact_messages')"))->toBeNull();
        $of(0)->up();
        $of(1)->up();
        DatabaseHardening::on();

        expect(wp15bWorld())->toBe($before);
    });

    it('stops before it loses something, and changes nothing', function (Closure $row, int $which, string $says) use ($of): void {
        $row();
        $before = wp15bWorld();
        expect(fn () => $of($which)->down())->toThrow(RuntimeException::class, $says)->and(wp15bWorld())->toBe($before);
    })->with([
        'a phone of the alarm' => [fn () => DB::table('alarm_phones')->insert(['phone_hash' => DB::raw("decode(repeat('aa', 32), 'hex')"), 'phone_enc' => 'sealed']), 0, 'phones of the alarm'],
        'a message of the contact page' => [fn () => wp15bContact(), 0, 'messages of the contact page'],
        'a task without a person' => [fn () => wp15bTask(), 0, 'tasks without a person'],
        'a complaint about our people' => [fn () => wp15bCase(['category' => 'staff_conduct']), 1, 'complaints about our people'],
        'a line that names a field' => [fn () => wp15bLine(wp15bCase(), User::factory()->kind('staff')->create()->id, 'open', changed: ['category']), 1, 'lines that name fields'],
    ]);

    it('does not go up over two open chats of one login, or over a complaint in the hands of its author', function () use ($of): void {
        $of(1)->down();
        $user = User::factory()->kind('staff')->create()->id;
        DB::table('complaints')->insert(['number' => 'CMP-X', 'raised_by' => $user, 'category' => 'other', 'description_enc' => 'x', 'status' => 'open', 'due_at' => DB::raw('now()'), 'assigned_to' => $user]);
        expect(fn () => $of(1)->up())->toThrow(RuntimeException::class, 'CMP-X');
        $of(0)->down();
        wp15bThread(['user_id' => $user]);
        wp15bThread(['user_id' => $user]);
        expect(fn () => $of(0)->up())->toThrow(RuntimeException::class, 'two open conversations');
    });
});
