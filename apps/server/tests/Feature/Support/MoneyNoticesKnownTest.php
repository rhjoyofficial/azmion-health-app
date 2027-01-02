<?php

declare(strict_types=1);

use App\Core\Notify\MessageAbout;
use App\Core\Notify\Models\Notification;
use App\Core\Notify\NoticeRules;
use App\Modules\Payments\Models\Checkout;
use App\Modules\Payments\Models\PatientDue;
use App\Modules\Payments\Models\WalletAdjustment;
use App\Modules\Payments\Models\WalletPayout;
use App\Modules\Payments\Support\MoneyNotices;
use App\Modules\Support\Actions\Notices\ReadableNotices;
use App\Modules\Support\Messages\LoginThatPaid;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\FlowsFixtures;
use Tests\Support\PeopleFixtures;

uses(RefreshDatabase::class);

/*
 * Every notice about money that a patient gets speaks of a thing, and the circle `payer` has to know every kind of thing, or the notice
 * loses its words and its link (finding 3 of the walks of 2 January 2027: the five notices of the wallet).
 */

/** Which kind of thing each notice for the payer speaks of. A new notice about money needs its line here. */
const PAYER_NEWS = [
    'money.paid' => 'checkout', 'money.checking' => 'checkout', 'money.wrong_sum' => 'checkout', 'money.receipt_ready' => 'checkout', 'money.request_answered' => 'checkout',
    'money.refund_on_its_way' => 'checkout', 'money.refund_arrived' => 'checkout', 'money.refund_in_wallet' => 'checkout', 'money.refund_delayed' => 'checkout',
    'money.wallet_payout_sent' => 'wallet_payout', 'money.wallet_payout_paid' => 'wallet_payout', 'money.wallet_payout_refused' => 'wallet_payout', 'money.wallet_payout_back' => 'wallet_payout',
    'money.wallet_changed' => 'wallet_adjustment',
    'money.due_added' => 'patient_due', 'money.due_paid' => 'patient_due', 'money.due_waived' => 'patient_due',
];

beforeEach(function (): void {
    FlowsFixtures::boot();
    [$this->payer, $this->person] = PeopleFixtures::patient();
    [$this->other] = PeopleFixtures::patient('Karim Uddin');
    $this->thing = fn (string $type): string => (string) match ($type) {
        'checkout' => Checkout::factory()->create(['person_id' => $this->person->id, 'payer_user_id' => $this->payer->id]),
        'patient_due' => PatientDue::factory()->create(['person_id' => $this->person->id, 'payer_user_id' => $this->payer->id]),
        'wallet_adjustment' => WalletAdjustment::factory()->create(['user_id' => $this->payer->id]),
        'wallet_payout' => WalletPayout::factory()->create(['user_id' => $this->payer->id]),
    }->id;
});

it('has a line above for every notice about money that is not for finance', function (): void {
    $keys = DB::table('notification_templates')->where('channel', 'in_app')->where('key', 'like', 'money.%')->where('key', 'not like', 'money.finance\_%')->distinct()->pluck('key')->all();
    preg_match_all('/\'(money\.(?!finance_)[a-z_]+)\'/', (string) file_get_contents((string) new ReflectionClass(NoticeRules::class)->getFileName()), $ruled);

    expect(array_keys(PAYER_NEWS))->toEqualCanonicalizing($keys)->toEqualCanonicalizing(array_values(array_unique($ruled[1])));
});

it('leaves the words and the link with the login whose money it is, and with nobody else', function (string $key, string $type): void {
    $thing = ($this->thing)($type);
    $notices = app(MoneyNotices::class);
    $type === 'checkout' ? $notices->payer($thing, $key, $thing) : $notices->wallet($this->payer->id, $key, $thing, $type);
    $notice = Notification::query()->where('template_key', $key)->sole();

    expect($notice->data)->toBe(['type' => $type, 'id' => $thing])
        ->and(app(ReadableNotices::class)->of($this->payer, [$notice]))->toBe([$notice->id => true])
        ->and(app(ReadableNotices::class)->of($this->other, [$notice]))->toBe([])
        ->and(app(LoginThatPaid::class)->mayStillHear($this->payer->id, null, new MessageAbout($type, $thing)))->toBeTrue()
        ->and(app(LoginThatPaid::class)->mayStillHear($this->other->id, null, new MessageAbout($type, $thing)))->toBeFalse();
})->with(array_map(null, array_keys(PAYER_NEWS), array_values(PAYER_NEWS)));

it('knows every kind of thing that the code of the payments sends such a notice about', function (): void {
    $sent = ['checkout', 'wallet_payout'];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path('Modules/Payments'), FilesystemIterator::SKIP_DOTS)) as $file) {
        preg_match_all('/->wallet\(\$[^;]*, \'([a-z_]+)\'\)\);/', (string) file_get_contents($file->getPathname()), $found);
        $sent = [...$sent, ...$found[1]];
    }

    expect(array_values(array_unique($sent)))->toEqualCanonicalizing(array_values(array_unique(PAYER_NEWS)));
});
