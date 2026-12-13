<?php

declare(strict_types=1);

namespace App\Core\Notify\Channels;

use App\Core\Notify\Channel;
use App\Core\Notify\DeliveryOutcome;
use App\Core\Notify\Models\Notification;
use App\Core\Notify\NotifyChannel;
use App\Core\Notify\RenderedMessage;
use App\Models\User;
use Illuminate\Mail\Message;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use LogicException;

/**
 * Push, SMS and email before the real providers exist (plan-WP-02 decision 6): each message is written to the
 * Laravel log, and email also goes through Laravel Mail as text/plain, so locally it shows in Mailpit.
 * The log line carries the message text only in local and testing: elsewhere a log must not hold health data.
 */
final class LogChannel implements Channel
{
    public function deliver(Notification $notification, NotifyChannel $channel, ?RenderedMessage $message): DeliveryOutcome
    {
        if ($channel === NotifyChannel::InApp || $message === null) {
            throw new LogicException('the log channel sends push, SMS and email text only');
        }

        $user = User::query()->find($notification->user_id);
        $context = [
            'notification_id' => $notification->id,
            'user_id' => $notification->user_id,
            'template_key' => $notification->template_key,
            'template_version' => $message->templateVersion,
            'locale' => $message->locale,
        ];

        if (! $user instanceof User || ($channel === NotifyChannel::Email && trim($user->email) === '')) {
            Log::info("notify.{$channel->value}.skipped", $context + ['reason' => $user ? 'no email address' : 'no such user']);

            return DeliveryOutcome::Skipped;
        }

        if ($channel === NotifyChannel::Email) {
            Mail::raw($message->body, function (Message $mail) use ($user, $message): void {
                $mail->to($user->email)->subject($message->title ?? (string) config('app.name'));
            });
        }

        $shown = App::environment(['local', 'testing'])
            ? ['title' => $message->title, 'body' => $message->body]
            : ['body_length' => mb_strlen($message->body)];
        Log::info("notify.{$channel->value}", $context + $shown);

        return DeliveryOutcome::Sent;
    }
}
