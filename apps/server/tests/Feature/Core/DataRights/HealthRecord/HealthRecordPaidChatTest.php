<?php

declare(strict_types=1);

use App\Modules\AI\Jobs\EndOldTalksJob;
use App\Modules\DoctorPortal\Models\DoctorChat;
use App\Modules\DoctorPortal\Models\DoctorChatMessage;
use App\Modules\DoctorPortal\Support\DoctorChatPurpose;
use App\Modules\Payments\Actions\Checkout\StartPayment;
use App\Modules\Payments\Models\Payment;
use Illuminate\Support\Facades\DB;
use Tests\Support\AiServiceFake;
use Tests\Support\HealthRecordFixtures;
use Tests\Support\HelperScene;
use Tests\Support\OfficeFixtures;
use Tests\Support\PayFixtures as Pay;
use Tests\Support\PeopleFixtures;
use Tests\Support\QueueFixtures;
use Tests\Support\RosterFixtures;

/*
 * A chat with a doctor that was paid for: the chat goes with the health record, the money stays to the last paisa, and the pages that
 * show the old payment still open. A chat that waits for its money or for its answer keeps the whole record.
 */

beforeEach(function (): void {
    $this->withoutVite();
    $this->scene = HelperScene::signedUp();
    $this->clock = $this->scene->clock;
    Pay::books();
    QueueFixtures::shift(RosterFixtures::doctor(['DUT'], 'Farhana Haque'));
    AiServiceFake::setting('doctor_chat.fee_taka', 200);
    $this->scene->open();
    $this->scene->say('Can I stop taking my tablets?');
    $lines = DB::table('ai_chat_messages')->where('session_id', $this->scene->talkId)->where('role', 'user')->pluck('id')->all();
    $this->chat = DoctorChat::query()->findOrFail($this->scene->call('POST', "talks/{$this->scene->talkId}/send", ['lines' => $lines])->assertCreated()->json('id'));
});

afterEach(function (): void {
    Pay::commitChecks();
});

function w25c_pay(): Payment
{
    app()->forgetScopedInstances();
    $started = app(StartPayment::class)->handle(test()->scene->user, DoctorChatPurpose::TYPE, test()->chat->id, false, 200);
    Pay::commitChecks();
    Pay::press((string) $started->paymentId);

    return Pay::check((string) $started->paymentId);
}

/** The talk with the helper goes by its own rule, long before; then all that is left is this old. */
function w25c_old(string $time): void
{
    HelperScene::grownOld(test()->scene->talkId, '3 years');
    app()->call((new EndOldTalksJob)->handle(...));
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
    DB::statement('SET CONSTRAINTS ALL DEFERRED');
    HealthRecordFixtures::older($time);
}

/** @return array<string, string> every row of the money, whole */
function w25c_money(): array
{
    $rows = [];
    foreach (['checkouts', 'checkout_lines', 'payments', 'payment_events', 'journal_entries', 'journal_lines', 'doctor_earnings', 'refunds', 'invoices'] as $table) {
        $rows[$table] = (string) json_encode(DB::select("SELECT to_jsonb(t) AS line FROM {$table} t ORDER BY to_jsonb(t)::text"));
    }

    return $rows;
}

it('takes a paid chat with the record and leaves its money and the pages of the money as they were', function (): void {
    $payment = w25c_pay();
    DoctorChatMessage::factory()->create(['chat_id' => $this->chat->id, 'sender_user_id' => $this->scene->user->id]);
    DB::table('doctor_chats')->where('id', $this->chat->id)->update(['status' => 'closed']);
    w25c_old('9 years');
    [$money, $balances] = [w25c_money(), Pay::balances()];

    expect($balances)->toBe([1100 => 200, 4110 => 200])
        ->and(HealthRecordFixtures::nights()->only(['status', 'due', 'deleted']))->toBe(['status' => 'done', 'due' => 1, 'deleted' => 1])
        ->and(DoctorChat::query()->count())->toBe(0)->and(DoctorChatMessage::query()->count())->toBe(0)
        ->and(w25c_money())->toBe($money)->and(Pay::balances())->toBe($balances)
        ->and(DB::table('deletion_logs')->where('data_type', 'doctor_chats')->pluck('record_id')->all())->toBe([$this->chat->id]);

    app()->forgetScopedInstances();
    PeopleFixtures::web($this->scene->user);
    $mine = PeopleFixtures::page("/app/payments/{$payment->checkout_id}")[1];
    expect($mine['payment'])->toMatchArray(['state' => 'paid', 'totalTaka' => 200])->and($mine['bookingUrl'])->toBeNull()->and($mine['isChat'])->toBeTrue();
    foreach (['/app/payments' => 200, "/app/payments/{$payment->id}/wait" => 200, "/app/doctor-chats/{$this->chat->id}" => 404, "/app/people/{$this->scene->person->id}/doctor-chats/{$this->chat->id}/pay" => 404] as $url => $status) {
        app()->forgetScopedInstances();
        PeopleFixtures::visit($url)->assertStatus($status);
    }
    app()->forgetScopedInstances();
    OfficeFixtures::signIn(OfficeFixtures::office(['FIN'], 'Ann Office'));
    foreach (['/admin/money/payments', "/admin/money/payments/{$payment->id}", '/admin/money/ledger', '/admin/money/refunds'] as $url) {
        app()->forgetScopedInstances();
        OfficeFixtures::visit($url)->assertOk();
    }
});

it('keeps the record while a chat waits for its money or for its answer', function (string $state): void {
    if ($state === 'waiting') {
        w25c_pay();
    }
    w25c_old('9 years');
    expect(DoctorChat::query()->sole()->status)->toBe($state)
        ->and(HealthRecordFixtures::nights()->only(['status', 'due', 'deleted']))->toBe(['status' => 'done', 'due' => 0, 'deleted' => 0])
        ->and(DoctorChat::query()->count())->toBe(1);

    // Over, and nothing else: the same record goes. So it was this chat that kept it.
    DB::table('doctor_chats')->update(['status' => $state === 'waiting' ? 'closed' : 'expired']);
    $this->clock->advance('24 hours');
    expect(HealthRecordFixtures::night()->deleted)->toBe(1)->and(DoctorChat::query()->count())->toBe(0);
})->with(['awaiting_payment', 'waiting']);
