<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Support;

use App\Core\Notify\BesideTheChange;
use App\Core\Notify\Notifier;
use App\Core\Notify\Outbox;
use App\Core\Notify\OutgoingSms;
use App\Core\Notify\Pot;
use App\Core\Notify\SmsTexts;
use App\Core\Notify\TemplateNotFound;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use LogicException;
use SensitiveParameter;

/**
 * Security notices (plan-WP-07 decision 39): sent through the Core Notifier once the change that caused them has
 * committed, so a rolled-back change never tells anyone anything. No code, PIN or full phone number ever goes into
 * the values. Their words are in NotificationTemplateSeeder; without them the security action stands all the same.
 */
final class SecurityNotices
{
    /**
     * The notices spec/03 also sends by SMS: 5.2 the PIN lock ("told by SMS log"), 6.2 a new sign-in ("push + SMS log"),
     * 6.4 the phone move ("both numbers get a notice": this one reaches the account's number, which is the NEW one by
     * the time the move has committed; the old number gets the freeze link from ConfirmPhoneChange). And the reset of a
     * doctor's PIN by an admin (plan-WP-11 decision 50): it signs every device out, so the app alone would tell nobody. And
     * a new account for the earnings of a doctor (plan-WP-13 decision 39): whoever sits in the login could hide the notice.
     * And money of the wallet that is asked for to an account (plan-WP-13 decision 29): whoever holds a stolen login must not get it unseen.
     * Their text is a row of the Outbox, written with the change itself (plan-WP-15): never through the Notifier's log channel.
     */
    public const array BY_SMS = ['security.pin_locked', 'security.new_sign_in', 'security.phone_changed', 'security.own_second_step_reset', 'security.payout_account_changed', 'security.wallet_payout_asked'];

    /** The words `security.phone_change_not_me`, with a link that locks the account without a sign-in. */
    private const string NOT_ME = 'security.phone_change_not_me';

    /** @param array<string, string|int> $values */
    public static function sendAfterCommit(User $user, string $key, array $values = []): void
    {
        $bySms = in_array($key, self::BY_SMS, true);
        if ($bySms && $user->status !== 'erased') {
            self::text($user, $key, $values);
        }
        DB::afterCommit(static function () use ($user, $key, $values, $bySms): void {
            // plan-WP-08 decision 33: an account erased in the same transaction is told nothing (re-read after commit).
            $user = User::query()->find($user->id);
            if ($user === null || $user->status === 'erased') {
                return;
            }
            try {
                // An SMS notice keeps its in-app row; its text goes by text() above, not by the Notifier's channels.
                app(Notifier::class)->notify($user, $key, $values, channels: $bySms ? [] : null);
            } catch (TemplateNotFound) {
                // No published words: the security change itself stands.
            }
        });
    }

    /**
     * "This was not me", to the number that a login had until now, whoever moved it. No account holds that number any more, so the
     * row carries it, and loses the text with its link when it ends.
     */
    public static function toOldNumber(User $account, #[SensitiveParameter] string $old, #[SensitiveParameter] string $link): void
    {
        BesideTheChange::write(function () use ($account, $old, $link): void {
            $text = app(SmsTexts::class)->of(self::NOT_ME, $account->locale, ['link' => $link]) ?? throw new LogicException('no published text for '.self::NOT_ME);
            app(Outbox::class)->sms(OutgoingSms::toNumber($old, self::NOT_ME, $text->body, Pot::Urgent, $account->id, templateVersion: $text->version));
        });
    }

    /**
     * The SMS of a notice to the number the account has when it leaves, in the account's language (else Bangla). Without a service
     * the row says so, and the owner has the in-app notice.
     *
     * @param  array<string, string|int>  $values
     */
    private static function text(User $user, string $key, array $values): void
    {
        if (! is_string($user->phone_enc)) {
            return;
        }
        BesideTheChange::write(function () use ($user, $key, $values): void {
            $text = app(SmsTexts::class)->of($key, $user->getAttributes()['locale'] ?? null, $values) ?? throw new LogicException("no published text for {$key}");
            app(Outbox::class)->sms(OutgoingSms::toLogin($user->id, $key, $text->body, Pot::Urgent, templateVersion: $text->version));
        });
    }

    /** The same notice to every active admin (holders of ADM, not revoked; locked accounts are not told). */
    public static function sendToAdminsAfterCommit(string $key): void
    {
        foreach (self::activeAdmins() as $admin) {
            self::sendAfterCommit($admin, $key);
        }
    }

    /** @return list<User> */
    public static function activeAdmins(): array
    {
        return array_values(User::query()->where('status', 'active')
            ->whereIn('id', DB::table('user_roles')->join('roles', 'roles.id', '=', 'user_roles.role_id')
                ->where('roles.code', 'ADM')->whereNull('user_roles.revoked_at')->select('user_roles.user_id'))
            ->get()->all());
    }
}
