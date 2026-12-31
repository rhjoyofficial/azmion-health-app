<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\AI\Models\AiChatMessage;
use App\Modules\Vault\Models\Observation;
use App\Modules\Vault\Models\VaultItem;
use App\Modules\Vault\Reads\OwnReportValues;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AiServiceFake;
use Tests\Support\BookingFixtures;
use Tests\Support\HelperPagesContract;
use Tests\Support\HelperScene;
use Tests\Support\QueueFixtures;
use Tests\Support\RosterFixtures;
use Tests\Support\RxFixtures;
use Tests\Support\VaultFixtures;

uses(RefreshDatabase::class);

/*
 * The helper reads a value of the own report back (FR-AIP-03, plan-WP-21 point 18): the number and the range the report prints, by our program and
 * without a word about what it means. The switch is off by default, and a dangerous value is left to a doctor.
 */

beforeEach(function (): void {
    $this->scene = HelperScene::signedUp();
    $this->value = Observation::factory()->create(['person_id' => $this->scene->person->id, 'entered_by' => $this->scene->user->id, 'code' => 'hba1c_own', 'label' => 'HbA1c', 'value_num' => '7.1000',
        'unit' => '%', 'ref_low' => '4.0000', 'ref_high' => '5.6000', 'source' => 'report', 'observed_at' => CarbonImmutable::parse('2027-01-10 05:00:00')]);
    $this->scene->open();
    AiServiceFake::setting('helper.report_reader', true);
});

/** @return list<array{0: string, 1: string, 2: string|null}> */
function value21_press(HelperScene $scene, string $id, ?User $as = null): array
{
    $scene->call('POST', "talks/{$scene->talkId}/messages", ['value' => $id, 'clientKey' => (string) Str::uuid7()], $as)->assertCreated();

    return $scene->lines($as);
}

const VALUE21_NEUTRAL = 'A value from the report';

it('says the number, the range of the report and the day, and that it does not say what it means', function (): void {
    $lines = value21_press($this->scene, $this->value->id);
    $talk = $this->scene->call('GET', "talks/{$this->scene->talkId}")->json();

    expect($lines[0])->toBe(['question', 'HbA1c', null])->and($lines[1][0])->toBe('value')
        ->and($lines[1][1])->toBe('HbA1c: 7.1 %, taken on 10/01/2027. The report itself prints the range 4 to 5.6. The helper does not say what this means. A doctor can explain it to you.')
        ->and($talk['level'])->toBe('normal')->and(HelperPagesContract::mismatches('HelperTalk', $talk))->toBe([])->and(HelperScene::jobs())->toBe([]);
});

it('keeps the name and the number out of the stored words', function (): void {
    value21_press($this->scene, $this->value->id);
    $stored = $this->scene->call('GET', "talks/{$this->scene->talkId}")->json('lines.0.id');

    expect(AiChatMessage::query()->pluck('body_enc')->unique()->all())->toBe([VALUE21_NEUTRAL])
        ->and(DB::table('ai_chat_messages')->where('id', $stored)->value('source_id'))->toBe($this->value->id);
});

it('says plainly when the report prints no range, or half of one', function (?string $low, ?string $high, string $words): void {
    $this->value->update(['ref_low' => $low, 'ref_high' => $high]);

    expect(value21_press($this->scene, $this->value->id)[1][1])->toContain($words);
})->with([
    'none' => [null, null, 'The report prints no range.'],
    'only up to' => [null, '5.6000', 'The report itself prints: up to 5.6.'],
    'only from' => ['4.0000', null, 'The report itself prints: 4 or more.'],
]);

it('reads nothing while the switch is off', function (): void {
    AiServiceFake::setting('helper.report_reader', false);

    expect(value21_press($this->scene, $this->value->id)[1])->toBe(['refused', __('helper_replies.switch_off', [], 'en'), 'switch_off'])
        ->and($this->scene->page()->viewData('page')['props']['values'])->toBe([]);
});

it('leaves a dangerous value to a doctor', function (): void {
    $this->value->update(['is_critical' => true]);
    $lines = value21_press($this->scene, $this->value->id);

    expect($lines[1][0])->toBe('beyond_normal')->and($lines[1][1])->not->toContain('7.1');
});

it('gives one and the same sentence to every value that is not one of an own report', function (Closure $which): void {
    expect(value21_press($this->scene, $which($this)))->toBe([['question', VALUE21_NEUTRAL, null], ['refused', __('helper_replies.not_own_value', [], 'en'), 'not_own_value']]);
})->with([
    'nowhere' => [fn () => (string) Str::uuid7()],
    'no id' => [fn () => 'hba1c'],
    'of somebody else' => [fn () => Observation::factory()->create(['person_id' => BookingFixtures::signedUp()[1]->id, 'source' => 'report'])->id],
    'deleted' => [fn ($test) => tap($test->value->id, fn () => $test->value->update(['deleted_at' => CarbonImmutable::now()]))],
    'measured at home' => [fn ($test) => tap($test->value->id, fn () => $test->value->update(['source' => 'wellness']))],
]);

it('shows the newest value of each kind as a button, with its day', function (): void {
    $old = $this->value->replicate()->fill(['id' => (string) Str::uuid7(), 'observed_at' => CarbonImmutable::parse('2026-06-01 05:00:00')]);
    $old->save();
    $page = $this->scene->page()->viewData('page')['props'];

    expect($page['values'])->toBe([['id' => $this->value->id, 'nameBn' => 'HbA1c', 'nameEn' => 'HbA1c', 'at' => '2027-01-10T05:00:00Z']])
        ->and(HelperPagesContract::mismatches('HelperPage', $page))->toBe([]);
});

it('shows a caregiver nothing they may not see in the vault, also once their right has ended', function (): void {
    $acts = BookingFixtures::caregiver($this->scene->person, ['act_for']);
    $reads = BookingFixtures::caregiver($this->scene->person, ['act_for', 'vault_all']);
    DB::table('users')->whereIn('id', [$acts->id, $reads->id])->update(['locale' => 'en']);
    app()->forgetScopedInstances();
    expect(app(OwnReportValues::class)->all($acts, $this->scene->person->id))->toBe([]);

    $this->scene->open($acts);
    expect(value21_press($this->scene, $this->value->id, $acts)[1][2])->toBe('not_own_value');

    $this->scene->open($reads);
    expect(value21_press($this->scene, $this->value->id, $reads)[1][0])->toBe('value')
        ->and(DB::table('access_logs')->where('user_id', $reads->id)->count())->toBeGreaterThan(0);
    DB::table('access_grants')->where('grantee_id', $reads->id)->where('scope', 'vault_all')->update(['revoked_at' => now()]);
    expect(array_column($this->scene->lines($reads), 1))->toBe([VALUE21_NEUTRAL, VALUE21_NEUTRAL]);
});

it('says nothing of a value whose report the lab took back', function (): void {
    $paper = VaultFixtures::item($this->scene->person);
    $this->value->update(['vault_item_id' => $paper->id]);
    expect(value21_press($this->scene, $this->value->id)[1][0])->toBe('value');
    DB::statement('SET LOCAL session_replication_role = replica');
    VaultItem::query()->whereKey($paper->id)->update(['withdrawn_at' => CarbonImmutable::now()]);
    DB::statement('SET LOCAL session_replication_role = origin');

    expect(array_column($this->scene->lines(), 1))->toBe([VALUE21_NEUTRAL, VALUE21_NEUTRAL]);
});

it('goes to a doctor on duty without the name of the value', function (): void {
    $ann = RosterFixtures::doctor(['DUT'], 'Farhana Haque');
    QueueFixtures::shift($ann);
    value21_press($this->scene, $this->value->id);
    $lines = DB::table('ai_chat_messages')->where('session_id', $this->scene->talkId)->where('role', 'user')->pluck('id')->all();
    $chatId = $this->scene->call('POST', "talks/{$this->scene->talkId}/send", ['lines' => $lines])->assertCreated()->json('id');
    RxFixtures::onConsole(RosterFixtures::login($ann));
    $this->withoutVite()->postJson("/console/chats/{$chatId}/claim")->assertOk();

    expect(array_column($this->get("/console/chats/{$chatId}")->assertOk()->viewData('page')['props']['chat']['lines'], 'text'))->toBe([VALUE21_NEUTRAL]);
});
