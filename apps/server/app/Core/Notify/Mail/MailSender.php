<?php

declare(strict_types=1);

namespace App\Core\Notify\Mail;

use App\Core\Logging\ErrorText;
use App\Core\Notify\Sms\SmsAnswer;
use App\Core\Notify\Sms\SmsSender;
use App\Models\User;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Mail\Message;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use SensitiveParameter;
use Throwable;

/**
 * The only class that hands a mail to anybody (plan-WP-15 decisions 1 and 20); its row is written first, by the Outbox. Nobody has
 * chosen a mail service yet: on a developer PC and in tests a mail goes to the mailer of Laravel (Mailpit) and is `logged`,
 * everywhere else it ends as `no_service` and nobody says "sent".
 *
 * Plain text only. The first line of the stored text is the subject, so an erasure that empties the text takes both.
 */
final class MailSender
{
    public const string PRACTICE = 'log_only';

    public function __construct(private readonly Application $app) {}

    /** The name of the service that would take a mail to this login about this person; null = none, SAMPLE = nobody may. */
    public function serviceFor(string $userId, ?string $personId = null): ?string
    {
        if ($this->app->environment(['local', 'testing'])) {
            return self::PRACTICE;
        }

        return $this->isSample($userId, $personId) ? SmsSender::SAMPLE : null;
    }

    public function send(string $service, #[SensitiveParameter] string $address, #[SensitiveParameter] string $text, string $reference): SmsAnswer
    {
        [$subject, $body] = self::apart($text);
        try {
            Mail::raw($body, static function (Message $mail) use ($address, $subject): void {
                $mail->to($address)->subject($subject);
            });
        } catch (Throwable $e) {
            // The mailer of a developer PC: nothing went out. A real service brings its own answers, silence among them.
            Log::warning('mail.not_taken', ['service' => $service, 'message' => $reference, 'error' => ErrorText::message($e)]);

            return SmsAnswer::refused('not_taken');
        }

        return SmsAnswer::accepted($reference);
    }

    public static function together(string $subject, string $body): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $subject))."\n".$body;
    }

    /** The first letter and the ending: enough for a colleague to recognise it, not enough to write to it. */
    public static function mask(#[SensitiveParameter] string $address): string
    {
        $ending = strrchr($address, '.');

        return mb_substr($address, 0, 1).'***@***'.($ending === false || str_contains($ending, '@') ? '' : $ending);
    }

    /** @return array{0: string, 1: string} subject, body */
    private static function apart(#[SensitiveParameter] string $text): array
    {
        $parts = explode("\n", $text, 2);

        return [$parts[0], $parts[1] ?? ''];
    }

    private function isSample(string $userId, ?string $personId): bool
    {
        return User::query()->whereKey($userId)->where('is_sample', true)->exists()
            || ($personId !== null && DB::table('persons')->where('id', $personId)->where('is_sample', true)->exists());
    }
}
