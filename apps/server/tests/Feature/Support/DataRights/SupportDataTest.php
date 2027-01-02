<?php

declare(strict_types=1);

use App\Core\DataRights\ErasureContext;
use App\Core\DataRights\ErasureRun;
use App\Core\DataRights\ExportBundle;
use App\Core\DataRights\PersonDataMap;
use App\Core\DataRights\PersonDataRegistry;
use App\Modules\Support\Actions\Chat\WriteMessage;
use App\Modules\Support\Actions\Complaints\MoveComplaint;
use App\Modules\Support\DataRights\SupportSection;
use App\Modules\Support\Enums\TaskKind;
use App\Modules\Support\Jobs\EndContactMessagesJob;
use App\Modules\Support\Models\ContactMessage;
use App\Modules\Support\Models\SupportThread;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\ComplaintFixtures;
use Tests\Support\MessageFixtures;
use Tests\Support\SupportFixtures;

/*
 * Support and the rights over one's data (plan-WP-15 decisions 40 and 43): the copy says what the pages say, a deletion keeps the cases
 * for their years and ends what waits, and the messages of the contact page have a short life of their own.
 */

beforeEach(function (): void {
    $this->clock = SupportFixtures::boot();
    $this->patient = SupportFixtures::patient();
    $this->office = SupportFixtures::staff();
});

/** @return list<string> label and parts, words as "[word]" */
function wp15bCopyOf(string $personId): array
{
    app()->forgetScopedInstances();
    $bundle = new ExportBundle;
    app(PersonDataRegistry::class)->section(SupportSection::KEY)?->export($personId, $bundle);

    return array_map(static fn (array $line): string => $line['label'].': '.implode(' ', array_map(static fn (string|array $part): string => is_array($part) ? "[{$part['word']}]" : $part, $line['parts'])),
        $bundle->sections()[SupportSection::KEY]['lines']);
}

it('gives a person their conversations and complaints with our answers, and nothing we wrote for each other', function (): void {
    app(WriteMessage::class)->handle($this->patient, 'Where is my receipt?');
    $this->clock->advance('1 minute');
    $chat = SupportFixtures::chatOf($this->patient);
    SupportFixtures::post($this->office, "/admin/support/threads/{$chat->id}/messages", ['body' => 'On the page of the payment.'])->assertSessionHasNoErrors();
    $case = ComplaintFixtures::filed($this->patient, words: 'The picture froze.');
    ComplaintFixtures::taken($this->office, $case);
    app(MoveComplaint::class)->note($this->office, $case->id, 'Difficult person');
    ComplaintFixtures::settle();
    $this->clock->advance('1 minute');
    ComplaintFixtures::answered($this->office, $case, 'We have repaired it.');

    $lines = wp15bCopyOf(ComplaintFixtures::person($this->patient)->id);
    $all = implode("\n", $lines);
    expect($lines[0])->toStartWith('support_thread: [support_kind.chat]')
        ->and($lines[1])->toStartWith('support_own_words: ')->toEndWith('Where is my receipt?')
        ->and($lines[2])->toStartWith('support_our_words: ')->toEndWith('On the page of the payment.')
        ->and($all)->toContain("complaint: {$case->number} [complaint_topic.technical]")->toContain('[complaint_state.resolved]')->toContain('support_own_words: The picture froze.')->toContain('We have repaired it.')
        ->not->toContain('Difficult')->not->toContain('Nadia Office');
});

it('has a word in both languages for every label and state', function (): void {
    foreach (['bn', 'en'] as $locale) {
        $words = json_decode((string) file_get_contents(lang_path("json/accounts_export/{$locale}.json")), true);
        $needed = ['section.support_cases', 'label.support_thread', 'label.support_own_words', 'label.support_our_words', 'label.complaint',
            ...array_map(fn (string $kind): string => "value.support_kind.{$kind}", ['chat', 'call_back']),
            ...array_map(fn (string $state): string => "value.complaint_state.{$state}", ['open', 'acknowledged', 'investigating', 'escalated', 'resolved', 'closed']),
            'label.review', ...array_map(fn (string $state): string => "value.review_state.{$state}", ['waiting', 'published', 'stars_only', 'not_shown', 'taken_back']),
            ...array_map(fn (string $topic): string => "value.complaint_topic.{$topic}", ['doctor_conduct', 'no_show', 'payment', 'refund', 'technical', 'privacy', 'prescription', 'staff_conduct', 'other'])];
        foreach ($needed as $key) {
            expect($words)->toHaveKey("accounts_export.{$key}");
        }
    }
});

it('keeps the cases at a deletion, ends what waits, and leaves a danger word that nobody has seen', function (): void {
    app(WriteMessage::class)->handle($this->patient, 'Where is my receipt?');
    $chat = SupportFixtures::chatOf($this->patient);
    $urgent = SupportThread::query()->create(['user_id' => $this->patient->id, 'person_id' => $chat->person_id, 'kind' => 'call_back', 'status' => 'open', 'urgent_at' => $this->clock->now()]);
    foreach ([TaskKind::CallBack, TaskKind::DangerMessage] as $kind) {
        DB::table('support_tasks')->insert(['kind' => $kind->value, 'status' => 'open', 'user_id' => $this->patient->id, 'person_id' => $chat->person_id, 'source_type' => 'support_thread', 'source_id' => $urgent->id, 'due_at' => $this->clock->now()->format('Y-m-d H:i:sP')]);
    }
    $case = ComplaintFixtures::filed($this->patient);
    $person = ComplaintFixtures::person($this->patient)->id;

    $report = app(PersonDataRegistry::class)->section(SupportSection::KEY)?->erase($person, new ErasureContext(new ErasureRun('data_rights', 'data_rights.deletion_request', '60 days', (string) Str::uuid7(), $person), $person, $this->patient->id));

    expect($chat->refresh()->only(['status']))->toBe(['status' => 'closed'])->and($chat->closed_at)->not->toBeNull()->and($urgent->refresh()->status)->toBe('open')
        ->and(DB::table('support_tasks')->orderBy('kind')->pluck('status', 'kind')->all())->toBe(['call_back' => 'cancelled', 'danger_message' => 'open'])
        ->and(DB::table('complaints')->where('id', $case->id)->value('status'))->toBe('open')
        ->and(array_column($report?->lines() ?? [], 'rows', 'table'))->toBe(['complaints' => 1, 'support_threads' => 2, 'support_messages' => 1, 'support_tasks' => 2, 'reviews' => 0]);
});

it('has a place in the map for every column that names a person here', function (): void {
    $map = app(PersonDataMap::class);
    expect($map->unmappedForeignKeys())->toBe([])->and($map->claimProblems(app(PersonDataRegistry::class)))->toBe([])
        ->and(array_values(array_filter(array_keys($map->rows()), fn (string $column): bool => $map->row($column)['owner_wp'] === 'WP-15' && ! $map->row($column)['implemented'])))->toBe([]);
});

it('ends an answered message of the contact page after its days, and none that is a complaint, waits or is on hold', function (): void {
    MessageFixtures::setting('retention.contact_messages.days', 30);
    $admin = SupportFixtures::staff(['ADM'], 'Ada Admin');
    $held = SupportFixtures::patient('Held Person');
    DB::table('legal_holds')->insert(['id' => (string) Str::uuid7(), 'person_id' => ComplaintFixtures::person($held)->id, 'reason' => 'A court asked us to keep all of it', 'placed_by' => $admin->id, 'placed_at' => now()->format('Y-m-d H:i:sP')]);
    $ended = fn (int $daysAgo): array => ['status' => 'done', 'outcome_note_enc' => 'Called.', 'done_by' => $admin->id, 'done_at' => $this->clock->now()->subDays($daysAgo)];
    $old = ContactMessage::factory()->create($ended(31));
    $young = ContactMessage::factory()->create($ended(29));
    $waits = ContactMessage::factory()->create(['created_at' => $this->clock->now()->subDays(40)]);
    $spam = ContactMessage::factory()->complaint()->create([...$ended(31), 'status' => 'spam']);
    $handed = ContactMessage::factory()->create([...$ended(31), 'handed_over_at' => $this->clock->now()->subDays(32)]);
    $onHold = ContactMessage::factory()->create([...$ended(31), 'phone_enc' => $held->phone_enc]);

    app()->call([new EndContactMessagesJob, 'handle']);
    app()->call([new EndContactMessagesJob, 'handle']);

    expect(ContactMessage::query()->pluck('id')->all())->toEqualCanonicalizing([$young->id, $waits->id, $spam->id, $handed->id, $onHold->id])->not->toContain($old->id);
});

it('tells whoever filed an open complaint about it before they ask for the deletion, and nobody else', function (): void {
    $warned = fn (): mixed => SupportFixtures::page($this->patient, '/app/account/data-rights')['people'][0]['deletionWarnings'] ?? null;
    expect($warned())->toBeNull();
    $case = ComplaintFixtures::filed($this->patient);
    app()->forgetScopedInstances();

    expect($warned())->toBe(['open_complaint'])
        ->and(app(PersonDataRegistry::class)->warningsFor(ComplaintFixtures::person($this->patient)->id, $this->office->id))->toBe([])
        ->and(app(PersonDataRegistry::class)->blockersFor(ComplaintFixtures::person($this->patient)->id))->toBe([]);

    ComplaintFixtures::answered($this->office, $case);
    SupportFixtures::post($this->patient, "/app/complaints/{$case->id}/accept")->assertSessionHasNoErrors();
    expect($warned())->toBeNull();
});
