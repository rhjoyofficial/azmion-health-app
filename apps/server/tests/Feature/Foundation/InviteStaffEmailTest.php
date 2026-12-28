<?php

declare(strict_types=1);

use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Modules\Foundation\Actions\InviteStaff;
use Database\Seeders\Core\NotificationTemplateSeeder;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Mail\Mailer;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Mime\Email;
use Tests\Support\AccessFixtures;

/*
 * WP-09 verifier round 1, finding R1-L1: plan-WP-09 decision 36 says "after commit an invite SMS through SmsSender ...
 * and, if an email was given, the same through the Notifier's mail log". The invite stored the email and sent the SMS
 * only. Now, after the save commits and only when an email was given, the same invite text (the staff language, bn or
 * en, with the brand name; no code, no PIN) goes to that address through the Core Notifier's mail channel. The address
 * is in the mail itself, never in an audit row or a log line. The test mailer is `array` and the queue `sync`, so the
 * test sees what really went out.
 */

const INVITE_EMAIL_PHONE = '+8801712345678';

const INVITE_EMAIL_ADDRESS = 'rahima@example.com';

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    $this->admin = AccessFixtures::actor(['ADM']);
});

/** @return list<Email> the mails the array mailer holds, oldest first */
function inviteEmailSent(): array
{
    /** @var Mailer $mailer */
    $mailer = app('mailer');
    $transport = $mailer->getSymfonyTransport();
    assert($transport instanceof ArrayTransport);
    $mails = [];
    foreach ($transport->messages() as $sent) {
        $mail = $sent->getOriginalMessage();
        assert($mail instanceof Email);
        $mails[] = $mail;
    }

    return $mails;
}

/** The invite SMS text of the seeder, in $locale, as it reads once the values are in. */
function inviteEmailText(string $locale): string
{
    [$bn, $en] = NotificationTemplateSeeder::STAFF_SMS['staff.invite'];

    return str_replace(['{{hours}}', '{{link}}'], ['24', url('/admin/sign-in')], $locale === 'bn' ? $bn : $en);
}

/** @return array<string, mixed> the invite form as the page posts it */
function inviteEmailBody(string $email = INVITE_EMAIL_ADDRESS): array
{
    return ['phone' => '01712345678', 'phoneAgain' => '01712345678', 'displayName' => 'Rahima Akter', 'title' => 'Operations officer',
        'email' => $email, 'roles' => ['OPS'], 'reason' => 'New operations hire'];
}

it('sends the invite text once to the email given, through the Notifier mail channel, the same words as the SMS', function (): void {
    $this->postJson('/admin/staff', inviteEmailBody())->assertStatus(303);

    $mails = inviteEmailSent();
    $sms = AccessFixtures::texts(INVITE_EMAIL_PHONE);
    expect($mails)->toHaveCount(1);
    $mail = $mails[0];
    expect($mail->getTo())->toHaveCount(1)
        ->and($mail->getTo()[0]->getAddress())->toBe(INVITE_EMAIL_ADDRESS)
        ->and($mail->getSubject())->toContain('Dorodi')
        ->and($mail->getTextBody())->toBe(inviteEmailText('en'))
        ->and($sms)->toHaveCount(1)
        ->and($mail->getTextBody())->toBe($sms[0])
        ->and((string) $mail->getTextBody())->not->toMatch('/\b\d{6}\b/')
        ->and(DB::table('notifications')->where('template_key', 'staff.invite')->count())->toBe(1);
});

it('writes the mail in the staff language: Bangla when lang.staff_default is bn', function (): void {
    app(SettingsService::class)->asSystem()->set('lang.staff_default', 'bn', SettingScope::global(), 'Bangla staff panel');

    app(InviteStaff::class)->handle($this->admin, '01712-345678', 'Rahima Akter', null, ' Rahima@Example.com ', ['OPS'], 'New hire');

    $mails = inviteEmailSent();
    expect($mails)->toHaveCount(1)
        ->and($mails[0]->getTo()[0]->getAddress())->toBe(INVITE_EMAIL_ADDRESS)
        ->and($mails[0]->getTextBody())->toBe(inviteEmailText('bn'))
        ->and($mails[0]->getTextBody())->toBe(AccessFixtures::texts(INVITE_EMAIL_PHONE)[0]);
});

it('writes no mail when no email was given', function (?string $email): void {
    app(InviteStaff::class)->handle($this->admin, '01712-345678', 'Rahima Akter', null, $email, ['OPS'], 'New hire');

    expect(inviteEmailSent())->toBe([])
        ->and(DB::table('notifications')->where('template_key', 'staff.invite')->count())->toBe(0)
        ->and(AccessFixtures::texts(INVITE_EMAIL_PHONE))->toHaveCount(1);
})->with([null, '', '   ']);

it('writes no mail when the save rolls back: the mail goes after the commit only', function (): void {
    try {
        DB::transaction(function (): void {
            app(InviteStaff::class)->handle($this->admin, '01712-345678', 'Rahima Akter', null, INVITE_EMAIL_ADDRESS, ['OPS'], 'New hire');
            throw new RuntimeException('a later step of the same save failed');
        });
    } catch (RuntimeException) {
    }

    expect(inviteEmailSent())->toBe([])
        ->and(DB::table('notifications')->where('template_key', 'staff.invite')->count())->toBe(0);
});

it('keeps the address in the mail only: no audit row, no row of the message and no log line holds it', function (): void {
    /** @var list<string> $lines */
    $lines = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$lines): void {
        $lines[] = $event->message.' '.json_encode($event->context);
    });

    Log::info('the test hears the log');

    $this->postJson('/admin/staff', inviteEmailBody())->assertStatus(303);

    $rowsOf = fn (string $table): array => DB::table($table)->get()->map(fn (object $row): string => (string) json_encode($row))->all();
    [$audits, $messages] = [$rowsOf('audit_logs'), $rowsOf('message_logs')];
    expect(inviteEmailSent())->toHaveCount(1)
        ->and(implode("\n", $lines))->toContain('the test hears the log')
        ->and(implode("\n", $lines))->not->toContain(INVITE_EMAIL_ADDRESS)
        ->and(DB::table('message_logs')->where('channel', 'email')->count())->toBe(1)
        ->and(implode("\n", $messages))->not->toContain(INVITE_EMAIL_ADDRESS)
        ->and($audits)->not->toBeEmpty()
        ->and(implode("\n", $audits))->not->toContain(INVITE_EMAIL_ADDRESS);
});
