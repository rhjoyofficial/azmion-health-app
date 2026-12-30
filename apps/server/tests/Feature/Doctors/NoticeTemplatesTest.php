<?php

declare(strict_types=1);

use App\Core\Notify\NotificationLink;
use App\Core\Notify\Notifier;
use App\Core\Notify\TemplateRenderer;
use Database\Seeders\Core\NotificationTemplateSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\AccessFixtures;
use Tests\Support\ReviewFixtures;

/*
 * The notices of the doctors (plan-WP-11 decision 51): each has its words in Bangla and in English, and none can carry the
 * registration number, a phone number or a link to a file. DoctorNotices skips a key without a template WITHOUT A WORD, so a
 * forgotten one is seen here and nowhere else.
 */

const WP11W12_NUMBER = 'SAMPLE-MARKER-70707';

const WP11W12_PHONE = '+8801700707070';

/** key => the only values its words may hold. None is a name of somebody, a number of a person, a reason or an address; `brand` is our own name. */
const WP11W12_NOTICES = [
    'doctor.application_received' => [], 'doctor.application_changes_requested' => [], 'doctor.application_approved' => ['brand'], 'doctor.application_rejected' => [],
    'doctor.credential_due' => ['date'], 'doctor.credential_expired' => ['date'], 'doctor.credential_renewal_verified' => [], 'doctor.credential_renewal_rejected' => [],
    'doctor.status_suspended' => ['brand'], 'doctor.status_reinstated' => ['brand'], 'doctor.schedule_changed_by_staff' => ['brand'],
    'doctor.shift_published' => ['date', 'from', 'to'], 'doctor.shift_changed' => ['date', 'from', 'to'], 'doctor.shift_cancelled' => ['date', 'from', 'to'],
    'doctor.fee_offer_made' => ['day', 'fee'], 'doctor.fee_offer_countered' => ['day', 'fee'], 'doctor.fee_offer_accepted' => ['day', 'fee'],
    'doctor.fee_offer_declined' => ['fee'], 'doctor.fee_offer_withdrawn' => ['fee'], 'doctor.fee_future_withdrawn' => ['day', 'fee'],
    'doctor.document_missing' => [], 'doctor.profile_change_decided' => [], 'doctor.duty_roles_changed' => ['date'],
    'doctor.shift_swap_asked' => ['date', 'time'], 'doctor.shift_swap_answered' => ['date', 'time'], 'doctor.shift_swap_decided' => ['date', 'time'], 'doctor.shift_swap_closed' => ['date', 'time'],
    // Of the money (plan-WP-13 decision 49): no sum and no consult.
    'doctor.earnings_ready' => [], 'doctor.withdrawal_approved' => [], 'doctor.withdrawal_refused' => [], 'doctor.withdrawal_paid' => [], 'doctor.withdrawal_failed' => [],
    'doctor.last_payout_agreed' => [], 'doctor.last_payout_paid' => [], 'doctor.last_payout_failed' => [],
    'staff.doctor_application_waiting' => [], 'staff.fee_offer_waiting' => [], 'staff.shift_swap_waiting' => ['date', 'time'],
    'staff.duty_seat_empty' => ['date', 'time'],
    'staff.doctor_application_not_erased' => [], 'staff.doctor_expiry_failed' => [],
    'security.doctor_approved' => [], 'security.doctor_recovery_paired' => [], 'security.own_second_step_reset' => [],
    // A new account for the earnings (plan-WP-13 decision 39).
    'security.payout_account_changed' => [],
    // Of WP-13b: money of the wallet to an account.
    'security.wallet_payout_asked' => [],
    // Of WP-07, sent by the change of a number and the reset of a PIN too. The link is the one that locks the account.
    'security.phone_changed' => [], 'security.second_step_reset' => [], 'security.phone_change_not_me' => ['brand', 'link'],
];

const WP11W12_VALUES = ['date' => '17 Jan 2027', 'day' => '1 Feb 2027', 'from' => '8:00 am', 'to' => '12:00 pm', 'time' => '8:00 am', 'fee' => '৳800', 'hours' => 24,
    'link' => 'https://dorodi.test/freeze/ticket'];

beforeEach(function (): void {
    AccessFixtures::boot();
    (new NotificationTemplateSeeder)->run();
});

/** @return list<string> the keys the code of a module sends, read from its source */
function wp11w12_sentKeys(): array
{
    $keys = [];
    foreach (['Doctors', 'Payments'] as $module) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path("Modules/{$module}"), FilesystemIterator::SKIP_DOTS)) as $file) {
            $code = (string) file_get_contents($file->getPathname());
            $spots = [];
            // The calls that send; the constants and the list of WarnCredentials that hold a key; the steps of a fee offer.
            foreach (['/(?:sendAfterCommit|sendToAdminsAfterCommit|->tell)\([^;]*;/', "/const string \w+ = '[a-z_.]+';/", '/foreach \(\[[^{]*\{/'] as $pattern) {
                preg_match_all($pattern, $code, $found);
                $spots = [...$spots, ...$found[0]];
            }
            preg_match_all("/'((?:doctor|staff|security)\.[a-z_]+)'/", implode("\n", $spots), $named);
            preg_match_all("/OfferNotices::send\([^;]*'([a-z]+)'\);/", $code, $steps);
            $keys = [...$keys, ...$named[1], ...array_map(fn (string $step): string => "doctor.fee_offer_{$step}", $steps[1])];
        }
    }
    $keys = array_values(array_unique($keys));
    sort($keys);

    return $keys;
}

it('knows every notice that the code of the doctors and of the fees sends', function (): void {
    $sent = wp11w12_sentKeys();

    // Far fewer would mean that the search above went blind.
    expect(count($sent))->toBeGreaterThanOrEqual(34)
        ->and(array_values(array_diff($sent, array_keys(WP11W12_NOTICES))))->toBe([]);
});

it('has words in Bangla and in English, with the same values and no other', function (string $key): void {
    $rows = DB::table('notification_templates')->where(['key' => $key, 'channel' => 'in_app', 'status' => 'published'])->get()->keyBy('locale');
    expect($rows->keys()->sort()->values()->all())->toBe(['bn', 'en']);

    foreach ($rows as $locale => $row) {
        $words = "{$row->title} {$row->body}";
        $values = app(TemplateRenderer::class)->placeholders($words);
        sort($values);
        expect($values)->toBe(WP11W12_NOTICES[$key], "{$key} {$locale}")
            ->and(trim((string) $row->title))->not->toBe('')
            ->and(trim((string) $row->body))->not->toBe('')
            ->and(preg_match('/\p{Bengali}/u', (string) $row->title) === 1)->toBe($locale === 'bn')
            ->and(preg_match('/\p{Bengali}/u', (string) $row->body) === 1)->toBe($locale === 'bn')
            // Our name only as {{brand}}, never as letters: a new name must be in every text at once.
            ->and($words)->not->toMatch('/দরদী|Dorodi/iu')
            // No address stands in the words themselves, and no long dash.
            ->and($words)->not->toMatch('~https?:|/files/|/console/|/admin/|signature=|[\x{2013}\x{2014}]~u');
    }
})->with(array_keys(WP11W12_NOTICES));

it('has the notices that also go by SMS in both languages, with the hours to set a new PIN and no link', function (string $key, array $values): void {
    $rows = DB::table('notification_templates')->where(['key' => $key, 'channel' => 'sms', 'status' => 'published'])->pluck('body', 'locale');

    expect($rows->keys()->sort()->values()->all())->toBe(['bn', 'en']);
    foreach ($rows as $body) {
        expect(app(TemplateRenderer::class)->placeholders((string) $body))->toBe($values)->and($body)->not->toContain('http')->not->toMatch('/দরদী|Dorodi/iu');
    }
})->with([
    'the new number' => ['security.phone_changed', ['brand']],
    'a new account for the earnings' => ['security.payout_account_changed', ['brand']],
    'the reset by an admin' => ['security.own_second_step_reset', ['brand', 'hours']],
]);

it('sends nothing that holds the registration number, a phone number or a link to a file', function (string $locale): void {
    Queue::fake();
    $doctor = ReviewFixtures::doctor(values: ['bmdc_number' => WP11W12_NUMBER, 'contact_phone' => WP11W12_PHONE]);
    $login = $doctor->user;
    // Values a careless caller could add: a template that names one of them would print it here.
    $careless = ['bmdc_number' => WP11W12_NUMBER, 'number' => WP11W12_NUMBER, 'phone' => WP11W12_PHONE, 'file' => '/console/files/credential/marker', 'url' => '/console/files/credential/marker'];

    foreach (array_keys(WP11W12_NOTICES) as $key) {
        $sent = app(Notifier::class)->notify($login, $key, [...$careless, ...WP11W12_VALUES], new NotificationLink('doctor', $doctor->id), locale: $locale);
        $text = implode(' ', [$sent->title, $sent->body_enc, json_encode($sent->data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)]);
        expect($text)->not->toContain('MARKER-70707')->not->toContain('700707070')->not->toContain('/files/')->not->toContain('signature=')->not->toContain('{{');
    }
})->with(['bn', 'en']);
