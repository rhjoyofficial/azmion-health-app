<?php

declare(strict_types=1);

use App\Core\RuleSets\RuleSetKind;
use App\Models\User;
use App\Modules\AI\Actions\Helper\ShowMedicines;
use App\Modules\AI\Models\AiChatMessage;
use App\Modules\Prescriptions\Models\Prescription;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AiServiceFake;
use Tests\Support\BookingFixtures;
use Tests\Support\HelperPagesContract;
use Tests\Support\HelperScene;
use Tests\Support\RuleSetFixtures;
use Tests\Support\RxFixtures;

uses(RefreshDatabase::class);

/*
 * What an own medicine is for (FR-AIP-04, plan-WP-21 decision 11): approved texts for every content, only for a medicine on an own prescription
 * that counts now. A hidden, a replaced, a foreign and an unknown one get the same sentence, so nobody finds out what is hidden.
 */

beforeEach(function (): void {
    $this->scene = HelperScene::signedUp();
    $this->paper = RxFixtures::signedFor($this->scene->person->id, 'amoxicillin');
    $this->item = medicine21_item($this->paper);
    $this->scene->open();
});

/** What stands in the talk for whoever may not see the prescription (any more). */
const MEDICINE21_NEUTRAL = 'A medicine from the prescription';

function medicine21_item(Prescription $paper): string
{
    return (string) DB::table('prescription_items')->where('version_id', $paper->refresh()->current_version_id)->value('id');
}

/** Approved texts for these contents. @param list<string> $names */
function medicine21_texts(array $names): void
{
    RuleSetFixtures::activeSet(RuleSetKind::MedicineExplanations, array_map(static fn (string $name): array => [
        'ingredient_id' => DB::table('ingredients')->where('name', $name)->value('id'), 'used_for_en' => "What {$name} is for.", 'cautions_en' => 'Be careful.',
    ], $names));
}

/** @return list<array{0: string, 1: string, 2: string|null}> what stands after the press */
function medicine21_press(HelperScene $scene, string $item, ?User $as = null): array
{
    $scene->call('POST', "talks/{$scene->talkId}/messages", ['medicine' => $item, 'clientKey' => (string) Str::uuid7()], $as)->assertCreated();

    return $scene->lines($as);
}

it('shows the approved text of an own medicine, without any AI', function (): void {
    medicine21_texts(['amoxicillin']);
    $lines = medicine21_press($this->scene, $this->item);
    $talk = $this->scene->call('GET', "talks/{$this->scene->talkId}")->json();

    expect($lines[0][0])->toBe('question')->and($lines[1])->toBe(['medicine', "What amoxicillin is for.\n\nBe careful.", null])
        ->and($talk['lines'][1]['content'])->toBe('amoxicillin')->and(HelperPagesContract::mismatches('HelperTalk', $talk))->toBe([])->and(HelperScene::jobs())->toBe([])
        ->and(DB::table('ai_chat_messages')->where('role', 'assistant')->value('source_type'))->toBe('medicine_explanation');
});

it('shows nothing when one of two contents has no text, and one line for each when both have', function (): void {
    $two = RxFixtures::signedFor($this->scene->person->id, 'amoxicillin + clavulanic acid');
    $item = medicine21_item($two);
    expect(DB::table('prescription_item_ingredients')->where('item_id', $item)->count())->toBe(2);
    medicine21_texts(['amoxicillin']);
    expect(medicine21_press($this->scene, $item)[1])->toBe(['refused', __('helper_replies.medicine_without_text', [], 'en'), 'no_approved_text']);

    medicine21_texts(['amoxicillin', 'clavulanic acid']);
    expect(array_column(array_slice(medicine21_press($this->scene, $item), 3), 0))->toBe(['medicine', 'medicine']);
});

it('gives one and the same sentence to everything that is not an own medicine of now', function (Closure $which): void {
    medicine21_texts(['amoxicillin']);
    $lines = medicine21_press($this->scene, $which($this));

    expect($lines)->toBe([['question', MEDICINE21_NEUTRAL, null], ['refused', __('helper_replies.not_own_medicine', [], 'en'), 'not_own_medicine']]);
})->with([
    'nowhere' => [fn () => (string) Str::uuid7()],
    'no id' => [fn () => 'napa'],
    'of somebody else' => [fn () => medicine21_item(RxFixtures::signedFor(BookingFixtures::signedUp()[1]->id, 'amoxicillin'))],
    'cancelled' => [function ($test): string {
        DB::statement('SET LOCAL session_replication_role = replica');
        DB::table('prescriptions')->where('id', $test->paper->id)->update(['status' => 'cancelled']);
        DB::statement('SET LOCAL session_replication_role = origin');

        return $test->item;
    }],
    'replaced by a newer version' => [function ($test): string {
        DB::statement('SET LOCAL session_replication_role = replica');
        DB::table('prescription_versions')->where('id', $test->paper->current_version_id)->update(['status' => 'superseded']);
        DB::statement('SET LOCAL session_replication_role = origin');

        return $test->item;
    }],
]);

it('tells a caregiver nothing about what is hidden from them: the sentence, the list and the access log are as for nothing at all', function (): void {
    $hidden = RxFixtures::signedFor($this->scene->person->id, 'clavulanic acid');
    RxFixtures::hide($hidden);
    medicine21_texts(['amoxicillin', 'clavulanic acid']);
    $acts = BookingFixtures::caregiver($this->scene->person, ['act_for', 'prescriptions']);
    $this->scene->open($acts);
    app()->forgetScopedInstances();

    expect(array_column(app(ShowMedicines::class)->handle($acts, $this->scene->person->id), 'id'))->toBe([$this->item])
        ->and(medicine21_press($this->scene, medicine21_item($hidden), $acts)[1][2])->toBe('not_own_medicine')
        ->and(DB::table('access_logs')->where('subject_id', $hidden->id)->count())->toBe(0)
        ->and(medicine21_press($this->scene, $this->item, $acts)[3][0])->toBe('medicine')
        // One for the press, one for the talk that was shown with its name.
        ->and(DB::table('access_logs')->where('user_id', $acts->id)->pluck('subject_id')->all())->toContain($this->paper->id)->toContain($this->scene->person->id);
});

/** What takes the right to the prescriptions away, while the talk itself stays theirs. */
dataset('rights that end', [
    'the leave to see prescriptions' => [fn ($test, User $acts) => DB::table('access_grants')->where('grantee_id', $acts->id)->where('scope', 'prescriptions')->update(['revoked_at' => now()])],
    'hidden from everybody' => [fn ($test) => RxFixtures::hide($test->paper)],
    'hidden from this one' => [fn ($test, User $acts) => RxFixtures::hide($test->paper, $acts)],
]);

it('shows no name and no text of a medicine any more once the right to it has ended, in no line, and all of it to the person', function (Closure $end): void {
    medicine21_texts(['amoxicillin']);
    $acts = BookingFixtures::caregiver($this->scene->person, ['act_for', 'prescriptions']);
    DB::table('users')->where('id', $acts->id)->update(['locale' => 'en']);
    $this->scene->open($acts);
    medicine21_press($this->scene, $this->item, $acts);
    $this->scene->call('POST', "talks/{$this->scene->talkId}/messages", ['text' => 'What is amoxicillin for?', 'clientKey' => (string) Str::uuid7()], $acts)->assertCreated();
    $this->scene->work();
    expect(array_column($this->scene->lines($acts), 0))->toBe(['question', 'medicine', 'question', 'which_medicine'])
        ->and(json_encode($this->scene->lines($acts)))->toContain('What amoxicillin is for.')->toContain('What is amoxicillin for?');

    $end($this, $acts);
    $read = DB::table('access_logs')->where('user_id', $acts->id)->count();
    $talk = $this->scene->call('GET', "talks/{$this->scene->talkId}", as: $acts)->assertOk();

    expect(array_column($talk->json('lines'), 'text'))->toBe(array_fill(0, 4, MEDICINE21_NEUTRAL))
        ->and(mb_strtolower((string) $talk->getContent()))->not->toContain('amoxicillin')->not->toContain('be careful')
        ->and(array_column($talk->json('lines'), 'kind'))->toBe(['question', 'medicine', 'question', 'medicine'])
        ->and(array_filter(array_column($talk->json('lines'), 'content')))->toBe([])
        ->and(DB::table('access_logs')->where('user_id', $acts->id)->count())->toBe($read);
})->with('rights that end');

it('keeps nothing of the prescription in the words of a line, only which medicine it was', function (): void {
    medicine21_texts(['amoxicillin']);
    medicine21_press($this->scene, $this->item);
    $lines = AiChatMessage::query()->where('session_id', $this->scene->talkId)->orderBy('sent_at')->get();

    expect($lines->pluck('body_enc')->all())->toBe([MEDICINE21_NEUTRAL, MEDICINE21_NEUTRAL])->and($lines->pluck('prescription_item_id')->all())->toBe([$this->item, $this->item]);
});

it('still shows the name of a medicine whose prescription was replaced since, for it was read with a right', function (): void {
    medicine21_texts(['amoxicillin']);
    medicine21_press($this->scene, $this->item);
    DB::statement('SET LOCAL session_replication_role = replica');
    DB::table('prescription_versions')->where('id', $this->paper->current_version_id)->update(['status' => 'superseded']);
    DB::statement('SET LOCAL session_replication_role = origin');

    expect($this->scene->lines()[1][1])->toBe("What amoxicillin is for.\n\nBe careful.");
});

it('writes one line into the access log when the prescriptions are read for a typed question, however many medicines there are', function (): void {
    RxFixtures::signedFor($this->scene->person->id, 'clavulanic acid');
    $acts = BookingFixtures::caregiver($this->scene->person, ['act_for', 'prescriptions']);
    $this->scene->open($acts);
    $this->scene->call('POST', "talks/{$this->scene->talkId}/messages", ['text' => 'My neighbour is loud.', 'clientKey' => (string) Str::uuid7()], $acts)->assertCreated();
    $this->scene->work();

    expect(DB::table('access_logs')->where('user_id', $acts->id)->get(['subject_type', 'subject_id', 'basis'])->map(fn (object $row): array => (array) $row)->all())
        ->toBe([['subject_type' => 'persons', 'subject_id' => $this->scene->person->id, 'basis' => 'acting_for']]);
});

it('writes a line into the access log for the buttons "my medicines", and none for the person', function (): void {
    $acts = BookingFixtures::caregiver($this->scene->person, ['act_for', 'prescriptions']);
    foreach ([$acts, $this->scene->user] as $reader) {
        app()->forgetScopedInstances();
        Auth::guard()->setUser(User::query()->findOrFail($reader->id));
        expect(app(ShowMedicines::class)->handle($reader, $this->scene->person->id))->toHaveCount(1);
    }

    expect(DB::table('access_logs')->pluck('user_id')->all())->toBe([$acts->id]);
});

it('shows no medicine to a caregiver who may not see prescriptions', function (): void {
    $acts = BookingFixtures::caregiver($this->scene->person, ['act_for']);
    app()->forgetScopedInstances();

    expect(app(ShowMedicines::class)->handle($acts, $this->scene->person->id))->toBe([]);
});

it('answers a typed name of an own medicine with the buttons, and of another one like any question', function (): void {
    $this->scene->ai->results['patient_chat_answer'] = ['topic' => null, 'speciality' => null];
    $this->scene->say('What is amoxicillin for?');
    $this->scene->work();
    $this->scene->say('What is warfarin for?');
    $this->scene->work();

    expect($this->scene->kinds())->toBe(['question', 'which_medicine', 'question', 'refused'])->and($this->scene->lines()[3][2])->toBe('no_approved_text');
});

it('never answers a dose or a stop, also not for an own medicine', function (string $question): void {
    $this->scene->say($question);

    expect($this->scene->lines()[1][2])->toBe('dose_change')->and(HelperScene::jobs())->toBe([]);
})->with(['Can I stop taking amoxicillin?', 'Which dose of amoxicillin?', 'amoxicillin 500 mg twice?']);

it('explains nothing while the switch is off, and nothing after a danger', function (): void {
    medicine21_texts(['amoxicillin']);
    AiServiceFake::setting('helper.medicine_explainer', false);
    expect(medicine21_press($this->scene, $this->item)[1][2])->toBe('switch_off')->and(app(ShowMedicines::class)->handle(User::query()->findOrFail($this->scene->user->id), $this->scene->person->id))->toBe([]);
    AiServiceFake::setting('helper.medicine_explainer', true);
    $this->scene->say(HelperScene::DANGER);
    expect(array_last(medicine21_press($this->scene, $this->item))[0])->toBe('danger');
});
