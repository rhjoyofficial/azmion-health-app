<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Support\Models\Complaint;
use App\Modules\Support\Models\ContactMessage;
use App\Modules\Support\Models\SupportThread;
use App\Modules\Support\Support\SupportRetentionDoor;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\ComplaintFixtures;
use Tests\Support\SupportFixtures;

/*
 * The one class that ends a case after its years (plan-WP-15 decision 40). WP-25 will call it every night; the guards of the database behind
 * it are proven in Wp15bSchemaTest.
 */

beforeEach(function (): void {
    $this->clock = SupportFixtures::boot();
    $this->patient = SupportFixtures::patient();
    $this->admin = SupportFixtures::staff(['ADM'], 'Ada Admin');
    $this->door = app(SupportRetentionDoor::class);
});

/** So long before the clock of the database, which is the one its guard reads. */
function wp15bAgo(string $ago): string
{
    return (string) DB::scalar("SELECT now() - interval '{$ago}'");
}

/** A conversation of this login that ended so long ago, with one message. */
function wp15bEndedChat(User $user, string $ago): string
{
    $chat = SupportThread::factory()->create(['user_id' => $user->id, 'status' => 'closed', 'closed_at' => wp15bAgo($ago)]);
    DB::table('support_messages')->insert(['id' => (string) Str::uuid7(), 'thread_id' => $chat->id, 'sender_user_id' => $user->id, 'sender_side' => 'user', 'body_enc' => 'sealed', 'sent_at' => DB::raw('now()')]);

    return $chat->id;
}

/** A complaint that ended so long ago, with its lines. */
function wp15bEndedCase(Complaint $case, User $staff, string $ago): string
{
    ComplaintFixtures::answered($staff, $case);
    ComplaintFixtures::settle();
    DB::table('complaints')->where('id', $case->id)->update(['status' => 'closed', 'closed_at' => wp15bAgo($ago)]);
    DB::table('complaint_events')->insert(['complaint_id' => $case->id, 'to_status' => 'closed', 'by_user_id' => $staff->id, 'visible_to_patient' => true, 'at' => DB::raw('now()'), 'changed' => '{}']);
    ComplaintFixtures::settle();

    return $case->id;
}

function wp15bHold(User $user, User $staff): void
{
    DB::table('legal_holds')->insert(['id' => (string) Str::uuid7(), 'person_id' => ComplaintFixtures::person($user)->id, 'reason' => 'A court asked us to keep all of it', 'placed_by' => $staff->id, 'placed_at' => DB::raw('now()')]);
}

it('ends a conversation with its messages, once, and shuts the door behind it', function (): void {
    $id = wp15bEndedChat($this->patient, '2 years');
    $other = wp15bEndedChat($this->patient, '2 years');

    expect($this->door->endThread($id))->toBeTrue()
        ->and(DB::table('support_messages')->where('thread_id', $id)->count())->toBe(0)
        ->and($this->door->endThread($id))->toBeFalse()
        ->and(fn () => DB::transaction(fn () => DB::table('support_threads')->where('id', $other)->delete()))->toThrow(QueryException::class, 'rows leave only by retention');
});

it('ends a complaint with its lines and with the message of the contact page it was made of', function (): void {
    $case = ComplaintFixtures::fromContactPage($this->admin);
    $message = $case->contact_message_id;
    $id = wp15bEndedCase($case, $this->admin, '2 years');
    DB::table('contact_messages')->where('id', $message)->update(['status' => 'done', 'outcome_note_enc' => 'sealed', 'done_by' => $this->admin->id, 'done_at' => wp15bAgo('2 years')]);

    expect($message)->not->toBeNull()->and($this->door->endComplaint($id))->toBeTrue()
        ->and(Complaint::query()->whereKey($id)->exists())->toBeFalse()
        ->and(DB::table('complaint_events')->where('complaint_id', $id)->count())->toBe(0)
        ->and(ContactMessage::query()->whereKey($message)->exists())->toBeFalse();
});

it('ends a complaint of the contact page that was spam', function (): void {
    $spam = ContactMessage::factory()->complaint()->create(['status' => 'spam', 'outcome_note_enc' => 'Nothing in it.', 'done_by' => $this->admin->id, 'done_at' => wp15bAgo('2 years')]);

    expect($this->door->endContactMessage($spam->id))->toBeTrue()->and($this->door->endContactMessage($spam->id))->toBeFalse();
});

it('leaves everything of somebody under a legal hold, also what came in without a login from their number', function (): void {
    $chat = wp15bEndedChat($this->patient, '6 years');
    $case = wp15bEndedCase(ComplaintFixtures::filed($this->patient), $this->admin, '6 years');
    $spam = ContactMessage::factory()->complaint()->create(['status' => 'spam', 'phone_enc' => $this->patient->phone_enc, 'outcome_note_enc' => 'Nothing in it.', 'done_by' => $this->admin->id, 'done_at' => wp15bAgo('6 years')]);
    wp15bHold($this->patient, $this->admin);

    expect($this->door->endThread($chat))->toBeFalse()
        ->and($this->door->endComplaint($case))->toBeFalse()
        ->and($this->door->endContactMessage($spam->id))->toBeFalse()
        ->and(SupportThread::query()->whereKey($chat)->exists())->toBeTrue()
        ->and(DB::table('complaint_events')->where('complaint_id', $case)->count())->toBeGreaterThan(0);
});

it('is refused by the database for what ended less than a year ago', function (): void {
    $young = wp15bEndedChat($this->patient, '11 months');

    expect(fn () => $this->door->endThread($young))->toThrow(QueryException::class, 'closed less than a year ago')
        ->and(SupportThread::query()->whereKey($young)->exists())->toBeTrue();
});
