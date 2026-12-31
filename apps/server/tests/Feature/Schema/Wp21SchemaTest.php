<?php

declare(strict_types=1);

use App\Core\Ids\SystemActor;
use App\Modules\Accounts\Models\Person;
use App\Modules\AI\Models\AiChatMessage;
use App\Modules\AI\Models\AiChatSession;
use App\Modules\DoctorPortal\Models\DoctorChat;
use App\Modules\Prescriptions\Models\Ingredient;
use App\Modules\Prescriptions\Models\PrescriptionItem;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\IndexPlan;

/*
 * The tables of the patient helper (plan-WP-21 "Database first"), migration 2026_12_29_021000: what the database itself refuses,
 * whatever the code above it does. A talk is only added to; it goes as a whole, late, and through one door.
 */

const WP21_MIGRATION = '2026_12_29_021000_helper_texts_and_talks';
const WP21_VALUES = '2026_12_31_021110_helper_reads_values';

function wp21Draft(string $kind): string
{
    $id = (string) Str::uuid7();
    DB::table('rule_sets')->insert(['id' => $id, 'kind' => $kind, 'version_no' => (int) DB::table('rule_sets')->where('kind', $kind)->max('version_no') + 1,
        'status' => 'draft', 'title' => 'Sample', 'change_note' => 'Sample', 'created_by' => SystemActor::ID, 'sample_mode' => true]);

    return $id;
}

/** @param array<string, mixed> $values */
function wp21Topic(string $setId, array $values = []): void
{
    DB::table('helper_topics')->insert([...['rule_set_id' => $setId, 'code' => 'water', 'title_bn' => 'Sample', 'title_en' => 'Sample', 'body_bn' => 'Sample', 'body_en' => 'Sample',
        'phrases_en' => '{"clean water"}', 'source' => 'Sample source', 'sort' => 1], ...$values]);
}

/** @param array<string, mixed> $values */
function wp21Explanation(string $setId, array $values = []): void
{
    DB::table('medicine_explanations')->insert([...['rule_set_id' => $setId, 'ingredient_id' => $values['ingredient_id'] ?? Ingredient::factory()->create()->id, 'used_for_bn' => 'Sample', 'used_for_en' => 'Sample',
        'cautions_bn' => 'Sample', 'cautions_en' => 'Sample', 'source' => 'Sample source'], ...$values]);
}

/** @param array<string, mixed> $values */
function wp21Entry(string $kind, string $setId, array $values = []): void
{
    $kind === 'helper_topics' ? wp21Topic($setId, $values) : wp21Explanation($setId, $values);
}

function wp21Activate(string $setId): void
{
    DB::table('rule_sets')->where('id', $setId)->update(['status' => 'active', 'reviewed_by' => SystemActor::ID, 'published_by' => SystemActor::ID, 'published_at' => DB::raw('now()')]);
}

/** A closed talk with one line, both $days old. */
function wp21OldTalk(int $days, string $triage = 'normal'): string
{
    $then = CarbonImmutable::now()->subDays($days);
    $talk = AiChatSession::factory()->create(['started_at' => $then, 'last_message_at' => $then, 'highest_triage' => $triage]);
    AiChatMessage::factory()->create(['session_id' => $talk->id, 'sent_at' => $then]);
    $talk->update(['closed_at' => $then->addHour()]);

    return $talk->id;
}

/** Deletes the lines of $talk with the door opened for $named. */
function wp21Delete(string $talk, ?string $named): int
{
    DB::statement("SELECT set_config('dorodi.ai_chat_retention', ?, true)", [$named ?? '']);

    return DB::table('ai_chat_messages')->where('session_id', $talk)->delete();
}

describe('the approved texts', function (): void {
    it('are written in a draft and frozen after it', function (string $kind): void {
        $set = wp21Draft($kind);
        wp21Entry($kind, $set);
        wp21Activate($set);

        schemaRefuses(fn () => wp21Entry($kind, $set, ['source' => 'Another']), 'its entries are frozen');
        schemaRefuses(fn () => DB::table($kind)->update(['source' => 'Another']), 'its entries are frozen');
        schemaRefuses(fn () => DB::table($kind)->delete(), 'its entries are frozen');
        schemaRefuses(fn () => DB::statement("TRUNCATE {$kind}"), "append-only table {$kind}");
    })->with(['helper_topics', 'medicine_explanations']);

    it('are never published empty, never in a set of another kind, and hold the kind of their set', function (string $kind): void {
        $empty = wp21Draft($kind);
        schemaRefuses(fn () => wp21Activate($empty), 'has no entries; an empty list is never published');
        schemaRefuses(fn () => wp21Entry($kind, wp21Draft('danger_signs')), "is of kind danger_signs, not {$kind}");
        wp21Entry($kind, $empty);
        schemaRefuses(fn () => DB::table('rule_sets')->where('id', $empty)->update(['kind' => 'danger_signs']), "kind cannot change while {$kind} holds its entries");
    })->with(['helper_topics', 'medicine_explanations']);

    it('refuse a topic outside the rules', function (array $values, string $constraint): void {
        $set = wp21Draft('helper_topics');
        wp21Topic($set, ['code' => 'first']);
        schemaRefuses(fn () => wp21Topic($set, $values), $constraint);
    })->with([
        'the same code twice' => [['code' => 'first'], 'helper_topics_rule_set_code_unique'],
        'a code with capitals' => [['code' => 'Fever care'], 'helper_topics_code_check'],
        'no phrase at all' => [['phrases_en' => '{}'], 'helper_topics_phrases_check'],
        'no word where the text comes from' => [['source' => ' '], 'helper_topics_source_check'],
        'an empty text' => [['body_bn' => "\n "], 'helper_topics_texts_check'],
        'a speciality that is not there' => [['speciality_id' => '0198c0de-0000-7000-8000-000000000001'], 'helper_topics_speciality_id_foreign'],
    ]);

    it('refuse an explanation outside the rules, and keep the content it is about', function (): void {
        $set = wp21Draft('medicine_explanations');
        $content = Ingredient::factory()->create()->id;
        wp21Explanation($set, ['ingredient_id' => $content]);
        schemaRefuses(fn () => wp21Explanation($set, ['ingredient_id' => $content]), 'medicine_explanations_rule_set_ingredient_unique');
        schemaRefuses(fn () => wp21Explanation($set, ['source' => '']), 'medicine_explanations_source_check');
        schemaRefuses(fn () => wp21Explanation($set, ['cautions_en' => ' ']), 'medicine_explanations_texts_check');
        schemaRefuses(fn () => DB::table('ingredients')->where('id', $content)->delete(), 'medicine_explanations_ingredient_id_foreign');
    });
});

describe('a talk', function (): void {
    it('is open once for a login and a person; a new one comes after the first is closed', function (): void {
        $first = AiChatSession::factory()->create();
        $same = ['user_id' => $first->user_id, 'person_id' => $first->person_id];
        schemaRefuses(fn () => AiChatSession::factory()->create($same), 'ai_chat_sessions_one_open_unique');
        schemaAccepts(fn () => AiChatSession::factory()->create(['person_id' => Person::factory()->create()->id] + $same));
        $first->update(['closed_at' => CarbonImmutable::now()]);
        schemaAccepts(fn () => AiChatSession::factory()->create($same));
    });

    it('moves its last time with each line, never back', function (): void {
        $talk = AiChatSession::factory()->create(['last_message_at' => CarbonImmutable::now()->subMinutes(5)]);
        $now = CarbonImmutable::now()->startOfSecond();
        AiChatMessage::factory()->create(['session_id' => $talk->id, 'sent_at' => $now]);
        AiChatMessage::factory()->create(['session_id' => $talk->id, 'sent_at' => $now->subMinutes(2)]);
        expect($talk->fresh()?->last_message_at?->equalTo($now))->toBeTrue();
    });

    it('takes no line when it is closed; a talk that is not there is told by its key', function (): void {
        $talk = AiChatSession::factory()->create(['closed_at' => CarbonImmutable::now()]);
        schemaRefuses(fn () => AiChatMessage::factory()->create(['session_id' => $talk->id]), 'is closed');
        schemaRefuses(fn () => AiChatMessage::factory()->create(['session_id' => '0198c0de-0000-7000-8000-000000000001']), 'ai_chat_messages_session_id_foreign');
    });

    it('has one living case at a doctor', function (string $living): void {
        $talk = AiChatSession::factory()->create();
        $chat = ['person_id' => $talk->person_id, 'ai_chat_session_id' => $talk->id];
        $first = $living === 'awaiting_payment' ? DoctorChat::factory()->withFee()->create($chat) : DoctorChat::factory()->create($chat);
        schemaRefuses(fn () => DoctorChat::factory()->create($chat), 'doctor_chats_one_live_per_talk_unique');
        DB::table('doctor_chats')->where('id', $first->id)->update(['status' => 'expired']);
        schemaAccepts(fn () => DoctorChat::factory()->create($chat));
    })->with(['awaiting_payment', 'waiting']);
});

describe('a line', function (): void {
    it('is stored once for one press', function (): void {
        $key = (string) Str::uuid7();
        $line = AiChatMessage::factory()->create(['client_key' => $key]);
        schemaRefuses(fn () => AiChatMessage::factory()->create(['session_id' => $line->session_id, 'client_key' => $key]), 'ai_chat_messages_client_key_unique');
        schemaAccepts(fn () => AiChatMessage::factory()->create(['client_key' => $key]));
        schemaAccepts(fn () => AiChatMessage::factory()->count(2)->create(['session_id' => $line->session_id]));
    });

    it('names the approved text it shows, by kind and id', function (): void {
        $id = (string) Str::uuid7();
        schemaRefuses(fn () => AiChatMessage::factory()->create(['source_type' => 'helper_topic']), 'ai_chat_messages_source_check');
        schemaRefuses(fn () => AiChatMessage::factory()->create(['source_id' => $id]), 'ai_chat_messages_source_check');
        schemaRefuses(fn () => AiChatMessage::factory()->create(['source_type' => 'the_internet', 'source_id' => $id]), 'ai_chat_messages_source_type_check');
        schemaAccepts(fn () => AiChatMessage::factory()->create(['source_type' => 'helper_topic', 'source_id' => $id]));
        schemaAccepts(fn () => AiChatMessage::factory()->create(['source_type' => 'observation', 'source_id' => $id]));
        schemaRefuses(fn () => AiChatMessage::factory()->create(['source_type' => 'medicine_explanation', 'source_id' => $id]), 'ai_chat_messages_medicine_check');
        schemaAccepts(fn () => AiChatMessage::factory()->create(['source_type' => 'medicine_explanation', 'source_id' => $id, 'prescription_item_id' => PrescriptionItem::factory()->create()->id]));
    });

    it('knows the reasons of the helper to refuse', function (string $reason): void {
        schemaAccepts(fn () => AiChatMessage::factory()->refused()->create(['refusal_reason' => $reason]));
    })->with(['switch_off', 'dose_change', 'diagnosis_request', 'out_of_scope', 'not_own_medicine', 'better_doctor', 'no_approved_text', 'unsafe_reply', 'not_own_value']);
});

describe('the door for old talks', function (): void {
    it('is shut: nothing goes without the name of this one talk', function (): void {
        $old = wp21OldTalk(400);
        foreach ([null, 'on', wp21OldTalk(400)] as $named) {
            schemaRefuses(fn () => wp21Delete($old, $named), 'append-only table ai_chat_messages');
        }
        schemaRefuses(function () use ($old): void {
            DB::statement("SELECT set_config('dorodi.ai_chat_retention', ?, true)", [$old]);
            DB::table('ai_chat_messages')->where('session_id', $old)->update(['body_enc' => 'other']);
        }, 'append-only table ai_chat_messages');
        expect(wp21Delete($old, $old))->toBe(1);
    });

    it('keeps what is young, open or under a legal hold, and danger for a year', function (int $days, string $triage, array $talk, bool $goes): void {
        $id = wp21OldTalk($days, $triage);
        $talk === [] || DB::table('ai_chat_sessions')->where('id', $id)->update($talk);
        $goes ? expect(wp21Delete($id, $id))->toBe(1) : schemaRefuses(fn () => wp21Delete($id, $id), 'append-only table ai_chat_messages');
    })->with([
        'quiet for 29 days' => [29, 'normal', [], false],
        'quiet for 31 days' => [31, 'beyond_normal', [], true],
        'still open' => [400, 'normal', ['closed_at' => null], false],
        'a hold of tomorrow' => [400, 'normal', ['legal_hold_until' => CarbonImmutable::now()->addDay()->toIso8601String()], false],
        'a hold that is over' => [400, 'normal', ['legal_hold_until' => CarbonImmutable::now()->subDay()->toIso8601String()], true],
        'danger after 360 days' => [360, 'danger', [], false],
        'danger after 370 days' => [370, 'danger', [], true],
    ]);

    it('lets the whole talk go and keeps the case of the doctor', function (): void {
        $id = wp21OldTalk(400);
        $case = DoctorChat::factory()->create(['ai_chat_session_id' => $id, 'person_id' => DB::table('ai_chat_sessions')->where('id', $id)->value('person_id')]);
        wp21Delete($id, $id);
        DB::table('doctor_chats')->where('ai_chat_session_id', $id)->update(['ai_chat_session_id' => null]);
        expect(DB::table('ai_chat_sessions')->where('id', $id)->delete())->toBe(1)->and($case->fresh())->not->toBeNull();
    });
});

it('finds each thing by its index', function (string $sql, array $bindings, string $index): void {
    expect(IndexPlan::of($sql, $bindings))->toContain($index);
})->with([
    'my open talk about this person' => ['SELECT id FROM ai_chat_sessions WHERE user_id = ? AND person_id = ? AND closed_at IS NULL', ['0198c0de-0000-7000-8000-000000000001', '0198c0de-0000-7000-8000-000000000002'], 'ai_chat_sessions_one_open_unique'],
    'talks that are too old' => ["SELECT id FROM ai_chat_sessions WHERE highest_triage = 'normal' AND last_message_at < now() - interval '1 year' ORDER BY last_message_at LIMIT 500", [], 'ai_chat_sessions_retention_index'],
    'cases whose time to pay is over' => ["SELECT id FROM doctor_chats WHERE status = 'awaiting_payment' AND pay_by <= now() ORDER BY pay_by LIMIT 500", [], 'doctor_chats_pay_by_index'],
    'the case of a talk' => ["SELECT id FROM doctor_chats WHERE ai_chat_session_id = ? AND status IN ('awaiting_payment','waiting','assigned')", ['0198c0de-0000-7000-8000-000000000001'], 'doctor_chats_one_live_per_talk_unique'],
]);

it('goes down and up again while the tables are empty, and refuses to go down over texts or talks', function (): void {
    $migration = require database_path('migrations/'.WP21_MIGRATION.'.php');
    $values = require database_path('migrations/'.WP21_VALUES.'.php');
    $tables = "'^(ai_chat_|doctor_chats|rule_sets|helper_topics|medicine_explanations)'";
    $shape = fn (): array => array_map(fn (object $row): array => (array) $row, DB::select(
        "SELECT conrelid::regclass::text AS t, conname::text AS n, pg_get_constraintdef(oid) AS d FROM pg_constraint WHERE conrelid::regclass::text ~ {$tables}
         UNION ALL SELECT tablename::text, indexname::text, indexdef FROM pg_indexes WHERE tablename ~ {$tables}
         UNION ALL SELECT table_name::text, column_name::text, data_type || is_nullable || coalesce(column_default, '') FROM information_schema.columns WHERE table_name ~ {$tables}
         UNION ALL SELECT tgrelid::regclass::text, tgname::text, pg_get_triggerdef(oid) FROM pg_trigger WHERE tgrelid::regclass::text ~ {$tables} AND NOT tgisinternal
         UNION ALL SELECT 'function', proname::text, prosrc FROM pg_proc WHERE proname IN ('rule_sets_publish_guard', 'core_rule_sets_kind_guard') ORDER BY 1, 2, 3"));
    $now = $shape();

    // The later one widened two rules of the first.
    $values->down();
    $migration->down();
    expect(DB::table('pg_proc')->whereIn('proname', ['ai_chat_messages_guard', 'ai_chat_messages_open_guard'])->count())->toBe(0)
        ->and(DB::scalar("SELECT to_regclass('helper_topics')"))->toBeNull()
        ->and(DB::scalar("SELECT to_regclass('medicine_explanations')"))->toBeNull();
    schemaRefuses(fn () => wp21Draft('helper_topics'), 'rule_sets_kind_check');
    $migration->up();
    $values->up();
    expect($shape())->toEqual($now);

    DB::beginTransaction();
    wp21Draft('helper_topics');
    expect(fn () => $migration->down())->toThrow(RuntimeException::class, '2026_12_29_021000 does not go back');
    DB::rollBack();
    AiChatSession::factory()->create();
    expect(fn () => $migration->down())->toThrow(RuntimeException::class, '2026_12_29_021000 does not go back');
});

it('keeps the rules for a line about a value while such a line stands', function (array $line): void {
    $values = require database_path('migrations/'.WP21_VALUES.'.php');
    AiChatMessage::factory()->create($line);

    expect(fn () => $values->down())->toThrow(RuntimeException::class, '2026_12_31_021110 does not go back');
})->with([
    'the value' => [['source_type' => 'observation', 'source_id' => '0198c0de-0000-7000-8000-000000000001']],
    'the no' => [['role' => 'assistant', 'refused' => true, 'refusal_reason' => 'not_own_value']],
]);

it('takes the paid chat back and makes it again, and stays while a chat waits for its money', function (): void {
    $migration = require database_path('migrations/2026_12_31_021100_paid_doctor_chats.php');
    $guard = fn (): string => (string) DB::scalar("SELECT prosrc FROM pg_proc WHERE proname = 'doctor_chats_guard'");
    $now = $guard();

    $migration->down();
    expect(DB::table('information_schema.columns')->where('table_name', 'doctor_chats')->where('column_name', 'pay_by')->exists())->toBeFalse()
        ->and($guard())->not->toBe($now);
    $migration->up();
    expect($guard())->toBe($now);

    DoctorChat::factory()->withFee()->create();
    expect(fn () => $migration->down())->toThrow(RuntimeException::class, '2026_12_31_021100 does not go back');
});
